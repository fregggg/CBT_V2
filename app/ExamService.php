<?php
declare(strict_types=1);

/**
 * The rules of an exam attempt. The server is the authority on time and scoring:
 * the browser only displays the clock and sends answers.
 */
final class ExamService
{
    const LETTERS = ['A', 'B', 'C', 'D', 'E'];

    // ------------------------------------------------------------ lookups

    public static function exam(int $id): ?array
    {
        $s = db()->prepare('SELECT * FROM exams WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    public static function attempt(int $id): ?array
    {
        $s = db()->prepare('SELECT * FROM attempts WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    /** Exams assigned to a candidate, with attempt state. Papers of a sitting come together, in order. */
    public static function candidateExams(int $candidateId): array
    {
        $s = db()->prepare(
            "SELECT a.*, e.title, e.code, e.duration_minutes, e.status AS exam_status, e.starts_at, e.ends_at,
                    e.show_result, e.pass_mark, e.access_code, e.instructions, e.question_limit,
                    e.sitting_id, e.sitting_position, si.title AS sitting_title, si.sequential, si.description AS sitting_description,
                    (SELECT COUNT(*) FROM questions q WHERE q.exam_id = e.id) AS question_bank
             FROM attempts a JOIN exams e ON e.id = a.exam_id
             LEFT JOIN sittings si ON si.id = e.sitting_id
             WHERE a.candidate_id = ? AND e.status <> 'draft'
             ORDER BY e.sitting_position, e.id"
        );
        $s->execute([$candidateId]);
        return $s->fetchAll();
    }

    /**
     * The candidate's exams grouped for display: each group is a sitting (several papers)
     * or a single exam. Groups with work to do come first.
     */
    public static function candidateGroups(int $candidateId): array
    {
        $groups = [];
        foreach (self::candidateExams($candidateId) as $row) {
            $key = $row['sitting_id'] ? 's' . $row['sitting_id'] : 'e' . $row['exam_id'];
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'sitting'     => $row['sitting_id'] ? (int)$row['sitting_id'] : null,
                    'title'       => $row['sitting_id'] ? $row['sitting_title'] : $row['title'],
                    'description' => $row['sitting_description'] ?? null,
                    'sequential'  => (int)($row['sequential'] ?? 0) === 1,
                    'papers'      => [],
                ];
            }
            $groups[$key]['papers'][] = $row;
        }
        $rank = function (array $g): int {
            $st = array_column($g['papers'], 'status');
            $open = in_array('active', array_column($g['papers'], 'exam_status'), true);
            if (in_array('in_progress', $st, true)) {
                return 0;
            }
            if (in_array('assigned', $st, true)) {
                return $open ? 1 : 2;
            }
            return 3;
        };
        uasort($groups, function ($a, $b) use ($rank) {
            return $rank($a) <=> $rank($b);
        });
        return array_values($groups);
    }

    public static function sitting(int $id): ?array
    {
        $s = db()->prepare('SELECT * FROM sittings WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    /** Papers of a sitting in order, with question counts. */
    public static function sittingExams(int $sittingId): array
    {
        $s = db()->prepare(
            'SELECT e.*, (SELECT COUNT(*) FROM questions q WHERE q.exam_id = e.id) AS questions
             FROM exams e WHERE e.sitting_id = ? ORDER BY e.sitting_position, e.id'
        );
        $s->execute([$sittingId]);
        return $s->fetchAll();
    }

    /** Assign every paper of a sitting. Returns how many candidates received at least one new paper. */
    public static function assignSitting(int $sittingId, array $candidateIds): int
    {
        $touched = [];
        $s = db()->prepare('INSERT IGNORE INTO attempts (exam_id, candidate_id) VALUES (?, ?)');
        foreach (self::sittingExams($sittingId) as $exam) {
            foreach (array_unique(array_map('intval', $candidateIds)) as $cid) {
                $s->execute([(int)$exam['id'], $cid]);
                if ($s->rowCount()) {
                    $touched[$cid] = true;
                }
            }
        }
        return count($touched);
    }

    /** The candidate's next unfinished paper in the same sitting, if any. */
    public static function nextInSitting(array $attempt): ?array
    {
        $exam = self::exam((int)$attempt['exam_id']);
        if (!$exam || !$exam['sitting_id']) {
            return null;
        }
        $s = db()->prepare(
            "SELECT a.*, e.title FROM attempts a JOIN exams e ON e.id = a.exam_id
             WHERE a.candidate_id = ? AND e.sitting_id = ? AND a.status <> 'submitted' AND e.status <> 'draft'
             ORDER BY e.sitting_position, e.id LIMIT 1"
        );
        $s->execute([(int)$attempt['candidate_id'], (int)$exam['sitting_id']]);
        return $s->fetch() ?: null;
    }

    public static function questionCount(int $examId): int
    {
        $s = db()->prepare('SELECT COUNT(*) FROM questions WHERE exam_id = ?');
        $s->execute([$examId]);
        return (int)$s->fetchColumn();
    }

    // ------------------------------------------------------------ availability

    /** Why the exam cannot be started now, or null if it can. */
    public static function unavailableReason(array $exam, array $attempt): ?string
    {
        if ($attempt['status'] === 'submitted') {
            return 'You have already submitted this exam.';
        }
        if ($attempt['status'] === 'in_progress') {
            return null; // always allowed to continue
        }
        if ($exam['status'] !== 'active') {
            return $exam['status'] === 'closed' ? 'This exam is closed.' : 'This exam is not open yet.';
        }
        $now = time();
        if (!empty($exam['starts_at']) && strtotime($exam['starts_at']) > $now) {
            return 'This exam opens at ' . format_datetime($exam['starts_at']) . '.';
        }
        if (!empty($exam['ends_at']) && strtotime($exam['ends_at']) < $now) {
            return 'The time window for this exam has ended.';
        }
        if (self::questionCount((int)$exam['id']) === 0) {
            return 'This exam has no questions yet. Please tell the invigilator.';
        }
        // In a sitting with a fixed order, earlier papers must be submitted first.
        if (!empty($exam['sitting_id'])) {
            $s = db()->prepare(
                "SELECT e.title FROM attempts a JOIN exams e ON e.id = a.exam_id JOIN sittings si ON si.id = e.sitting_id
                 WHERE si.id = ? AND si.sequential = 1 AND a.candidate_id = ? AND a.status <> 'submitted'
                   AND (e.sitting_position < ? OR (e.sitting_position = ? AND e.id < ?))
                 ORDER BY e.sitting_position, e.id LIMIT 1"
            );
            $s->execute([(int)$exam['sitting_id'], (int)$attempt['candidate_id'], (int)$exam['sitting_position'], (int)$exam['sitting_position'], (int)$exam['id']]);
            $earlier = $s->fetchColumn();
            if ($earlier !== false) {
                return 'Finish ' . $earlier . ' first.';
            }
        }
        return null;
    }

    // ------------------------------------------------------------ time

    /** Seconds without any signal after which a pausable clock stops (computer off or disconnected). */
    const OFFLINE_GAP = 90;

    /** Exam time charged so far, including the stretch since the last signal when it still counts. */
    public static function usedSeconds(array $attempt): int
    {
        $used = (int)($attempt['time_used_seconds'] ?? 0);
        if (!empty($attempt['locked_at'])) {
            return $used; // the clock does not run while proctoring has the exam locked
        }
        $last = !empty($attempt['last_tick_at']) ? $attempt['last_tick_at'] : $attempt['started_at'];
        $gap = max(0, time() - strtotime((string)$last));
        if (!empty($attempt['pausable']) && $gap > self::OFFLINE_GAP) {
            return $used; // no signal: the computer is off, so the clock is stopped
        }
        return $used + $gap;
    }

    public static function remainingSeconds(array $attempt): int
    {
        if ($attempt['status'] !== 'in_progress' || empty($attempt['started_at'])) {
            return (int)($attempt['duration_seconds'] ?? 0);
        }
        return (int)$attempt['duration_seconds'] + (int)$attempt['extra_seconds'] - self::usedSeconds($attempt);
    }

    /**
     * Charge the time since the last signal. Called on every request from the exam screen.
     * A gap longer than OFFLINE_GAP on a pausable attempt is not charged: the candidate's
     * computer was off, and they continue with the time they had left.
     */
    public static function tick(array $attempt): array
    {
        if ($attempt['status'] !== 'in_progress' || empty($attempt['started_at'])) {
            return $attempt;
        }
        $now = time();
        $last = !empty($attempt['last_tick_at']) ? $attempt['last_tick_at'] : $attempt['started_at'];
        $gap = max(0, $now - strtotime((string)$last));
        $charge = $gap;
        $paused = false;
        if (!empty($attempt['locked_at'])) {
            $charge = 0;
        } elseif (!empty($attempt['pausable']) && $gap > self::OFFLINE_GAP) {
            $charge = 0;
            $paused = true;
        }
        $s = db()->prepare('UPDATE attempts SET time_used_seconds = time_used_seconds + ?, last_tick_at = ? WHERE id = ? AND last_tick_at <=> ?');
        $s->execute([$charge, date('Y-m-d H:i:s', $now), (int)$attempt['id'], $attempt['last_tick_at'] ?: null]);
        if ($paused && $s->rowCount()) {
            self::event((int)$attempt['id'], 'clock_paused', 'No signal for ' . format_duration($gap) . '. The clock was stopped for that time.');
        }
        return self::attempt((int)$attempt['id']);
    }

    /** Submit the attempt if its time (plus grace) has run out. Returns the fresh attempt. */
    public static function finalizeIfExpired(array $attempt): array
    {
        if ($attempt['status'] === 'in_progress'
            && self::remainingSeconds($attempt) < -(int)config('submit_grace_seconds', 30)) {
            self::submit((int)$attempt['id'], 'timeout');
            return self::attempt((int)$attempt['id']);
        }
        return $attempt;
    }

    // ------------------------------------------------------------ proctoring

    /** Event types and how they read on the monitor. Types a browser may report are marked true. */
    const EVENTS = [
        'left_page'       => ['Left the exam screen', true],
        'fullscreen_exit' => ['Left full screen', true],
        'blocked_key'     => ['Pressed a blocked key', true],
        'copy_attempt'    => ['Tried to copy, paste or print', true],
        'page_opened'     => ['Exam screen opened', true],
        'camera_blocked'  => ['Camera not available', true],
        'no_fullscreen'   => ['Full screen not supported', true],
        'other_window'    => ['Opened in another window', false],
        'started'         => ['Started the paper', false],
        'resumed'         => ['Resumed', false],
        'clock_paused'    => ['Computer off or disconnected', false],
        'locked'          => ['Locked by proctoring', false],
        'unlocked'        => ['Unlocked', false],
        'time_added'      => ['Time added', false],
        'submitted'       => ['Submitted', false],
    ];
    /** Events that count as violations. */
    const VIOLATIONS = ['left_page', 'fullscreen_exit'];

    public static function event(int $attemptId, string $type, string $detail = '', bool $counted = false): void
    {
        db()->prepare('INSERT INTO proctor_events (attempt_id, type, detail, counted) VALUES (?, ?, ?, ?)')
            ->execute([$attemptId, $type, mb_substr($detail, 0, 250), $counted ? 1 : 0]);
    }

    public static function eventLabel(string $type): string
    {
        return self::EVENTS[$type][0] ?? ucfirst(str_replace('_', ' ', $type));
    }

    /**
     * Record what the exam screen reported and apply the paper's rule when the candidate
     * reaches the violation limit: lock the exam (every Nth violation) or submit it.
     * Returns the fresh attempt.
     */
    public static function recordEvents(array $attempt, array $events): array
    {
        $exam = self::exam((int)$attempt['exam_id']);
        $proctored = (int)$exam['proctoring'] === 1;
        $counted = 0;
        $left = 0;
        foreach (array_slice($events, 0, 20) as $ev) {
            $type = is_array($ev) ? (string)($ev['type'] ?? '') : '';
            if (empty(self::EVENTS[$type][1])) {
                continue; // unknown, or not something a browser may report
            }
            $isViolation = $proctored && in_array($type, self::VIOLATIONS, true);
            self::event((int)$attempt['id'], $type, trim((string)($ev['detail'] ?? '')), $isViolation);
            $counted += $isViolation ? 1 : 0;
            $left += $type === 'left_page' ? 1 : 0;
        }
        if (!$counted && !$left) {
            return $attempt;
        }
        db()->prepare('UPDATE attempts SET violations = violations + ?, focus_losses = focus_losses + ? WHERE id = ?')
            ->execute([$counted, $left, (int)$attempt['id']]);
        $fresh = self::attempt((int)$attempt['id']);
        $max = (int)$exam['max_violations'];
        if ($proctored && $counted && $max > 0) {
            $now = (int)$fresh['violations'];
            $crossed = intdiv($now, $max) > intdiv($now - $counted, $max);
            if ($crossed && $exam['violation_action'] === 'lock') {
                self::lock((int)$attempt['id'], "$now violations. An invigilator must unlock the exam.", 'system');
            } elseif ($now >= $max && $exam['violation_action'] === 'submit') {
                self::event((int)$attempt['id'], 'submitted', "Submitted automatically after $now violations");
                self::submit((int)$attempt['id'], 'proctor');
            }
            $fresh = self::attempt((int)$attempt['id']);
        }
        return $fresh;
    }

    /** Stop the exam (and its clock) until an invigilator unlocks it. */
    public static function lock(int $attemptId, string $reason, string $by = 'admin'): void
    {
        $a = self::attempt($attemptId);
        if (!$a || $a['status'] !== 'in_progress' || !empty($a['locked_at'])) {
            return;
        }
        self::tick($a);
        db()->prepare('UPDATE attempts SET locked_at = ?, lock_reason = ? WHERE id = ? AND locked_at IS NULL')
            ->execute([date('Y-m-d H:i:s'), mb_substr($reason, 0, 250), $attemptId]);
        self::event($attemptId, 'locked', $reason);
        audit('attempt_locked', "Attempt #$attemptId: $reason", $by === 'system' ? 'system' : null);
    }

    public static function unlock(int $attemptId): void
    {
        $s = db()->prepare("UPDATE attempts SET locked_at = NULL, lock_reason = NULL, last_tick_at = ? WHERE id = ? AND locked_at IS NOT NULL AND status = 'in_progress'");
        $s->execute([date('Y-m-d H:i:s'), $attemptId]);
        if ($s->rowCount() === 0) {
            throw new RuntimeException('That exam is not locked.');
        }
        $who = current_admin();
        self::event($attemptId, 'unlocked', 'By ' . ($who['name'] ?? 'an invigilator'));
        audit('attempt_unlocked', "Attempt #$attemptId");
    }

    /** The proctoring timeline of an attempt, newest first. */
    public static function events(int $attemptId, int $limit = 200): array
    {
        $s = db()->prepare('SELECT * FROM proctor_events WHERE attempt_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit));
        $s->execute([$attemptId]);
        return $s->fetchAll();
    }

    // ------------------------------------------------------------ results

    /** Release a paper's results to its candidates, or withdraw them. */
    public static function releaseResults(int $examId, bool $release): void
    {
        $who = current_admin();
        db()->prepare('UPDATE exams SET show_result = ?, results_released_at = ?, results_released_by = ? WHERE id = ?')
            ->execute([$release ? 1 : 0, $release ? date('Y-m-d H:i:s') : null, $release ? ($who['id'] ?? null) : null, $examId]);
        audit($release ? 'results_released' : 'results_withheld', "Exam #$examId");
    }

    // ------------------------------------------------------------ start

    /**
     * Start (or resume) an attempt on this computer. Returns the session token the
     * browser must send with every answer; any older browser session stops working.
     */
    public static function start(int $attemptId): string
    {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $s = $pdo->prepare('SELECT * FROM attempts WHERE id = ? FOR UPDATE');
            $s->execute([$attemptId]);
            $attempt = $s->fetch();
            if (!$attempt || $attempt['status'] === 'submitted') {
                throw new RuntimeException('This exam has already been submitted.');
            }
            $token = bin2hex(random_bytes(24));
            $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);

            if ($attempt['status'] === 'assigned') {
                $exam = self::exam((int)$attempt['exam_id']);
                [$order, $optionOrder] = self::buildPaper($exam);
                if (!$order) {
                    throw new RuntimeException('This exam has no questions yet.');
                }
                $u = $pdo->prepare(
                    "UPDATE attempts SET status = 'in_progress', question_order = ?, option_order = ?, started_at = ?,
                            duration_seconds = ?, extra_seconds = 0, time_used_seconds = 0, last_tick_at = ?, pausable = ?, current_index = 0,
                            violations = 0, locked_at = NULL, lock_reason = NULL, last_seen_at = ?, session_token = ?, ip_address = ?, user_agent = ?
                     WHERE id = ?"
                );
                $now = date('Y-m-d H:i:s');
                $u->execute([
                    json_encode($order), $optionOrder ? json_encode($optionOrder) : null, $now,
                    (int)$exam['duration_minutes'] * 60, $now, (int)$exam['pause_offline'], $now, $token, client_ip(), $ua, $attemptId,
                ]);
                self::event($attemptId, 'started', 'From ' . client_ip());
                audit('exam_started', 'Attempt #' . $attemptId . ', exam #' . $exam['id']);
            } else {
                self::tick($attempt);
                $where = $attempt['ip_address'] && $attempt['ip_address'] !== client_ip() ? 'On a different computer (' . client_ip() . ')' : 'From ' . client_ip();
                self::event($attemptId, 'resumed', $where . ' with ' . format_duration(max(0, self::remainingSeconds(self::attempt($attemptId)))) . ' left');
                $u = $pdo->prepare('UPDATE attempts SET session_token = ?, ip_address = ?, user_agent = ?, last_seen_at = ? WHERE id = ?');
                $u->execute([$token, client_ip(), $ua, date('Y-m-d H:i:s'), $attemptId]);
                audit('exam_resumed', 'Attempt #' . $attemptId . ' from ' . client_ip());
            }
            $pdo->commit();
            return $token;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Give the exam screen being opened a new token. Any other window or tab showing this
     * attempt stops working at its next save, so only one screen can hold the exam.
     */
    public static function rotateToken(int $attemptId): string
    {
        $token = bin2hex(random_bytes(24));
        db()->prepare("UPDATE attempts SET session_token = ? WHERE id = ? AND status = 'in_progress'")->execute([$token, $attemptId]);
        return $token;
    }

    /** Choose and order the questions (and their options) for a new attempt. */
    private static function buildPaper(array $exam): array
    {
        $s = db()->prepare('SELECT id, option_a, option_b, option_c, option_d, option_e FROM questions WHERE exam_id = ? ORDER BY position, id');
        $s->execute([(int)$exam['id']]);
        $rows = $s->fetchAll();

        if ((int)$exam['shuffle_questions'] === 1) {
            shuffle($rows);
        }
        $limit = (int)$exam['question_limit'];
        if ($limit > 0 && $limit < count($rows)) {
            if ((int)$exam['shuffle_questions'] !== 1) {
                // Pick a random subset but keep the bank's order.
                $keys = (array)array_rand($rows, $limit);
                sort($keys);
                $rows = array_map(function ($k) use ($rows) { return $rows[$k]; }, $keys);
            } else {
                $rows = array_slice($rows, 0, $limit);
            }
        }

        $order = [];
        $optionOrder = [];
        foreach ($rows as $r) {
            $order[] = (int)$r['id'];
            if ((int)$exam['shuffle_options'] === 1) {
                $letters = self::availableLetters($r);
                // Keep "All of the above"-style options last.
                $fixed = [];
                $movable = [];
                foreach ($letters as $l) {
                    $text = strtolower((string)$r['option_' . strtolower($l)]);
                    if (preg_match('/\b(all|none|both)\b.*\b(above|of these|options)\b|^(a|b|c|d) (and|&) (a|b|c|d)\b/', $text)) {
                        $fixed[] = $l;
                    } else {
                        $movable[] = $l;
                    }
                }
                shuffle($movable);
                $optionOrder[(string)$r['id']] = implode('', array_merge($movable, $fixed));
            }
        }
        return [$order, $optionOrder];
    }

    private static function availableLetters(array $q): array
    {
        $out = [];
        foreach (self::LETTERS as $l) {
            $v = $q['option_' . strtolower($l)] ?? null;
            if ($v !== null && trim((string)$v) !== '') {
                $out[] = $l;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ paper

    /**
     * The questions of an attempt in the candidate's order, without correct answers.
     * Each option keeps its original letter as "key"; the screen labels them A, B, C… in display order.
     */
    public static function paper(array $attempt): array
    {
        $ids = json_decode((string)$attempt['question_order'], true) ?: [];
        if (!$ids) {
            return [];
        }
        $optionOrder = json_decode((string)($attempt['option_order'] ?? ''), true) ?: [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = db()->prepare("SELECT id, body, image, option_a, option_b, option_c, option_d, option_e FROM questions WHERE id IN ($in)");
        $s->execute($ids);
        $byId = [];
        foreach ($s->fetchAll() as $r) {
            $byId[(int)$r['id']] = $r;
        }
        $answers = self::answersFor((int)$attempt['id']);

        $paper = [];
        foreach ($ids as $id) {
            if (!isset($byId[$id])) {
                continue; // question deleted after the attempt began
            }
            $q = $byId[$id];
            $letters = isset($optionOrder[(string)$id]) ? str_split($optionOrder[(string)$id]) : self::availableLetters($q);
            $options = [];
            foreach ($letters as $l) {
                $options[] = ['key' => $l, 'text' => (string)$q['option_' . strtolower($l)]];
            }
            $paper[] = [
                'id'      => $id,
                'body'    => (string)$q['body'],
                'image'   => question_image_url($q),
                'options' => $options,
                'choice'  => $answers[$id]['choice'] ?? null,
                'flagged' => !empty($answers[$id]['flagged']),
            ];
        }
        return $paper;
    }

    public static function answersFor(int $attemptId): array
    {
        $s = db()->prepare('SELECT question_id, choice, flagged FROM answers WHERE attempt_id = ?');
        $s->execute([$attemptId]);
        $out = [];
        foreach ($s->fetchAll() as $r) {
            $out[(int)$r['question_id']] = $r;
        }
        return $out;
    }

    // ------------------------------------------------------------ answering

    /** Save one answer and/or flag. $choice null clears the answer. */
    public static function saveAnswer(array $attempt, int $questionId, ?string $choice, ?bool $flagged): void
    {
        $ids = json_decode((string)$attempt['question_order'], true) ?: [];
        if (!in_array($questionId, $ids, true)) {
            throw new InvalidArgumentException('That question is not part of your exam.');
        }
        if ($choice !== null) {
            $choice = strtoupper($choice);
            $q = db()->prepare('SELECT option_a, option_b, option_c, option_d, option_e FROM questions WHERE id = ?');
            $q->execute([$questionId]);
            $row = $q->fetch();
            if (!$row || !in_array($choice, self::availableLetters($row), true)) {
                throw new InvalidArgumentException('That option is not valid.');
            }
        }
        $current = db()->prepare('SELECT choice, flagged FROM answers WHERE attempt_id = ? AND question_id = ?');
        $current->execute([(int)$attempt['id'], $questionId]);
        $existing = $current->fetch() ?: ['choice' => null, 'flagged' => 0];

        $newChoice = $choice === null && $flagged !== null ? $existing['choice'] : $choice;
        $newFlag = $flagged === null ? (int)$existing['flagged'] : ($flagged ? 1 : 0);

        $s = db()->prepare(
            'INSERT INTO answers (attempt_id, question_id, choice, flagged) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE choice = VALUES(choice), flagged = VALUES(flagged)'
        );
        $s->execute([(int)$attempt['id'], $questionId, $newChoice, $newFlag]);
    }

    // ------------------------------------------------------------ submit & score

    public static function submit(int $attemptId, string $reason): array
    {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $s = $pdo->prepare('SELECT * FROM attempts WHERE id = ? FOR UPDATE');
            $s->execute([$attemptId]);
            $attempt = $s->fetch();
            if (!$attempt) {
                throw new RuntimeException('Attempt not found.');
            }
            if ($attempt['status'] === 'submitted') {
                $pdo->commit();
                return $attempt;
            }
            if ($attempt['status'] !== 'in_progress') {
                throw new RuntimeException('This exam has not been started.');
            }
            if ($reason !== 'proctor') {
                self::tick($attempt);
            }
            [$correct, $total] = self::grade($attempt);
            $percent = $total > 0 ? round($correct * 100 / $total, 2) : 0;
            $u = $pdo->prepare(
                "UPDATE attempts SET status = 'submitted', submitted_at = ?, submit_reason = ?, correct_count = ?,
                        total_count = ?, score_percent = ?, session_token = NULL WHERE id = ?"
            );
            $u->execute([date('Y-m-d H:i:s'), $reason, $correct, $total, $percent, $attemptId]);
            $pdo->commit();
            audit('exam_submitted', "Attempt #$attemptId ($reason): $correct/$total");
            return self::attempt($attemptId);
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** @return array{0:int,1:int} correct answers and total questions */
    public static function grade(array $attempt): array
    {
        $ids = json_decode((string)$attempt['question_order'], true) ?: [];
        if (!$ids) {
            return [0, 0];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = db()->prepare("SELECT id, correct FROM questions WHERE id IN ($in)");
        $s->execute($ids);
        $answers = self::answersFor((int)$attempt['id']);
        $correct = 0;
        $total = 0;
        foreach ($s->fetchAll() as $q) {
            $total++;
            $choice = $answers[(int)$q['id']]['choice'] ?? null;
            if ($q['correct'] === 'BONUS' || ($choice !== null && $choice === $q['correct'])) {
                $correct++;
            }
        }
        return [$correct, $total];
    }

    /** Re-score every submitted attempt of an exam, e.g. after an answer key correction. */
    public static function regradeExam(int $examId): int
    {
        $s = db()->prepare("SELECT * FROM attempts WHERE exam_id = ? AND status = 'submitted' AND question_order IS NOT NULL");
        $s->execute([$examId]);
        $u = db()->prepare('UPDATE attempts SET correct_count = ?, total_count = ?, score_percent = ? WHERE id = ?');
        $n = 0;
        foreach ($s->fetchAll() as $a) {
            [$c, $t] = self::grade($a);
            $u->execute([$c, $t, $t > 0 ? round($c * 100 / $t, 2) : 0, (int)$a['id']]);
            $n++;
        }
        return $n;
    }

    // ------------------------------------------------------------ admin actions

    /** Archive the attempt and its answers, then make it a fresh assignment. */
    public static function reset(int $attemptId, string $reason): void
    {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $attempt = self::attempt($attemptId);
            if (!$attempt) {
                throw new RuntimeException('Attempt not found.');
            }
            $snapshot = ['attempt' => $attempt, 'answers' => array_values(self::answersFor($attemptId)), 'events' => self::events($attemptId, 1000)];
            $a = $pdo->prepare('INSERT INTO attempt_archive (attempt_id, exam_id, candidate_id, snapshot, reason, archived_by) VALUES (?, ?, ?, ?, ?, ?)');
            $a->execute([$attemptId, $attempt['exam_id'], $attempt['candidate_id'], json_encode($snapshot), $reason, $_SESSION['admin_id'] ?? null]);
            $pdo->prepare('DELETE FROM answers WHERE attempt_id = ?')->execute([$attemptId]);
            $pdo->prepare('DELETE FROM proctor_events WHERE attempt_id = ?')->execute([$attemptId]);
            $pdo->prepare(
                "UPDATE attempts SET status = 'assigned', question_order = NULL, option_order = NULL, started_at = NULL,
                        duration_seconds = NULL, extra_seconds = 0, submitted_at = NULL, submit_reason = NULL,
                        correct_count = NULL, total_count = NULL, score_percent = NULL, last_seen_at = NULL,
                        focus_losses = 0, session_token = NULL, time_used_seconds = 0, last_tick_at = NULL, current_index = 0,
                        violations = 0, locked_at = NULL, lock_reason = NULL, snapshot_at = NULL WHERE id = ?"
            )->execute([$attemptId]);
            $pdo->commit();
            audit('attempt_reset', "Attempt #$attemptId reset. Reason: $reason");
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function addTime(int $attemptId, int $minutes): void
    {
        $s = db()->prepare("UPDATE attempts SET extra_seconds = extra_seconds + ? WHERE id = ? AND status = 'in_progress'");
        $s->execute([$minutes * 60, $attemptId]);
        if ($s->rowCount() === 0) {
            throw new RuntimeException('Time can only be added to an exam in progress.');
        }
        self::event($attemptId, 'time_added', "$minutes minute(s)");
        audit('time_added', "Attempt #$attemptId: $minutes minute(s)");
    }

    /** Submit every attempt still being written on these papers (e.g. when a paper is closed). Returns how many. */
    public static function submitUnfinished(array $examIds, string $reason = 'closed'): int
    {
        $ids = array_values(array_filter(array_map('intval', $examIds)));
        if (!$ids) {
            return 0;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = db()->prepare("SELECT id FROM attempts WHERE exam_id IN ($in) AND status = 'in_progress'");
        $s->execute($ids);
        $n = 0;
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $aid) {
            self::event((int)$aid, 'submitted', 'Submitted by the Exam Office when the paper was finished');
            self::submit((int)$aid, $reason);
            $n++;
        }
        if ($n) {
            audit('unfinished_submitted', "$n attempt(s) on exam(s) #" . implode(', #', $ids));
        }
        return $n;
    }

    /** Assign an exam to candidates who do not have it yet. Returns how many were added. */
    public static function assign(int $examId, array $candidateIds): int
    {
        $s = db()->prepare('INSERT IGNORE INTO attempts (exam_id, candidate_id) VALUES (?, ?)');
        $n = 0;
        foreach (array_unique(array_map('intval', $candidateIds)) as $cid) {
            $s->execute([$examId, $cid]);
            $n += $s->rowCount();
        }
        return $n;
    }

    /** Full answer review for an administrator. */
    public static function review(array $attempt): array
    {
        $ids = json_decode((string)$attempt['question_order'], true) ?: [];
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = db()->prepare("SELECT * FROM questions WHERE id IN ($in)");
        $s->execute($ids);
        $byId = [];
        foreach ($s->fetchAll() as $r) {
            $byId[(int)$r['id']] = $r;
        }
        $answers = self::answersFor((int)$attempt['id']);
        $out = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $q = $byId[$id];
                $q['choice'] = $answers[$id]['choice'] ?? null;
                $q['flagged'] = !empty($answers[$id]['flagged']);
                $out[] = $q;
            }
        }
        return $out;
    }
}
