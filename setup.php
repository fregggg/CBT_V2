<?php
/**
 * First-time setup in the browser, for shared hosting without a command line.
 *  1. Writes config/config.php from the database details you enter.
 *  2. Creates or updates the tables.
 *  3. Creates the Head of Exam Office account if there is no staff account yet.
 * It is protected by a one-time code saved in storage/setup-code.txt, which only someone
 * with access to the hosting account (cPanel > File Manager) can read. Once a staff account
 * exists, this page does nothing.
 */
declare(strict_types=1);

$root = __DIR__;
$configFile = $root . '/config/config.php';
$codeFile = $root . '/storage/setup-code.txt';

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

if (!is_file($codeFile) && !is_file($configFile . '.done')) {
    @file_put_contents($codeFile, strtoupper(bin2hex(random_bytes(4))) . "\n");
}
$code = is_file($codeFile) ? trim((string)file_get_contents($codeFile)) : '';
$codeOk = function () use ($code): bool {
    return $code !== '' && hash_equals($code, strtoupper(trim((string)($_POST['setup_code'] ?? ''))));
};

$step = is_file($configFile) ? 'account' : 'database';
$error = '';
$done = '';
$manualConfig = '';

// ---------------------------------------------------------------- step 1: database details
if ($step === 'database' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $db = [
        'host' => trim((string)($_POST['host'] ?? 'localhost')) ?: 'localhost',
        'port' => (int)($_POST['port'] ?? 3306) ?: 3306,
        'name' => trim((string)($_POST['name'] ?? '')),
        'user' => trim((string)($_POST['user'] ?? '')),
        'password' => (string)($_POST['password'] ?? ''),
    ];
    $base = rtrim(trim((string)($_POST['base_url'] ?? '')), '/');
    if (!$codeOk()) {
        $error = 'The setup code is not correct. Open storage/setup-code.txt in cPanel File Manager and copy the code.';
    } elseif ($db['name'] === '' || $db['user'] === '') {
        $error = 'Enter the database name and user.';
    } else {
        try {
            $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['name']), $db['user'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->query('SELECT 1');
            $config = "<?php\n// Written by setup.php on " . date('Y-m-d H:i') . ". Holds passwords: never share this file.\nreturn " . var_export([
                'db' => $db,
                'base_url' => $base,
                'environment' => 'production',
                'timezone' => 'Africa/Lagos',
                'submit_grace_seconds' => 30,
                'app_key' => bin2hex(random_bytes(24)),
            ], true) . ";\n";
            if (@file_put_contents($configFile, $config) === false) {
                $manualConfig = $config;
                $error = 'The details are correct, but config/config.php could not be written. Create that file in File Manager with the text below, then reload this page.';
            } else {
                @chmod($configFile, 0640);
                header('Location: ' . strtok((string)$_SERVER['REQUEST_URI'], '?'));
                exit;
            }
        } catch (PDOException $e) {
            $error = 'Could not connect to the database: ' . $e->getMessage() . '. Check the name, user and password, and that the user has ALL PRIVILEGES on the database (cPanel > MySQL Databases).';
        }
    }
}

// ---------------------------------------------------------------- step 2: tables and first account
$log = [];
$staff = 0;
if ($step === 'account') {
    require $root . '/app/bootstrap.php';
    $staff = Installer::adminCount();
    if ($staff === 0 && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$codeOk()) {
            $error = 'The setup code is not correct. Open storage/setup-code.txt in cPanel File Manager and copy the code.';
        } else {
            try {
                $log = Installer::run();
                Installer::createHead((string)($_POST['full_name'] ?? ''), (string)($_POST['email'] ?? ''), (string)($_POST['password'] ?? ''));
                audit('setup_completed', 'Head of Exam Office ' . (string)$_POST['email'], 'system');
                @unlink($codeFile);
                @touch($configFile . '.done');
                $done = 'Setup is complete.';
                $staff = 1;
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }
    } elseif ($staff > 0) {
        @unlink($codeFile);
    }
}
$guessBase = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>CBT setup</title>
<link rel="stylesheet" href="assets/vendor/bootstrap.min.css"><link rel="stylesheet" href="assets/css/app.css">
</head>
<body style="background:linear-gradient(160deg,#0b1438,#15246a);min-height:100vh">
<main class="container py-5" style="max-width:640px">
  <div class="card shadow-lg"><div class="card-body p-4 p-md-5">
    <div class="d-flex align-items-center gap-3 mb-4">
      <img src="assets/img/logo.png" alt="" style="width:56px;height:56px;object-fit:contain">
      <div><div class="eyebrow">Computer Based Test</div><h1 class="h3 mb-0">Set up on this server</h1></div>
    </div>

    <?php if ($error): ?><div class="alert alert-danger"><?= h($error) ?></div><?php endif; ?>
    <?php if ($manualConfig): ?><textarea class="form-control font-monospace small mb-3" rows="14" readonly><?= h($manualConfig) ?></textarea><?php endif; ?>

    <?php if ($step === 'database'): ?>
      <ol class="small text-muted ps-3">
        <li>In cPanel → <strong>MySQL Databases</strong>, create a database and a user, and add the user to the database with <strong>ALL PRIVILEGES</strong>.</li>
        <li>In <strong>phpMyAdmin</strong>, select the new database and <strong>Import</strong> the database file you were given (or leave it empty for a fresh start).</li>
        <li>Open <code>storage/setup-code.txt</code> in <strong>File Manager</strong> and copy the code.</li>
      </ol>
      <form method="post" autocomplete="off">
        <div class="mb-3"><label class="form-label" for="sc">Setup code</label><input class="form-control" id="sc" name="setup_code" required></div>
        <div class="row g-3 mb-3">
          <div class="col-8"><label class="form-label" for="host">Database host</label><input class="form-control" id="host" name="host" value="<?= h($_POST['host'] ?? 'localhost') ?>"></div>
          <div class="col-4"><label class="form-label" for="port">Port</label><input class="form-control" id="port" name="port" value="<?= h($_POST['port'] ?? '3306') ?>"></div>
          <div class="col-12"><label class="form-label" for="name">Database name</label><input class="form-control" id="name" name="name" value="<?= h($_POST['name'] ?? '') ?>" placeholder="e.g. cpaneluser_cbt" required></div>
          <div class="col-md-6"><label class="form-label" for="user">Database user</label><input class="form-control" id="user" name="user" value="<?= h($_POST['user'] ?? '') ?>" required></div>
          <div class="col-md-6"><label class="form-label" for="pw">Database password</label><input class="form-control" type="password" id="pw" name="password"></div>
          <div class="col-12"><label class="form-label" for="bu">Address of this site</label><input class="form-control" id="bu" name="base_url" value="<?= h($_POST['base_url'] ?? $guessBase) ?>"><div class="form-text">Use the https:// address once SSL is on.</div></div>
        </div>
        <button class="btn btn-primary btn-lg w-100">Connect and save</button>
      </form>

    <?php elseif ($staff === 0): ?>
      <div class="alert alert-success small">Connected to the database. Now create the tables and the first account.</div>
      <form method="post" autocomplete="off">
        <div class="mb-3"><label class="form-label" for="sc">Setup code</label><input class="form-control" id="sc" name="setup_code" required><div class="form-text">From <code>storage/setup-code.txt</code>.</div></div>
        <h2 class="h5 mt-4">Head of Exam Office account</h2>
        <div class="mb-3"><label class="form-label" for="fn">Full name</label><input class="form-control" id="fn" name="full_name" required></div>
        <div class="mb-3"><label class="form-label" for="em">Email</label><input class="form-control" type="email" id="em" name="email" required></div>
        <div class="mb-4"><label class="form-label" for="pw">Password <span class="text-muted fw-normal">(at least 10 characters)</span></label><input class="form-control" type="password" id="pw" name="password" minlength="10" required></div>
        <button class="btn btn-primary btn-lg w-100">Create tables and account</button>
      </form>

    <?php else: ?>
      <div class="alert alert-success"><strong><?= $done ? h($done) : 'This system is already set up.' ?></strong></div>
      <?php if ($log): ?><ul class="small"><?php foreach ($log as $l): ?><li><?= h($l) ?></li><?php endforeach; ?></ul><?php endif; ?>
      <p class="small">Next: sign in to the Exam Office, open <strong>System &amp; backups</strong> and fix anything marked in red, then set up the daily cron job shown there. You can delete <code>setup.php</code> from the server now.</p>
      <a class="btn btn-primary" href="admin/index.php">Go to the Exam Office</a>
    <?php endif; ?>
  </div></div>
</main>
</body></html>
