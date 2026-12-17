<?php
/**
 * Copy data from the old CBT database into this system.
 *
 *   php database/migrate_legacy.php --legacy-db=old_cbt_database --files="C:/path/to/old/cbt/files"
 *       [--legacy-host=127.0.0.1] [--legacy-port=3306] [--legacy-user=root] [--legacy-pass=]
 *       [--dry-run]
 *
 * The new database (config/config.php) must have its tables created (database/install.php)
 * and contain no exams or candidates yet. The old database is only read, never changed.
 *
 * What is copied:
 *   administrator     → admins (plain-text passwords are hashed; the first becomes super administrator)
 *   courses + files   → exams with their questions (from the .txt question files)
 *   candidates        → candidates, and their course → an attempt
 *   finished attempts → submitted attempts with every answer, re-scored against the question file
 *   system_settings   → settings (institution name)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';

$o = getopt('', ['legacy-db:', 'legacy-host:', 'legacy-port:', 'legacy-user:', 'legacy-pass:', 'files:', 'dry-run']);
if (empty($o['legacy-db']) || empty($o['files'])) {
    fwrite(STDERR, "Usage: php database/migrate_legacy.php --legacy-db=NAME --files=PATH_TO_OLD_cbt/files [--legacy-host --legacy-port --legacy-user --legacy-pass] [--dry-run]\n");
    exit(1);
}
$dry = isset($o['dry-run']);
$filesDir = rtrim(str_replace('\\', '/', $o['files']), '/');
if (!is_dir($filesDir)) {
    fwrite(STDERR, "Question file folder not found: $filesDir\n");
    exit(1);
}

$old = new PDO(
    sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $o['legacy-host'] ?? '127.0.0.1', (int)($o['legacy-port'] ?? 3306), $o['legacy-db']),
    $o['legacy-user'] ?? 'root',
    $o['legacy-pass'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$new = db();

if ((int)$new->query('SELECT COUNT(*) FROM exams')->fetchColumn() > 0 || (int)$new->query('SELECT COUNT(*) FROM candidates')->fetchColumn() > 0) {
    fwrite(STDERR, "The new database already has exams or candidates. Migrate into an empty database.\n");
    exit(1);
}

$columns = function (string $table) use ($old): array {
    try {
        return array_column($old->query("SHOW COLUMNS FROM `$table`")->fetchAll(), 'Field');
    } catch (PDOException $e) {
        return [];
    }
};
$clean = function ($s): string {
    $s = (string)$s;
    if (!mb_check_encoding($s, 'UTF-8')) {
        $s = mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }
    return trim(preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', $s)));
};
$report = [];
$log = function (string $msg) use (&$report) {
    echo $msg, "\n";
    $report[] = $msg;
};

$new->beginTransaction();
try {
    // ------------------------------------------------------------ settings
    if ($columns('system_settings')) {
        foreach ($old->query('SELECT setting_key, setting_value FROM system_settings') as $r) {
            if ($r['setting_key'] === 'college_name' && trim((string)$r['setting_value']) !== '') {
                save_setting('institution_name', $clean($r['setting_value']));
            }
        }
    }

    // ------------------------------------------------------------ administrators
    $admins = 0;
    if ($columns('administrator')) {
        $first = true;
        $ins = $new->prepare('INSERT IGNORE INTO admins (name, email, password_hash, role) VALUES (?, ?, ?, ?)');
        foreach ($old->query('SELECT * FROM administrator ORDER BY id') as $a) {
            $email = strtolower(trim((string)$a['email']));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || (string)$a['password'] === '') {
                continue;
            }
            $pw = (string)$a['password'];
            $hash = preg_match('/^\$2y\$|^\$argon2/', $pw) ? $pw : password_hash($pw, PASSWORD_DEFAULT);
            $ins->execute([trim($clean($a['firstname']) . ' ' . $clean($a['lastname'])) ?: 'Administrator', $email, $hash, $first ? 'superadmin' : 'admin']);
            $admins += $ins->rowCount();
            $first = false;
        }
    }
    $log("Administrators: $admins copied (their existing passwords still work; ask them to change them).");

    // ------------------------------------------------------------ exams and questions
    $findFile = function (string $name) use ($filesDir): ?string {
        foreach ([$filesDir . '/' . $name, $filesDir . '/images/' . $name] as $p) {
            if (is_file($p)) {
                return $p;
            }
        }
        return null;
    };
    $durations = [];
    $candCols = $columns('candidates');
    if (in_array('time_available', $candCols, true)) {
        foreach ($old->query('SELECT course1_id, time_available, COUNT(*) n FROM candidates GROUP BY course1_id, time_available ORDER BY n DESC') as $r) {
            if (!isset($durations[(int)$r['course1_id']]) && (int)$r['time_available'] > 0) {
                $durations[(int)$r['course1_id']] = (int)$r['time_available'];
            }
        }
    }
    $examMap = [];        // old course id → new exam id
    $questionMap = [];    // old course id → [file index → new question id]
    $insExam = $new->prepare("INSERT INTO exams (title, code, duration_minutes, shuffle_questions, status) VALUES (?, ?, ?, 1, 'draft')");
    $insQ = $new->prepare('INSERT INTO questions (exam_id, position, body, option_a, option_b, option_c, option_d, option_e, correct) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($old->query('SELECT * FROM courses ORDER BY id') as $course) {
        $cid = (int)$course['id'];
        $insExam->execute([$clean($course['course_name']) ?: 'Exam ' . $cid, $clean($course['course_code']) ?: null, $durations[$cid] ?? 60]);
        $examId = (int)$new->lastInsertId();
        $examMap[$cid] = $examId;
        $questionMap[$cid] = [];
        $path = $findFile((string)$course['filename']);
        if (!$path) {
            $log("  ! Exam \"{$clean($course['course_name'])}\": question file \"{$course['filename']}\" not found. Exam created without questions.");
            continue;
        }
        // Read the file the same way the old system did, so its question numbers line up with old answers.
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', (string)file_get_contents($path)) as $line) {
            $line = trim($line);
            if ($line !== '' && strpos($line, '|') !== false && count(explode('|', $line, 3)) >= 3) {
                $lines[] = $line;
            }
        }
        $pos = 0;
        $bad = 0;
        foreach ($lines as $index => $line) {
            $parsed = QuestionParser::parseText($line);
            if (!$parsed['questions']) {
                $bad++;
                continue;
            }
            $q = $parsed['questions'][0];
            $insQ->execute([$examId, ++$pos, $q['body'], $q['option_a'], $q['option_b'], $q['option_c'], $q['option_d'], $q['option_e'], $q['correct']]);
            $questionMap[$cid][$index] = (int)$new->lastInsertId();
        }
        $log(sprintf('Exam "%s": %d question(s)%s.', $clean($course['course_name']), $pos, $bad ? ", $bad unreadable line(s) skipped" : ''));
    }

    // ------------------------------------------------------------ candidates and attempts
    $answerCol = in_array('answers_given1', $candCols, true) ? 'answers_given1' : 'course1_score';
    $has = function ($c) use ($candCols) { return in_array($c, $candCols, true); };
    $insC = $new->prepare('INSERT INTO candidates (reg_no, full_name, email, phone, program, department, level, semester) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $insA = $new->prepare('INSERT INTO attempts (exam_id, candidate_id, status, question_order, started_at, submitted_at, submit_reason) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $insAns = $new->prepare('INSERT INTO answers (attempt_id, question_id, choice) VALUES (?, ?, ?)');
    $setScore = $new->prepare('UPDATE attempts SET correct_count = ?, total_count = ?, score_percent = ? WHERE id = ?');
    $seen = [];
    $counts = ['candidates' => 0, 'duplicates' => 0, 'submitted' => 0, 'with_answers' => 0, 'score_only' => 0, 'assigned' => 0, 'was_writing' => 0, 'mark_changed' => 0];

    foreach ($old->query('SELECT * FROM candidates ORDER BY candidates_id') as $r) {
        $reg = preg_replace('/\s+/', '', strtoupper($clean($r['candidates_registration_no'])));
        if ($reg === '' || isset($seen[$reg])) {
            $counts['duplicates']++;
            continue;
        }
        $insC->execute([
            $reg, $clean($r['candidates_fullname']) ?: $reg,
            $clean($r['candidates_email'] ?? '') ?: null, $clean($r['candidates_phone_no'] ?? '') ?: null,
            $has('program') ? ($clean($r['program']) ?: null) : null, $has('department') ? ($clean($r['department']) ?: null) : null,
            $has('level') ? ($clean($r['level']) ?: null) : null, $has('semester') ? ($clean($r['semester']) ?: null) : null,
        ]);
        $candId = (int)$new->lastInsertId();
        $seen[$reg] = $candId;
        $counts['candidates']++;

        $course = (int)($r['course1_id'] ?? 0);
        if (!$course || !isset($examMap[$course])) {
            continue;
        }
        $examId = $examMap[$course];
        $finished = (string)($r['submit_status'] ?? '') === '1' || ($r['exam_status'] ?? '') === 'complete';
        if (!$finished) {
            if (($r['exam_status'] ?? '') === 'in_progress' || ($r['exam_status'] ?? '') === 'paused') {
                $counts['was_writing']++;
            }
            $insA->execute([$examId, $candId, 'assigned', null, null, null, null]);
            $counts['assigned']++;
            continue;
        }

        // Rebuild the order the candidate saw and their answer to each question.
        $map = $questionMap[$course];
        $order = $has('randomized_order1') && trim((string)$r['randomized_order1']) !== '' ? array_map('intval', explode(',', (string)$r['randomized_order1'])) : array_keys($map);
        $given = array_map('trim', explode(',', strtoupper((string)($r[$answerCol] ?? ''))));
        $looksLikeAnswers = count(array_filter($given, function ($g) { return preg_match('/^[A-E]$/', $g); })) > 0;
        $questionIds = [];
        foreach ($order as $idx) {
            if (isset($map[$idx])) {
                $questionIds[] = $map[$idx];
            }
        }
        $started = $has('exam_start_time') && $r['exam_start_time'] ? $r['exam_start_time'] : null;
        $ended = $has('exam_end_time') && $r['exam_end_time'] ? $r['exam_end_time'] : $started;
        $insA->execute([$examId, $candId, 'submitted', $questionIds ? json_encode($questionIds) : null, $started, $ended ?: date('Y-m-d H:i:s'), 'imported']);
        $attemptId = (int)$new->lastInsertId();
        $counts['submitted']++;

        if ($looksLikeAnswers && $questionIds) {
            foreach ($order as $pos => $idx) {
                $choice = $given[$pos] ?? '';
                if (isset($map[$idx]) && preg_match('/^[A-E]$/', $choice)) {
                    $insAns->execute([$attemptId, $map[$idx], $choice]);
                }
            }
            [$correct, $total] = ExamService::grade(['id' => $attemptId, 'question_order' => json_encode($questionIds)]);
            $counts['with_answers']++;
            if ($has('course1_mark') && (int)$r['course1_mark'] !== $correct) {
                $counts['mark_changed']++;
            }
        } else {
            // No usable answers: keep the old mark. The question count comes from the old answer key.
            $correct = (int)($r['course1_mark'] ?? 0);
            $key = $has('correct_option1') ? array_filter(array_map('trim', explode(',', (string)$r['correct_option1'])), 'strlen') : [];
            $total = count($map) ?: (count($key) ?: count($order));
            if ($total < $correct) {
                $total = 0; // unknown: leave the score empty rather than invent one
            }
            $counts['score_only']++;
            if ($total === 0) {
                $setScore->execute([$correct, null, null, $attemptId]);
                continue;
            }
        }
        $setScore->execute([$correct, $total, $total ? round($correct * 100 / $total, 2) : 0, $attemptId]);
    }

    // Exams where everyone has finished are closed; the rest stay as drafts for an admin to open.
    $new->exec("UPDATE exams e SET status = 'closed' WHERE EXISTS (SELECT 1 FROM attempts a WHERE a.exam_id = e.id)
                AND NOT EXISTS (SELECT 1 FROM attempts a WHERE a.exam_id = e.id AND a.status <> 'submitted')");

    $log("Candidates: {$counts['candidates']} copied" . ($counts['duplicates'] ? ", {$counts['duplicates']} duplicate or blank registration number(s) skipped" : '') . '.');
    $log("Finished attempts: {$counts['submitted']} ({$counts['with_answers']} with every answer, {$counts['score_only']} with the old mark only).");
    if ($counts['mark_changed']) {
        $log("  ! {$counts['mark_changed']} re-scored attempt(s) differ from the old system's stored mark. Compare them on the Results page before publishing.");
    }
    $log("Not yet written: {$counts['assigned']} assignment(s) kept." . ($counts['was_writing'] ? " {$counts['was_writing']} were mid-exam in the old system and will start again." : ''));

    audit('legacy_migration', implode(' | ', $report), 'system');
    if ($dry) {
        $new->rollBack();
        echo "\nDry run: nothing was saved.\n";
    } else {
        $new->commit();
        echo "\nMigration complete.\n";
    }
} catch (Throwable $e) {
    $new->rollBack();
    fwrite(STDERR, 'Migration failed, nothing was saved: ' . $e->getMessage() . "\n");
    exit(1);
}
