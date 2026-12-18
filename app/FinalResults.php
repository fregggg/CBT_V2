<?php
declare(strict_types=1);

/**
 * Final (semester) results uploaded by the Exam Office, and the result portal where students
 * check them with a scratch card or, when the Exam Office leaves a result open, with their surname.
 *
 * Each result (a "batch", e.g. "ND II First Semester 2025/2026") uses one grading scheme:
 *   letter  a letter grade per course (A, B, C, D ...), with no grade points and no CGPA
 *   gpa4    grade points on a 4.00 scale: points × course units, a GPA for the semester and a
 *           CGPA over every published 4.00 result of the student
 * Grades are worked out when shown, from the score (or the letter typed in the upload), so a
 * corrected grading scale applies everywhere at once.
 */
final class FinalResults
{
    const SCHEMES = [
        'letter' => 'Letter grades only (no CGPA)',
        'gpa4'   => 'Grade points, GPA and CGPA (4.00 scale)',
    ];
    const ACCESS = [
        'card' => 'Scratch card',
        'open' => 'Open: matric number and surname',
    ];

    const DEFAULT_LETTER_SCALE = "70 A Excellent\n60 B Very good\n50 C Good\n40 D Pass\n0 F Fail";
    /** NBTE grading for National Diploma programmes: lowest score, letter, grade points, remark. */
    const DEFAULT_GPA_SCALE = "75 A 4.00 Excellent\n70 AB 3.50 Very good\n65 B 3.25 Good\n60 BC 3.00 Above average\n55 C 2.75 Average\n50 CD 2.50 Fair\n45 D 2.25 Pass\n40 E 2.00 Poor pass\n0 F 0.00 Fail";
    /** Class of diploma by CGPA. */
    const DEFAULT_CLASS_SCALE = "3.50 Distinction\n3.00 Upper Credit\n2.50 Lower Credit\n2.00 Pass\n0 Fail";

    /** Words in a result upload that mean "no grade for this course". */
    const BLANKS = ['', '-', '–', '—', 'ABS', 'ABSENT', 'NIL', 'N/A', 'NA', 'NR', 'X', 'IC', 'INC'];

    // ------------------------------------------------------------------ grading scales

    public static function letterScale(): array
    {
        static $s = null;
        return $s ?? ($s = parse_grade_scale(setting('fr_letter_scale', self::DEFAULT_LETTER_SCALE)) ?: parse_grade_scale(self::DEFAULT_LETTER_SCALE));
    }

    public static function gpaScale(): array
    {
        static $s = null;
        return $s ?? ($s = self::parseGpaScale(setting('fr_gpa_scale', self::DEFAULT_GPA_SCALE)) ?: self::parseGpaScale(self::DEFAULT_GPA_SCALE));
    }

    public static function classScale(): array
    {
        static $s = null;
        return $s ?? ($s = self::parseClassScale(setting('fr_class_scale', self::DEFAULT_CLASS_SCALE)) ?: self::parseClassScale(self::DEFAULT_CLASS_SCALE));
    }

    /** "75 A 4.00 Excellent" per line, highest first; [] when unusable (a line must start at 0). */
    public static function parseGpaScale(string $text): array
    {
        $bands = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            if (!preg_match('/^\s*(\d{1,3}(?:\.\d+)?)\s*%?\s*[-:=,]?\s*([A-Za-z]{1,3}[+\-]?)\s*[-:,]?\s*(\d(?:\.\d{1,2})?)\s*[-:,]?\s*(.*)$/u', $line, $m)) {
                continue;
            }
            $min = (float)$m[1];
            $points = (float)$m[3];
            if ($min < 0 || $min > 100 || $points < 0 || $points > 5) {
                continue;
            }
            $bands[] = ['min' => $min, 'letter' => strtoupper($m[2]), 'points' => $points, 'remark' => trim($m[4])];
        }
        usort($bands, function ($a, $b) { return $b['min'] <=> $a['min']; });
        return ($bands && end($bands)['min'] == 0) ? $bands : [];
    }

    /** "3.50 Distinction" per line, highest first; [] when unusable. */
    public static function parseClassScale(string $text): array
    {
        $bands = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            if (preg_match('/^\s*(\d(?:\.\d{1,2})?)\s*[-:=,]?\s*(\S.*)$/u', $line, $m) && (float)$m[1] <= 5) {
                $bands[] = ['min' => (float)$m[1], 'name' => trim($m[2])];
            }
        }
        usort($bands, function ($a, $b) { return $b['min'] <=> $a['min']; });
        return ($bands && end($bands)['min'] == 0) ? $bands : [];
    }

    public static function scaleText(array $bands, string $scheme): string
    {
        $n = function ($v) { return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.'); };
        return implode("\n", array_map(function ($b) use ($scheme, $n) {
            if ($scheme === 'class') {
                return number_format($b['min'], 2, '.', '') . ' ' . $b['name'];
            }
            return $n($b['min']) . ' ' . $b['letter'] . ($scheme === 'gpa4' ? ' ' . number_format($b['points'], 2, '.', '') : '') . ($b['remark'] !== '' ? ' ' . $b['remark'] : '');
        }, $bands));
    }

    public static function scale(string $scheme): array
    {
        return $scheme === 'gpa4' ? self::gpaScale() : self::letterScale();
    }

    /** Letters a result upload may use for this scheme. */
    public static function letters(string $scheme): array
    {
        return array_map(function ($b) { return $b['letter']; }, self::scale($scheme));
    }

    /**
     * The grade for a score, or for a letter typed in the upload.
     * @return array{letter:string, points:?float, remark:string, pass:bool}
     */
    public static function grade(string $scheme, $score, ?string $letter = null): array
    {
        $scale = self::scale($scheme);
        $band = null;
        if ($score !== null && $score !== '') {
            foreach ($scale as $b) {
                if ((float)$score + 1e-9 >= $b['min']) {
                    $band = $b;
                    break;
                }
            }
        } elseif ($letter !== null && $letter !== '') {
            foreach ($scale as $b) {
                if ($b['letter'] === strtoupper($letter)) {
                    $band = $b;
                    break;
                }
            }
            if (!$band) {
                return ['letter' => strtoupper($letter), 'points' => null, 'remark' => '', 'pass' => true];
            }
        }
        if (!$band) {
            return ['letter' => '', 'points' => null, 'remark' => '', 'pass' => false];
        }
        $lowest = end($scale);
        return [
            'letter' => $band['letter'],
            'points' => $scheme === 'gpa4' ? (float)$band['points'] : null,
            'remark' => $band['remark'],
            'pass'   => $scheme === 'gpa4' ? (float)$band['points'] > 0 : $band['letter'] !== $lowest['letter'],
        ];
    }

    public static function classFor(?float $cgpa): string
    {
        if ($cgpa === null) {
            return '';
        }
        foreach (self::classScale() as $b) {
            if ($cgpa + 1e-9 >= $b['min']) {
                return $b['name'];
            }
        }
        return '';
    }

    /** A coloured grade badge. */
    public static function chip(string $scheme, array $g): string
    {
        if ($g['letter'] === '') {
            return '<span class="text-muted">–</span>';
        }
        $scale = self::scale($scheme);
        $tone = !$g['pass'] ? 'g-low' : ($g['letter'] === $scale[0]['letter'] ? 'g-top' : 'g-mid');
        return '<span class="grade ' . $tone . '" title="' . e($g['remark']) . '">' . e($g['letter']) . '</span>';
    }

    // ------------------------------------------------------------------ batches and courses

    public static function batch(int $id): ?array
    {
        $s = db()->prepare('SELECT * FROM result_batches WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    public static function courses(int $batchId): array
    {
        $s = db()->prepare('SELECT * FROM result_courses WHERE batch_id = ? ORDER BY position, code');
        $s->execute([$batchId]);
        return $s->fetchAll();
    }

    public static function subtitle(array $b): string
    {
        return implode(' · ', array_filter([$b['program'], $b['level'], $b['semester'], $b['session'] ? $b['session'] . ' session' : null]));
    }

    public static function normReg(string $reg): string
    {
        return mb_substr(preg_replace('/\s+/', '', strtoupper(trim($reg))), 0, 60);
    }

    public static function normCode(string $code): string
    {
        return mb_substr(preg_replace('/\s+/', '', strtoupper(trim($code))), 0, 30);
    }

    /**
     * Every student in a batch with their grades and semester totals, ordered by matric number.
     * @return array<string, array> reg_no => ['reg_no','name','grades' => [course_id => grade], 'summary' => [...]]
     */
    public static function broadsheet(array $batch): array
    {
        $courses = [];
        foreach (self::courses((int)$batch['id']) as $c) {
            $courses[(int)$c['id']] = $c;
        }
        $s = db()->prepare('SELECT s.*, c.full_name AS cand_name FROM result_scores s LEFT JOIN candidates c ON c.reg_no = s.reg_no WHERE s.batch_id = ? ORDER BY s.reg_no');
        $s->execute([(int)$batch['id']]);
        $out = [];
        foreach ($s->fetchAll() as $r) {
            $reg = $r['reg_no'];
            if (!isset($out[$reg])) {
                $out[$reg] = ['reg_no' => $reg, 'name' => ($r['cand_name'] && $r['cand_name'] !== $reg) ? $r['cand_name'] : (string)($r['full_name'] ?: $r['cand_name']), 'grades' => [], 'rows' => []];
            }
            if (!isset($courses[(int)$r['course_id']])) {
                continue;
            }
            $g = self::grade($batch['scheme'], $r['score'], $r['letter']);
            $g['score'] = $r['score'];
            $out[$reg]['grades'][(int)$r['course_id']] = $g;
            $out[$reg]['rows'][] = ['course' => $courses[(int)$r['course_id']], 'grade' => $g];
        }
        foreach ($out as &$st) {
            $st['summary'] = self::summarise($batch['scheme'], $st['rows']);
        }
        unset($st);
        uksort($out, 'strnatcasecmp');
        return $out;
    }

    /** Totals for one student's courses in one batch. */
    public static function summarise(string $scheme, array $rows): array
    {
        $units = 0.0;
        $credit = 0.0;
        $failed = [];
        foreach ($rows as $r) {
            if (!$r['grade']['pass']) {
                $failed[] = $r['course']['code'];
            }
            if ($scheme === 'gpa4' && $r['grade']['points'] !== null && (float)$r['course']['units'] > 0) {
                $units += (float)$r['course']['units'];
                $credit += (float)$r['course']['units'] * $r['grade']['points'];
            }
        }
        return [
            'courses' => count($rows),
            'passed'  => count($rows) - count($failed),
            'failed'  => $failed,
            'units'   => $units,
            'credit'  => $credit,
            'gpa'     => $scheme === 'gpa4' && $units > 0 ? round($credit / $units, 2) : null,
        ];
    }

    /**
     * A student's statement of result for one batch, or null when they have no grade in it.
     * CGPA counts this result and every 4.00-scale result of the student published before it.
     */
    public static function statement(array $batch, string $reg): ?array
    {
        $reg = self::normReg($reg);
        $s = db()->prepare('SELECT s.*, c.code, c.title, c.units, c.position FROM result_scores s JOIN result_courses c ON c.id = s.course_id
                            WHERE s.batch_id = ? AND s.reg_no = ? ORDER BY c.position, c.code');
        $s->execute([(int)$batch['id'], $reg]);
        $scores = $s->fetchAll();
        if (!$scores) {
            return null;
        }
        $rows = [];
        foreach ($scores as $r) {
            $g = self::grade($batch['scheme'], $r['score'], $r['letter']);
            $g['score'] = $r['score'];
            $rows[] = ['course' => ['code' => $r['code'], 'title' => $r['title'], 'units' => $r['units']], 'grade' => $g];
        }
        $summary = self::summarise($batch['scheme'], $rows);

        $c = db()->prepare('SELECT * FROM candidates WHERE reg_no = ?');
        $c->execute([$reg]);
        $student = $c->fetch() ?: ['id' => 0, 'reg_no' => $reg, 'full_name' => (string)$scores[0]['full_name'], 'photo' => null,
                                   'program' => $batch['program'], 'department' => null, 'level' => $batch['level'], 'semester' => $batch['semester']];
        if (trim((string)$student['full_name']) === '' || (FinalResults::normReg((string)$student['full_name']) === $reg && trim((string)$scores[0]['full_name']) !== '')) {
            $student['full_name'] = (string)$scores[0]['full_name'];
        }

        $cum = null;
        if ($batch['scheme'] === 'gpa4') {
            $q = db()->prepare("SELECT b.id, s.score, s.letter, c.units FROM result_scores s
                                JOIN result_courses c ON c.id = s.course_id JOIN result_batches b ON b.id = s.batch_id
                                WHERE s.reg_no = ? AND b.scheme = 'gpa4'
                                  AND (b.id = ? OR (b.published = 1 AND b.published_at <= COALESCE(?, NOW())))");
            $q->execute([$reg, (int)$batch['id'], $batch['published'] ? $batch['published_at'] : null]);
            $units = 0.0;
            $credit = 0.0;
            $terms = [];
            foreach ($q->fetchAll() as $r) {
                $g = self::grade('gpa4', $r['score'], $r['letter']);
                if ($g['points'] !== null && (float)$r['units'] > 0) {
                    $units += (float)$r['units'];
                    $credit += (float)$r['units'] * $g['points'];
                    $terms[(int)$r['id']] = true;
                }
            }
            $cgpa = $units > 0 ? round($credit / $units, 2) : null;
            $cum = ['units' => $units, 'credit' => $credit, 'cgpa' => $cgpa, 'class' => self::classFor($cgpa), 'terms' => count($terms)];
        }
        return ['batch' => $batch, 'student' => $student, 'rows' => $rows, 'summary' => $summary, 'cumulative' => $cum];
    }

    // ------------------------------------------------------------------ uploads

    /**
     * Read a result sheet pasted from Excel (tab-separated) or saved as CSV. Two layouts:
     *   broadsheet  Matric No | Name | FON221TC | FON222 ...   one row per student, a score or a grade per course
     *   list        Matric No | Course | Score (or Grade)       one row per student per course
     * A course heading may carry its units: "FON221TC (3)" or "FON221TC/3".
     * @return array{entries: array, courses: array, students: int, errors: string[], warnings: string[]}
     */
    public static function parseSheet(string $text, string $scheme): array
    {
        $text = to_utf8(preg_replace('/^\xEF\xBB\xBF/', '', $text));
        $lines = preg_split('/\r\n|\r|\n/', $text);
        $first = '';
        foreach ($lines as $l) {
            if (trim($l) !== '') {
                $first = $l;
                break;
            }
        }
        $delim = strpos($first, "\t") !== false ? "\t" : (substr_count($first, ';') > substr_count($first, ',') ? ';' : ',');
        $table = [];
        foreach ($lines as $l) {
            if (trim($l) === '') {
                continue;
            }
            $table[] = array_map('trim', str_getcsv($l, $delim));
        }

        $errors = [];
        $warnings = [];
        // Header: the first row that names the matric number column.
        $h = null;
        foreach (array_slice($table, 0, 15, true) as $i => $row) {
            foreach ($row as $cell) {
                if (preg_match('/\b(matric|matriculation|reg|registration|admission|exam)\b|matric|reg\.?\s*no/i', $cell)) {
                    $h = $i;
                    break 2;
                }
            }
        }
        if ($h === null) {
            return ['entries' => [], 'courses' => [], 'students' => 0, 'errors' => ['No heading row found. The first row must name the columns, starting with "Matric No".'], 'warnings' => []];
        }
        $head = $table[$h];
        $col = ['reg' => null, 'name' => null, 'course' => null, 'score' => null, 'grade' => null, 'units' => null, 'title' => null];
        foreach ($head as $i => $cell) {
            $c = strtolower($cell);
            if ($col['reg'] === null && preg_match('/matric|reg|admission|exam\s*no/', $c)) {
                $col['reg'] = $i;
            } elseif ($col['name'] === null && preg_match('/name/', $c)) {
                $col['name'] = $i;
            } elseif ($col['course'] === null && preg_match('/^course(\s*code)?$|^code$/', $c)) {
                $col['course'] = $i;
            } elseif ($col['title'] === null && preg_match('/^(course\s*)?title$/', $c)) {
                $col['title'] = $i;
            } elseif ($col['score'] === null && preg_match('/^(score|mark|marks|total\s*score|total)$/', $c)) {
                $col['score'] = $i;
            } elseif ($col['grade'] === null && preg_match('/^grade$/', $c)) {
                $col['grade'] = $i;
            } elseif ($col['units'] === null && preg_match('/^(units?|credit\s*units?|cu|credit)$/', $c)) {
                $col['units'] = $i;
            }
        }
        $long = $col['course'] !== null && ($col['score'] !== null || $col['grade'] !== null);

        // Broadsheet: every other column with a heading is a course.
        $courseCols = [];
        $courses = [];
        if (!$long) {
            $ignore = '/^(s\/?\s*n|sn|no\.?|serial|s\.?\s*no\.?|#|sex|gender|total|tcu|tcp|tgp|tu|tgp|gp|gpa|cgpa|average|avg|position|class|remarks?|status|programme|program|level|dept|department|semester|session|phone|email)$/i';
            foreach ($head as $i => $cell) {
                if ($i === $col['reg'] || $i === $col['name'] || trim($cell) === '' || preg_match($ignore, trim($cell))) {
                    continue;
                }
                $units = null;
                $label = $cell;
                if (preg_match('/[\(\[]\s*(\d{1,2}(?:\.\d)?)\s*(?:units?|u|cu|cr)?\s*[\)\]]/i', $label, $m) || preg_match('/\/\s*(\d{1,2}(?:\.\d)?)\s*(?:units?|u|cu)?\s*$/i', $label, $m)) {
                    $units = (float)$m[1];
                    $label = str_replace($m[0], '', $label);
                }
                $code = self::normCode($label);
                if ($code === '') {
                    continue;
                }
                $courseCols[$i] = $code;
                $courses[$code] = ['units' => $units, 'title' => null];
            }
            if (!$courseCols) {
                return ['entries' => [], 'courses' => [], 'students' => 0, 'errors' => ['No course columns found. After "Matric No" (and "Name"), give one column per course headed by its code, e.g. FON221TC.'], 'warnings' => []];
            }
        }

        $letters = self::letters($scheme);
        $entries = [];
        $students = [];
        $blanks = 0;
        $readCell = function (string $v, int $line, string $code) use ($letters, $scheme, &$errors, &$blanks) {
            $u = strtoupper(trim($v));
            if (in_array($u, self::BLANKS, true)) {
                $blanks++;
                return null;
            }
            if (preg_match('/^\d{1,3}(\.\d+)?$/', $u) && (float)$u <= 100) {
                return ['score' => (float)$u, 'letter' => null];
            }
            if (in_array($u, $letters, true)) {
                return ['score' => null, 'letter' => $u];
            }
            if (count($errors) < 30) {
                $errors[] = "Line $line, $code: \"$v\" is not a score (0–100) or one of the grades " . implode(', ', $letters) . ($scheme === 'letter' ? '' : ' of the 4.00 scale') . '.';
            }
            return false;
        };

        foreach ($table as $i => $row) {
            if ($i <= $h) {
                continue;
            }
            $line = $i + 1;
            $reg = self::normReg((string)($row[$col['reg']] ?? ''));
            if ($reg === '' || !preg_match('/\d/', $reg)) {
                continue; // blank rows, totals, notes under the table
            }
            $name = $col['name'] !== null ? mb_substr(trim((string)($row[$col['name']] ?? '')), 0, 160) : '';
            $students[$reg] = true;
            if ($long) {
                $code = self::normCode((string)($row[$col['course']] ?? ''));
                if ($code === '') {
                    $errors[] = "Line $line: the course code is missing.";
                    continue;
                }
                if (!isset($courses[$code])) {
                    $courses[$code] = ['units' => null, 'title' => null];
                }
                if ($col['units'] !== null && is_numeric($row[$col['units']] ?? '')) {
                    $courses[$code]['units'] = (float)$row[$col['units']];
                }
                if ($col['title'] !== null && trim((string)($row[$col['title']] ?? '')) !== '') {
                    $courses[$code]['title'] = mb_substr(trim((string)$row[$col['title']]), 0, 200);
                }
                $v = $col['score'] !== null && trim((string)($row[$col['score']] ?? '')) !== '' ? (string)$row[$col['score']] : (string)($row[$col['grade']] ?? '');
                $cell = $readCell($v, $line, $code);
                if ($cell) {
                    $entries[] = ['reg' => $reg, 'name' => $name, 'code' => $code] + $cell;
                }
                continue;
            }
            foreach ($courseCols as $ci => $code) {
                $cell = $readCell((string)($row[$ci] ?? ''), $line, $code);
                if ($cell) {
                    $entries[] = ['reg' => $reg, 'name' => $name, 'code' => $code] + $cell;
                }
            }
        }
        if (!$entries && !$errors) {
            $errors[] = 'No grades found under the heading row.';
        }
        if ($blanks) {
            $warnings[] = "$blanks empty or absent cell(s) were skipped (students who did not take the course).";
        }
        return ['entries' => $entries, 'courses' => $courses, 'students' => count($students), 'errors' => $errors, 'warnings' => $warnings];
    }

    /** Save parsed grades into a batch. A grade already there for the same student and course is replaced. */
    public static function import(int $batchId, array $parsed): array
    {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $existing = [];
            foreach (self::courses($batchId) as $c) {
                $existing[$c['code']] = $c;
            }
            $pos = $existing ? max(array_map(function ($c) { return (int)$c['position']; }, $existing)) : 0;
            $newCourses = 0;
            $ins = $pdo->prepare('INSERT INTO result_courses (batch_id, code, title, units, position) VALUES (?, ?, ?, ?, ?)');
            $upd = $pdo->prepare('UPDATE result_courses SET units = COALESCE(?, units), title = COALESCE(?, title) WHERE id = ?');
            $ids = [];
            foreach ($parsed['courses'] as $code => $info) {
                if (isset($existing[$code])) {
                    $upd->execute([$info['units'], $info['title'], $existing[$code]['id']]);
                    $ids[$code] = (int)$existing[$code]['id'];
                } else {
                    $ins->execute([$batchId, $code, $info['title'], $info['units'] ?? 0, ++$pos]);
                    $ids[$code] = (int)$pdo->lastInsertId();
                    $newCourses++;
                }
            }
            $put = $pdo->prepare('INSERT INTO result_scores (batch_id, course_id, reg_no, full_name, score, letter) VALUES (?, ?, ?, ?, ?, ?)
                                  ON DUPLICATE KEY UPDATE score = VALUES(score), letter = VALUES(letter), full_name = COALESCE(NULLIF(VALUES(full_name), \'\'), full_name)');
            foreach ($parsed['entries'] as $en) {
                $put->execute([$batchId, $ids[$en['code']], $en['reg'], $en['name'] !== '' ? $en['name'] : null, $en['score'], $en['letter']]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return ['grades' => count($parsed['entries']), 'students' => $parsed['students'], 'new_courses' => $newCourses];
    }

    // ------------------------------------------------------------------ scratch cards

    public static function formatPin(string $pin): string
    {
        return implode(' ', str_split($pin, 4));
    }

    /** Make scratch cards. Serials look like RC26-4821-0937; PINs have 12 digits. */
    public static function makeCards(int $count, int $maxUses, ?int $batchId, string $run, int $adminId): int
    {
        $pdo = db();
        $ins = $pdo->prepare('INSERT INTO scratch_cards (serial, pin, print_run, batch_id, max_uses, created_by) VALUES (?, ?, ?, ?, ?, ?)');
        $made = 0;
        $pdo->beginTransaction();
        try {
            while ($made < $count) {
                $serial = 'RC' . date('y') . '-' . sprintf('%04d', random_int(0, 9999)) . '-' . sprintf('%04d', random_int(0, 9999));
                $pin = '';
                for ($i = 0; $i < 12; $i++) {
                    $pin .= (string)random_int(0, 9);
                }
                try {
                    $ins->execute([$serial, $pin, $run, $batchId, $maxUses, $adminId]);
                    $made++;
                } catch (PDOException $e) {
                    if ($e->getCode() !== '23000') {
                        throw $e;
                    }
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $made;
    }

    public static function normSerial(string $serial): string
    {
        $s = preg_replace('/[^A-Z0-9]/', '', strtoupper($serial));
        return strlen($s) === 12 ? substr($s, 0, 4) . '-' . substr($s, 4, 4) . '-' . substr($s, 8, 4) : $s;
    }

    /**
     * Check a scratch card for a student and a result, and use it once.
     * Returns the card, or throws with a message for the student.
     */
    public static function useCard(string $serial, string $pin, string $reg, int $batchId): array
    {
        $s = db()->prepare('SELECT * FROM scratch_cards WHERE serial = ?');
        $s->execute([self::normSerial($serial)]);
        $card = $s->fetch();
        $pin = preg_replace('/\D/', '', $pin);
        if (!$card || $pin === '' || !hash_equals($card['pin'], $pin)) {
            throw new RuntimeException('The card serial number or PIN is not correct. Check the card and try again.');
        }
        if ((int)$card['disabled'] === 1) {
            throw new RuntimeException('This scratch card has been withdrawn. Please see the Exam Office.');
        }
        if ($card['reg_no'] !== null && $card['reg_no'] !== $reg) {
            throw new RuntimeException('This scratch card has already been used by another student. A card can only be used by one student.');
        }
        if ($card['batch_id'] !== null && (int)$card['batch_id'] !== $batchId) {
            throw new RuntimeException('This scratch card is for a different result. Choose the result printed on the card.');
        }
        if ((int)$card['uses'] >= (int)$card['max_uses']) {
            throw new RuntimeException('This scratch card has been used ' . (int)$card['max_uses'] . ' times, which is its limit. Get a new card to check again.');
        }
        $u = db()->prepare('UPDATE scratch_cards SET uses = uses + 1, reg_no = COALESCE(reg_no, ?), first_used_at = COALESCE(first_used_at, NOW()), last_used_at = NOW()
                            WHERE id = ? AND uses < max_uses AND (reg_no IS NULL OR reg_no = ?) AND disabled = 0');
        $u->execute([$reg, (int)$card['id'], $reg]);
        if ($u->rowCount() !== 1) {
            throw new RuntimeException('This scratch card could not be used. Please try again.');
        }
        $card['uses'] = (int)$card['uses'] + 1;
        $card['reg_no'] = $reg;
        return $card;
    }

    /** Does a name contain this surname (any one of the student's names, ignoring case)? */
    public static function nameMatches(string $fullName, string $surname): bool
    {
        $want = mb_strtolower(preg_replace('/[^\p{L}]/u', '', $surname));
        if (mb_strlen($want) < 2) {
            return false;
        }
        foreach (preg_split('/[\s,.\-]+/u', mb_strtolower($fullName)) as $part) {
            if (preg_replace('/[^\p{L}]/u', '', $part) === $want) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------ the statement of result

    /** A printable statement of result (shared by the student portal and the Exam Office). */
    public static function renderStatement(array $st, array $opt = []): string
    {
        $b = $st['batch'];
        $c = $st['student'];
        $sum = $st['summary'];
        $cum = $st['cumulative'];
        $gpa = $b['scheme'] === 'gpa4';
        $titles = (bool)array_filter($st['rows'], function ($r) { return trim((string)$r['course']['title']) !== ''; });
        $num = function ($v, int $dp = 2) { return number_format((float)$v, $dp); };
        $u = function ($v) { return rtrim(rtrim(number_format((float)$v, 1), '0'), '.'); };
        $ref = strtoupper(substr(hash_hmac('sha256', $b['id'] . '|' . $c['reg_no'], (string)config('app_key', 'cbt')), 0, 10));
        ob_start(); ?>
<main class="doc-sheet report-card statement">
  <header class="rs-head">
    <?= logo_badge() ?>
    <div class="flex-grow-1">
      <div class="inst"><?= e(setting('institution_name')) ?></div>
      <div class="motto"><?= e(setting('motto', 'Learning and Caring for Humanity')) ?></div>
      <div class="doc">Statement of Result · <?= e($b['title']) ?></div>
    </div>
    <?= passport($c, 'passport-md') ?>
  </header>

  <section class="ds-info">
    <div class="wide"><span>Student</span><b class="text-uppercase"><?= e($c['full_name']) ?></b></div>
    <div><span>Matric No.</span><b><?= e($c['reg_no']) ?></b></div>
    <div><span>Session</span><b><?= e($b['session'] ?: '—') ?></b></div>
    <div><span>Programme</span><b><?= e($b['program'] ?: ($c['program'] ?: '—')) ?></b></div>
    <div><span>Level</span><b><?= e($b['level'] ?: ($c['level'] ?: '—')) ?></b></div>
    <div><span>Semester</span><b><?= e($b['semester'] ?: '—') ?></b></div>
    <div><span>Grading</span><b><?= $gpa ? '4.00 point scale' : 'Letter grades' ?></b></div>
  </section>

  <div class="st-scroll"><table class="ds-table">
    <thead><tr>
      <th class="num">S/N</th><th>Course code</th><?php if ($titles): ?><th>Course title</th><?php endif; ?>
      <?php if ($gpa): ?><th class="num">Units</th><?php endif; ?>
      <th class="num">Score</th><th class="mid">Grade</th>
      <?php if ($gpa): ?><th class="num">Points</th><th class="num">Credit pts</th><?php endif; ?>
      <th>Remark</th>
    </tr></thead>
    <tbody>
    <?php foreach ($st['rows'] as $i => $r): $g = $r['grade']; ?>
      <tr>
        <td class="num"><?= $i + 1 ?></td>
        <td class="nowrap fw-semibold"><?= e($r['course']['code']) ?></td>
        <?php if ($titles): ?><td><?= e((string)$r['course']['title']) ?></td><?php endif; ?>
        <?php if ($gpa): ?><td class="num"><?= e($u($r['course']['units'])) ?></td><?php endif; ?>
        <td class="num"><?= $g['score'] !== null ? e($u($g['score'])) : '—' ?></td>
        <td class="mid"><?= self::chip($b['scheme'], $g) ?></td>
        <?php if ($gpa): ?>
          <td class="num"><?= $g['points'] !== null ? e($num($g['points'])) : '—' ?></td>
          <td class="num"><?= $g['points'] !== null ? e($num($g['points'] * (float)$r['course']['units'], 2)) : '—' ?></td>
        <?php endif; ?>
        <td class="nowrap <?= $g['pass'] ? 'ok' : 'bad' ?>"><?= $g['pass'] ? e($g['remark'] ?: 'Pass') : 'Fail' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <?php if ($gpa): ?>
    <tfoot><tr>
      <td></td><td colspan="<?= $titles ? 2 : 1 ?>"><b>Semester total</b></td>
      <td class="num"><b><?= e($u($sum['units'])) ?></b></td><td></td><td></td><td></td>
      <td class="num"><b><?= e($num($sum['credit'])) ?></b></td><td></td>
    </tr></tfoot>
    <?php endif; ?>
  </table></div>

  <?php if ($gpa): ?>
  <section class="ds-summary st-summary">
    <div><span>Units taken</span><b><?= e($u($sum['units'])) ?></b></div>
    <div><span>Credit points</span><b><?= e($num($sum['credit'])) ?></b></div>
    <div><span>GPA</span><b><?= $sum['gpa'] !== null ? e($num($sum['gpa'])) : '—' ?></b></div>
    <div><span>Total units</span><b><?= e($u($cum['units'])) ?></b><small>all semesters</small></div>
    <div><span>Total credit pts</span><b><?= e($num($cum['credit'])) ?></b></div>
    <div class="hl"><span>CGPA</span><b><?= $cum['cgpa'] !== null ? e($num($cum['cgpa'])) : '—' ?></b><small><?= (int)$cum['terms'] ?> semester(s)</small></div>
    <div class="hl"><span>Class</span><b class="cls"><?= e($cum['class'] ?: '—') ?></b></div>
  </section>
  <?php else: ?>
  <section class="ds-summary st-summary four">
    <div><span>Courses</span><b><?= (int)$sum['courses'] ?></b></div>
    <div><span>Passed</span><b><?= (int)$sum['passed'] ?></b></div>
    <div><span>Failed</span><b><?= count($sum['failed']) ?></b></div>
    <div class="hl"><span>Status</span><b class="cls"><?= $sum['failed'] ? 'Carry-over' : 'Passed all' ?></b></div>
  </section>
  <?php endif; ?>

  <section class="rc-verdict <?= $sum['failed'] ? 'bad' : 'ok' ?>">
    <b><?= $sum['failed']
        ? 'Carry-over: ' . e(implode(', ', $sum['failed'])) . '. Re-sit ' . (count($sum['failed']) === 1 ? 'this course' : 'these courses') . '.'
        : 'Passed all ' . (int)$sum['courses'] . ' course(s).' ?></b>
    <?php if (!$b['published']): ?><span class="ds-status">Not published<small>Exam Office copy: students cannot see this yet</small></span>
    <?php else: ?><span class="ds-status is-pub">Published<small><?= e(format_datetime($b['published_at'], 'j M Y')) ?></small></span><?php endif; ?>
  </section>

  <?php if (trim((string)$b['note']) !== ''): ?><p class="small mt-3 mb-0"><b>Note:</b> <?= e($b['note']) ?></p><?php endif; ?>

  <section class="ds-sign two">
    <?php foreach (['Exam Officer', 'Registrar / Head of Exam Office'] as $role): ?>
      <div><div class="line"></div><b><?= e($role) ?></b><div class="sub">Signature and date</div></div>
    <?php endforeach; ?>
  </section>

  <footer class="rs-foot">
    <div>Reference <b><?= e($ref) ?></b> · <?= e($opt['printed'] ?? 'Printed') ?> <?= e(date('j M Y, g:i a')) ?></div>
    <div class="text-end">Grades: <?= e(implode(', ', array_map(function ($x) use ($gpa, $u) {
        return $x['letter'] . ' ' . $u($x['min']) . '+' . ($gpa ? ' (' . number_format($x['points'], 2) . ')' : '');
    }, self::scale($b['scheme'])))) ?></div>
  </footer>
</main>
<?php
        return (string)ob_get_clean();
    }
}
