<?php
/**
 * Serves private images kept outside the web root's public folders:
 *   ?photo=<candidate id>   passport (staff, or the candidate themself)
 *   ?snap=<attempt id>[&file=<name>]   proctoring camera snapshot (staff only)
 */
require __DIR__ . '/app/bootstrap.php';

$send = function (string $path) {
    if (!is_file($path)) {
        http_response_code(404);
        exit;
    }
    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
    header('Content-Type: ' . ($types[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
    header('Cache-Control: private, max-age=3600');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
};

$admin = current_admin();
if (input('photo') !== '') {
    $id = input_int('photo');
    $me = current_candidate();
    $s = db()->prepare('SELECT photo, reg_no FROM candidates WHERE id = ?');
    $s->execute([$id]);
    $row = $s->fetch() ?: ['photo' => '', 'reg_no' => ''];
    // A student looking at their own statement on the result portal.
    $rv = $_SESSION['result_view'] ?? null;
    $portal = $rv && ($rv['until'] ?? 0) > time() && $row['reg_no'] !== '' && $rv['reg'] === $row['reg_no'];
    if (!$admin && !$portal && (!$me || (int)$me['id'] !== $id)) {
        http_response_code(403);
        exit;
    }
    $file = basename((string)$row['photo']);
    $file === '' ? http_response_code(404) : $send(APP_ROOT . '/storage/photos/' . $file);
    exit;
}

if (input('q') !== '') {
    // A question picture: staff, or a candidate whose paper (being written) contains the question.
    $qid = input_int('q');
    $s = db()->prepare('SELECT exam_id, image FROM questions WHERE id = ?');
    $s->execute([$qid]);
    $q = $s->fetch();
    $allowed = $admin !== null;
    if (!$allowed && $q && ($me = current_candidate())) {
        $a = db()->prepare("SELECT question_order FROM attempts WHERE exam_id = ? AND candidate_id = ? AND status = 'in_progress'");
        $a->execute([(int)$q['exam_id'], (int)$me['id']]);
        $order = json_decode((string)$a->fetchColumn(), true) ?: [];
        $allowed = in_array($qid, array_map('intval', $order), true);
    }
    if (!$q || !$q['image'] || !$allowed) {
        http_response_code($q && $q['image'] ? 403 : 404);
        exit;
    }
    $send(APP_ROOT . '/storage/questions/' . basename($q['image']));
}

if (input('snap') !== '') {
    if (!$admin || !admin_can('monitor')) {
        http_response_code(403);
        exit;
    }
    $dir = APP_ROOT . '/storage/snapshots/' . input_int('snap');
    $file = basename((string)input('file'));
    if ($file === '') {
        $all = glob($dir . '/*.jpg') ?: [];
        $file = $all ? basename((string)end($all)) : '';
    }
    $file === '' ? http_response_code(404) : $send($dir . '/' . $file);
    exit;
}
http_response_code(404);
