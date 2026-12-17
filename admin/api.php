<?php
/** JSON endpoints for the admin live monitor. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('monitor');

$action = (string)input('action');

if ($action === 'monitor') {
    $sittingId = input_int('sitting');
    $s = db()->prepare(
        "SELECT a.id, a.status, a.started_at, a.duration_seconds, a.extra_seconds, a.last_seen_at, a.focus_losses,
                a.question_order, a.score_percent, a.submitted_at, a.submit_reason, a.ip_address,
                a.violations, a.locked_at, a.lock_reason, a.snapshot_at, a.pausable, a.current_index,
                c.id AS candidate_id, c.full_name, c.reg_no, c.program, c.level, c.photo, e.title AS paper, e.sitting_position,
                (SELECT COUNT(*) FROM answers x WHERE x.attempt_id = a.id AND x.choice IS NOT NULL) AS answered
         FROM attempts a JOIN candidates c ON c.id = a.candidate_id JOIN exams e ON e.id = a.exam_id
         WHERE " . ($sittingId ? 'e.sitting_id = ?' : 'a.exam_id = ?') . "
         ORDER BY FIELD(a.status, 'in_progress', 'assigned', 'submitted'), c.full_name, e.sitting_position"
    );
    $s->execute([$sittingId ?: input_int('exam')]);
    $rows = [];
    $now = time();
    $seeScores = admin_can('results');
    foreach ($s->fetchAll() as $a) {
        if ($a['status'] === 'in_progress') {
            $a = array_merge($a, ExamService::finalizeIfExpired(ExamService::attempt((int)$a['id'])), array_intersect_key($a, array_flip(['answered', 'candidate_id', 'full_name', 'reg_no', 'program', 'level', 'photo', 'paper', 'sitting_position'])));
        }
        $rows[] = [
            'id'        => (int)$a['id'],
            'name'      => $a['full_name'],
            'reg_no'    => $a['reg_no'],
            'program'   => (string)$a['program'],
            'paper'     => $sittingId ? 'P' . (int)$a['sitting_position'] . ' · ' . $a['paper'] : '',
            'status'    => $a['status'],
            'answered'  => (int)$a['answered'],
            'total'     => $a['question_order'] ? count(json_decode($a['question_order'], true) ?: []) : 0,
            'remaining' => $a['status'] === 'in_progress' ? max(0, ExamService::remainingSeconds($a)) : null,
            'seen_ago'  => $a['last_seen_at'] ? $now - strtotime($a['last_seen_at']) : null,
            'focus'     => (int)$a['focus_losses'],
            'score'     => $seeScores && $a['score_percent'] !== null ? (float)$a['score_percent'] : null,
            'reason'    => $a['submit_reason'],
            'ip'        => $a['ip_address'],
            'level'     => (string)$a['level'],
            'photo'     => photo_url(['id' => $a['candidate_id'], 'photo' => $a['photo']]),
            'violations'=> (int)$a['violations'],
            'locked'    => !empty($a['locked_at']),
            'lock_reason' => (string)$a['lock_reason'],
            'pausable'  => (int)$a['pausable'] === 1,
            'question'  => (int)$a['current_index'] + 1,
            'snap'      => $a['snapshot_at'] ? url('media.php', ['snap' => (int)$a['id'], 't' => strtotime($a['snapshot_at'])]) : null,
            'snap_ago'  => $a['snapshot_at'] ? $now - strtotime($a['snapshot_at']) : null,
        ];
    }
    // Proctoring alerts for the papers being watched, newest first.
    $ev = db()->prepare(
        'SELECT pe.id, pe.attempt_id, pe.type, pe.detail, pe.counted, pe.created_at, c.full_name, c.reg_no
         FROM proctor_events pe JOIN attempts a ON a.id = pe.attempt_id JOIN candidates c ON c.id = a.candidate_id JOIN exams e ON e.id = a.exam_id
         WHERE ' . ($sittingId ? 'e.sitting_id = ?' : 'a.exam_id = ?') . " AND pe.type NOT IN ('page_opened')
         ORDER BY pe.id DESC LIMIT 60"
    );
    $ev->execute([$sittingId ?: input_int('exam')]);
    $events = array_map(function ($r) {
        return [
            'id' => (int)$r['id'], 'attempt' => (int)$r['attempt_id'], 'name' => $r['full_name'], 'reg_no' => $r['reg_no'],
            'label' => ExamService::eventLabel($r['type']), 'type' => $r['type'], 'detail' => (string)$r['detail'],
            'violation' => (int)$r['counted'] === 1, 'time' => date('g:i:s a', strtotime($r['created_at'])),
        ];
    }, $ev->fetchAll());
    json_response(['ok' => true, 'rows' => $rows, 'events' => $events, 'time' => date('g:i:s a')]);
}

if (is_post()) {
    verify_csrf();
    try {
        if ($action === 'announce') {
            $msg = trim((string)input('message'));
            if ($msg === '' || mb_strlen($msg) > 500) {
                throw new RuntimeException('Write a message of up to 500 characters.');
            }
            // Target: "s<id>" every paper of a sitting, "e<id>" one paper, or "all".
            $to = (string)input('to');
            $examIds = [null];
            if (preg_match('/^s(\d+)$/', $to, $m)) {
                $examIds = array_map('intval', array_column(ExamService::sittingExams((int)$m[1]), 'id'));
            } elseif (preg_match('/^e(\d+)$/', $to, $m)) {
                $examIds = [(int)$m[1]];
            }
            $ins = db()->prepare('INSERT INTO announcements (exam_id, message, level, created_by) VALUES (?, ?, ?, ?)');
            foreach ($examIds as $eid) {
                $ins->execute([$eid, $msg, input('level') === 'warning' ? 'warning' : 'info', current_admin()['id']]);
            }
            audit('announcement', $to . ': ' . $msg);
            json_response(['ok' => true, 'message' => 'Announcement sent. Candidates see it within 20 seconds.']);
        }
        if ($action === 'add_time') {
            $m = input_int('minutes', 5);
            if ($m < 1 || $m > 240) {
                throw new RuntimeException('Enter between 1 and 240 minutes.');
            }
            foreach ((array)($_POST['ids'] ?? [input_int('attempt')]) as $aid) {
                ExamService::addTime((int)$aid, $m);
            }
            json_response(['ok' => true, 'message' => "$m minute(s) added."]);
        }
        if ($action === 'unlock') {
            ExamService::unlock(input_int('attempt'));
            json_response(['ok' => true, 'message' => 'Exam unlocked. The candidate can continue.']);
        }
        if ($action === 'lock') {
            $who = current_admin();
            ExamService::lock(input_int('attempt'), 'Locked by ' . $who['name'] . '. Wait for the invigilator.');
            json_response(['ok' => true, 'message' => 'Exam locked.']);
        }
        if ($action === 'submit') {
            ExamService::submit(input_int('attempt'), 'admin');
            json_response(['ok' => true, 'message' => 'Exam submitted.']);
        }
    } catch (RuntimeException $e) {
        json_response(['ok' => false, 'error' => $e->getMessage()], 422);
    }
}
json_response(['ok' => false, 'error' => 'Unknown action'], 400);
