<?php
/**
 * Scheduled maintenance. Run it from cPanel > Cron Jobs, for example every 30 minutes:
 *
 *   /usr/local/bin/php /home/USERNAME/public_html/PATH/database/cron.php
 *
 * It backs up the database once a day, submits attempts whose time has run out,
 * and deletes camera snapshots older than the number of days set under System.
 *   --backup   make a backup now, whatever the time of the last one
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';

$out = [];
// 1. Daily backup.
$last = setting('last_backup');
if (in_array('--backup', $argv, true) || $last === '' || time() - strtotime($last) > 20 * 3600) {
    $out[] = 'Backup written: ' . Backup::create('daily');
}

// 2. Attempts whose time has run out (a candidate who closed the browser near the end).
$n = 0;
foreach (db()->query("SELECT * FROM attempts WHERE status = 'in_progress'")->fetchAll() as $a) {
    if (ExamService::finalizeIfExpired($a)['status'] === 'submitted') {
        $n++;
    }
}
if ($n) {
    $out[] = "$n attempt(s) submitted because their time had run out.";
}

// 3. Old camera snapshots.
$days = (int)setting('snapshot_days', '30');
if ($days > 0) {
    $removed = 0;
    foreach (glob(APP_ROOT . '/storage/snapshots/*/*.jpg') ?: [] as $f) {
        if (filemtime($f) < time() - $days * 86400) {
            @unlink($f);
            $removed++;
        }
    }
    foreach (glob(APP_ROOT . '/storage/snapshots/*', GLOB_ONLYDIR) ?: [] as $d) {
        @rmdir($d); // only succeeds when empty
    }
    if ($removed) {
        $out[] = "$removed camera snapshot(s) older than $days days deleted.";
    }
}
save_setting('last_cron', date('Y-m-d H:i:s'));
echo $out ? implode("\n", $out) . "\n" : '';
