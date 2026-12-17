<?php
/** Health of the installation, backups, security settings and database updates. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('settings');

if (input('download') !== '') {
    $path = Backup::path((string)input('download'));
    if (!$path) {
        flash('error', 'Backup not found.');
        redirect('admin/system.php');
    }
    audit('backup_downloaded', basename($path));
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . basename($path) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

if (is_post()) {
    verify_csrf();
    try {
        switch (input('action')) {
            case 'backup':
                $name = Backup::create('manual');
                audit('backup_created', $name);
                flash('success', "Backup $name created. Download a copy and keep it off the server too.");
                break;
            case 'delete_backup':
                $path = Backup::path((string)input('name'));
                if ($path) {
                    @unlink($path);
                    audit('backup_deleted', basename($path));
                    flash('success', 'Backup deleted.');
                }
                break;
            case 'update_db':
                $log = Installer::run();
                audit('database_updated', implode(' ', $log));
                flash('success', implode(' ', $log));
                break;
            case 'settings':
                save_setting('require_pin', input('require_pin') ? '1' : '0');
                save_setting('snapshot_days', (string)max(0, min(365, input_int('snapshot_days', 30))));
                save_setting('backup_keep', (string)max(3, min(90, input_int('backup_keep', 14))));
                audit('security_settings', 'PIN ' . (input('require_pin') ? 'required' : 'not required'));
                flash('success', 'Settings saved.');
                break;
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect('admin/system.php');
}

// ---------------------------------------------------------------- checks
$bytes = function ($n): string {
    $n = (float)$n;
    foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $u) {
        if ($n < 1024) {
            return round($n, $u === 'B' ? 0 : 1) . ' ' . $u;
        }
        $n /= 1024;
    }
    return round($n, 1) . ' PB';
};
$checks = [];
$checks[] = ['PHP version', PHP_VERSION, version_compare(PHP_VERSION, '7.4', '>=') ? (version_compare(PHP_VERSION, '8.1', '>=') ? 'ok' : 'warn') : 'bad', 'PHP 8.1 or newer is recommended (cPanel > Select PHP Version).'];
foreach (['pdo_mysql' => 'database access', 'mbstring' => 'names and text', 'zlib' => 'compressed backups', 'fileinfo' => 'checking uploads'] as $ext => $why) {
    $checks[] = ["Extension $ext", extension_loaded($ext) ? 'loaded' : 'missing', extension_loaded($ext) ? 'ok' : ($ext === 'pdo_mysql' || $ext === 'mbstring' ? 'bad' : 'warn'), "Needed for $why."];
}
$dbVersion = (string)db()->query('SELECT VERSION()')->fetchColumn();
$checks[] = ['Database server', $dbVersion, 'ok', ''];
foreach (['storage/sessions', 'storage/photos', 'storage/questions', 'storage/snapshots', 'storage/backups', 'storage/logs'] as $dir) {
    $w = is_dir(APP_ROOT . '/' . $dir) && is_writable(APP_ROOT . '/' . $dir);
    $checks[] = ["Folder $dir", $w ? 'writable' : 'not writable', $w ? 'ok' : 'bad', 'Set permissions to 755 in File Manager.'];
}
$checks[] = ['Secure connection (HTTPS)', is_https() ? 'on' : 'off', is_https() ? 'ok' : (config('environment') === 'development' ? 'warn' : 'bad'), 'Needed for camera proctoring and to protect PINs. Turn on SSL in cPanel.'];
$checks[] = ['Largest upload', ini_get('upload_max_filesize') . ' per file, ' . ini_get('post_max_size') . ' per form, ' . ini_get('max_file_uploads') . ' files', 'ok', ''];
$free = function_exists('disk_free_space') ? @disk_free_space(APP_ROOT) : false;
if ($free !== false) {
    $checks[] = ['Free disk space', $bytes($free), $free > 500 * 1024 * 1024 ? 'ok' : ($free > 100 * 1024 * 1024 ? 'warn' : 'bad'), 'Answers cannot be saved if the disk fills up.'];
}
$lastBackup = setting('last_backup');
$checks[] = ['Last backup', $lastBackup ? format_datetime($lastBackup) : 'never', $lastBackup && time() - strtotime($lastBackup) < 2 * 86400 ? 'ok' : 'warn', 'Set up the daily cron job below.'];
$lastCron = setting('last_cron');
$checks[] = ['Scheduled job (cron)', $lastCron ? 'last ran ' . format_datetime($lastCron) : 'not running', $lastCron && time() - strtotime($lastCron) < 3 * 3600 ? 'ok' : 'warn', 'See “Daily maintenance” below.'];
$checks[] = ['Mode', config('environment') === 'production' ? 'production' : 'development', config('environment') === 'production' ? 'ok' : 'warn', 'Use production on the live site so error details are hidden.'];
$noPin = (int)db()->query('SELECT COUNT(*) FROM candidates WHERE pin_hash IS NULL')->fetchColumn();
if (setting('require_pin', '1') === '1') {
    $checks[] = ['Candidates without a PIN', (string)$noPin, $noPin ? 'warn' : 'ok', 'They cannot sign in. Print PIN slips from Candidates.'];
}
$backups = Backup::all();
$cron = '/usr/local/bin/php ' . APP_ROOT . '/database/cron.php';

admin_start('System & backups', 'system');
page_head('System & backups', 'The health of this installation, database backups and sign-in security.',
    '<form method="post" class="d-inline">' . csrf_field() . '<input type="hidden" name="action" value="backup"><button class="btn btn-primary">' . icon('database') . 'Back up now</button></form>', 'Administration');
$bad = count(array_filter($checks, function ($c) { return $c[2] === 'bad'; }));
$warn = count(array_filter($checks, function ($c) { return $c[2] === 'warn'; }));
?>
<div class="row g-4">
  <div class="col-xl-7">
    <div class="card mb-4">
      <div class="card-header d-flex justify-content-between align-items-center">Health check
        <span><?= $bad ? '<span class="chip chip-danger">' . $bad . ' problem(s)</span>' : '' ?> <?= $warn ? '<span class="chip chip-warn">' . $warn . ' to look at</span>' : '' ?><?= !$bad && !$warn ? '<span class="chip chip-ok">All good</span>' : '' ?></span>
      </div>
      <div class="table-responsive"><table class="table mb-0">
        <tbody>
        <?php foreach ($checks as [$label, $value, $state, $hint]): ?>
          <tr>
            <td style="width:34px"><span class="health-dot <?= e($state) ?>"></span></td>
            <td class="fw-semibold"><?= e($label) ?></td>
            <td><?= e($value) ?><?php if ($state !== 'ok' && $hint): ?><span class="sub"><?= e($hint) ?></span><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>

    <div class="card">
      <div class="card-header d-flex justify-content-between align-items-center">Backups <span class="small text-muted">kept: newest <?= e(setting('backup_keep', '14')) ?></span></div>
      <?php if (!$backups): ?>
        <div class="empty"><?= icon('database') ?><div class="title">No backups yet</div><div>Press <em>Back up now</em>, and set up the daily job below.</div></div>
      <?php else: ?>
      <div class="table-responsive"><table class="table table-hover mb-0">
        <thead><tr><th>File</th><th>Made</th><th class="text-end">Size</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($backups as $b): ?>
          <tr>
            <td class="small"><code><?= e($b['name']) ?></code></td>
            <td class="small"><?= e(date('j M Y, g:i a', $b['time'])) ?></td>
            <td class="text-end small tabular"><?= e($bytes($b['size'])) ?></td>
            <td class="text-end text-nowrap">
              <a class="btn btn-light btn-sm" href="<?= e(url('admin/system.php', ['download' => $b['name']])) ?>"><?= icon('download') ?>Download</a>
              <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="delete_backup"><input type="hidden" name="name" value="<?= e($b['name']) ?>"><button class="btn btn-light btn-sm" data-confirm="Delete this backup?"><?= icon('trash') ?></button></form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
      <div class="card-footer small text-muted">To restore: phpMyAdmin → select the database → <em>Import</em> → choose the backup file. Keep copies off the server as well (download one after every exam day).</div>
    </div>
  </div>

  <div class="col-xl-5">
    <form method="post" class="card mb-4"><div class="card-header">Sign-in and data</div><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="settings">
      <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" role="switch" id="rp" name="require_pin" value="1"<?= setting('require_pin', '1') === '1' ? ' checked' : '' ?>>
        <label class="form-check-label" for="rp"><strong>Candidates sign in with a PIN</strong><br><span class="small text-muted">Strongly recommended. Without it anyone who knows a registration number can sign in as that candidate.</span></label></div>
      <div class="row g-3 mb-3">
        <div class="col-6"><label class="form-label" for="sd">Keep camera photos for</label><div class="input-group"><input class="form-control" type="number" min="0" max="365" id="sd" name="snapshot_days" value="<?= e(setting('snapshot_days', '30')) ?>"><span class="input-group-text">days</span></div><div class="form-text">0 = keep for ever.</div></div>
        <div class="col-6"><label class="form-label" for="bk">Backups to keep</label><input class="form-control" type="number" min="3" max="90" id="bk" name="backup_keep" value="<?= e(setting('backup_keep', '14')) ?>"></div>
      </div>
      <button class="btn btn-primary">Save</button>
    </div></form>

    <div class="card mb-4"><div class="card-header">Daily maintenance (cron job)</div><div class="card-body small">
      <p>In cPanel open <strong>Cron Jobs</strong>, choose <em>Once Per Hour</em> (or every 30 minutes), and paste this command:</p>
      <pre class="bg-light p-2 rounded user-select-all mb-2" style="white-space:pre-wrap"><?= e($cron) ?></pre>
      <p class="mb-0 text-muted">It backs up the database once a day, submits papers whose time has run out, and deletes old camera photos.</p>
    </div></div>

    <div class="card"><div class="card-header">Database</div><div class="card-body small">
      <p>Version <?= e(APP_VERSION) ?>. After uploading a newer version of the system, press <em>Update database</em> once. It adds what is new and never removes data. Make a backup first.</p>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="update_db"><button class="btn btn-light btn-sm" data-confirm="Update the database structure now? Make a backup first."><?= icon('refresh') ?>Update database</button></form>
    </div></div>
  </div>
</div>
<?php admin_end(); ?>
