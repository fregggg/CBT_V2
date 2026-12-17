<?php
/**
 * Exam API used by the exam screen. POST JSON:
 *   { attempt: 12, token: "...", ops: [{q: 5, c: "B"}, {q: 7, f: true}, {q: 9, c: null}],
 *     pos: 4, events: [{type: "left_page", detail: "..."}], since: 0, submit: false }
 * Every operation sets a final state, so resending the same batch is harmless.
 */
require dirname(__DIR__) . '/app/bootstrap.php';

if (!is_post()) {
    json_response(['ok' => false, 'error' => 'POST required'], 405);
}
$body = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($body)) {
    json_response(['ok' => false, 'error' => 'Bad request'], 400);
}
$_POST['_token'] = (string)($body['csrf'] ?? '');
verify_csrf();
$c = require_candidate();

$attemptId = (int)($body['attempt'] ?? 0);
$attempt = ExamService::attempt($attemptId);
if (!$attempt || (int)$attempt['candidate_id'] !== (int)$c['id']) {
    json_response(['ok' => false, 'error' => 'Exam not found.'], 404);
}

$done = function () use ($attemptId) {
    json_response(['ok' => true, 'status' => 'submitted', 'redirect' => url('done.php', ['attempt' => $attemptId])]);
};

$sessionToken = $_SESSION['exam_tokens'][$attemptId] ?? '';
$tokenOk = $attempt['status'] === 'in_progress'
    && hash_equals((string)$attempt['session_token'], (string)($body['token'] ?? ''))
    && hash_equals((string)$attempt['session_token'], (string)$sessionToken);

// Only the screen holding the exam charges time; a stale window must not keep the clock running.
if ($tokenOk) {
    $attempt = ExamService::tick($attempt);
}
$attempt = ExamService::finalizeIfExpired($attempt);
if ($attempt['status'] === 'submitted') {
    $done();
}
if ($attempt['status'] !== 'in_progress') {
    json_response(['ok' => false, 'error' => 'This exam has not been started.', 'reload' => true], 409);
}
if (!$tokenOk) {
    ExamService::event($attemptId, 'other_window', 'An older exam window was shut out (' . client_ip() . ')');
    json_response([
        'ok' => false, 'status' => 'taken_over',
        'error' => 'This exam is now open in another window or on another computer. Only one exam screen may be open at a time, so this one has been closed.',
    ], 409);
}

// Apply answer changes. Within the grace period after zero, answers still count.
$saved = 0;
$errors = [];
$ops = is_array($body['ops'] ?? null) ? array_slice($body['ops'], 0, 500) : [];
foreach ($ops as $op) {
    if (!is_array($op) || !isset($op['q'])) {
        continue;
    }
    try {
        if (array_key_exists('c', $op)) {
            $choice = $op['c'] === null || $op['c'] === '' ? null : (string)$op['c'];
            ExamService::saveAnswer($attempt, (int)$op['q'], $choice, null);
        }
        if (array_key_exists('f', $op)) {
            ExamService::saveAnswer($attempt, (int)$op['q'], null, (bool)$op['f']);
        }
        $saved++;
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

// Where the candidate is, so they continue on the same question after a power cut.
$count = count(json_decode((string)$attempt['question_order'], true) ?: []);
$pos = isset($body['pos']) ? max(0, min($count - 1, (int)$body['pos'])) : (int)$attempt['current_index'];
db()->prepare('UPDATE attempts SET last_seen_at = ?, current_index = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $pos, $attemptId]);

// Proctoring reports. These may lock or submit the exam, depending on the paper's rules.
if (!empty($body['events']) && is_array($body['events'])) {
    $attempt = ExamService::recordEvents($attempt, $body['events']);
    if ($attempt['status'] === 'submitted') {
        $done();
    }
}

if (!empty($body['submit'])) {
    $reason = $body['submit'] === 'timeout' ? 'timeout' : 'candidate';
    // The screen's clock may run fast (for example after being offline); the server decides.
    if ($reason === 'candidate' || ExamService::remainingSeconds($attempt) <= 5) {
        ExamService::submit($attemptId, $reason);
        $done();
    }
}

// Announcements for this exam (or for everyone) made since the attempt started.
$since = (int)($body['since'] ?? 0);
$s = db()->prepare(
    'SELECT id, message, level, created_at FROM announcements
     WHERE id > ? AND (exam_id IS NULL OR exam_id = ?) AND created_at >= ?
     ORDER BY id LIMIT 20'
);
$s->execute([$since, (int)$attempt['exam_id'], $attempt['started_at']]);
$announcements = $s->fetchAll();

$fresh = ExamService::attempt($attemptId);
$exam = ExamService::exam((int)$fresh['exam_id']);
json_response([
    'ok'            => true,
    'status'        => 'in_progress',
    'saved'         => $saved,
    'errors'        => $errors,
    'remaining'     => ExamService::remainingSeconds($fresh),
    'locked'        => !empty($fresh['locked_at']),
    'lock_reason'   => (string)$fresh['lock_reason'],
    'violations'    => (int)$fresh['violations'],
    'max'           => (int)$exam['proctoring'] === 1 ? (int)$exam['max_violations'] : 0,
    'announcements' => $announcements,
]);
