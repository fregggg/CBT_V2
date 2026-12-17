<?php
/** Receives a camera snapshot from the exam screen when the paper uses webcam proctoring. */
require dirname(__DIR__) . '/app/bootstrap.php';

if (!is_post()) {
    json_response(['ok' => false], 405);
}
$body = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($body)) {
    json_response(['ok' => false], 400);
}
$_POST['_token'] = (string)($body['csrf'] ?? '');
verify_csrf();
$c = require_candidate();

$attemptId = (int)($body['attempt'] ?? 0);
$attempt = ExamService::attempt($attemptId);
if (!$attempt || (int)$attempt['candidate_id'] !== (int)$c['id'] || $attempt['status'] !== 'in_progress'
    || !hash_equals((string)$attempt['session_token'], (string)($body['token'] ?? ''))) {
    json_response(['ok' => false], 409);
}
$exam = ExamService::exam((int)$attempt['exam_id']);
if ((int)$exam['webcam'] !== 1) {
    json_response(['ok' => false], 409);
}
// At most one picture every 20 seconds.
if ($attempt['snapshot_at'] && time() - strtotime($attempt['snapshot_at']) < 20) {
    json_response(['ok' => true, 'skipped' => true]);
}
$data = (string)($body['image'] ?? '');
if (strpos($data, 'data:image/jpeg;base64,') !== 0) {
    json_response(['ok' => false, 'error' => 'JPEG expected'], 422);
}
$bin = base64_decode(substr($data, 23), true);
if ($bin === false || strlen($bin) > 300000 || substr($bin, 0, 2) !== "\xFF\xD8" || !@getimagesizefromstring($bin)) {
    json_response(['ok' => false, 'error' => 'Bad image'], 422);
}
$dir = APP_ROOT . '/storage/snapshots/' . $attemptId;
if (!is_dir($dir)) {
    @mkdir($dir, 0750, true);
}
file_put_contents($dir . '/' . date('Ymd-His') . '.jpg', $bin);
db()->prepare('UPDATE attempts SET snapshot_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $attemptId]);
json_response(['ok' => true]);
