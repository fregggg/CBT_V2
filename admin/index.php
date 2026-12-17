<?php
/** Administrator sign-in. */
require dirname(__DIR__) . '/app/bootstrap.php';

if (current_admin()) {
    redirect('admin/dashboard.php');
}

$error = '';
$email = '';
if (is_post()) {
    verify_csrf();
    $email = strtolower((string)input('email'));
    $password = (string)($_POST['password'] ?? '');
    if (too_many_attempts('admin_login', 60) || too_many_attempts('admin_login', 8, 15, mb_substr($email, 0, 120))) {
        $error = 'Too many failed sign-in attempts. Wait 15 minutes and try again.';
    } else {
        $s = db()->prepare('SELECT id, password_hash, is_active FROM admins WHERE email = ?');
        $s->execute([$email]);
        $a = $s->fetch();
        if ($a && (int)$a['is_active'] === 1 && password_verify($password, $a['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION = ['admin_id' => (int)$a['id'], 'admin_seen' => time()];
            if (password_needs_rehash($a['password_hash'], PASSWORD_DEFAULT)) {
                db()->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $a['id']]);
            }
            db()->prepare('UPDATE admins SET last_login_at = NOW() WHERE id = ?')->execute([$a['id']]);
            audit('admin_login', $email, 'admin', (int)$a['id']);
            $next = (string)input('next');
            // Only follow links back into this site.
            if ($next !== '' && strpos($next, url('admin/')) === 0 && strpos($next, '//') === false) {
                header('Location: ' . $next);
                exit;
            }
            redirect('admin/dashboard.php');
        }
        audit('admin_login_failed', mb_substr($email, 0, 120), 'system');
        $error = 'The email or password is not correct.';
    }
}

auth_start('Exam Office sign in', 'Exam Office', 'Set papers, register candidates, supervise the examination hall and publish results, all in one place.', [
    ['layers', 'Group papers into sittings written on the same day'],
    ['monitor', 'Watch every candidate live and add time when needed'],
    ['results', 'Ranked results, analysis and print-ready reports'],
]);
?>
<div class="eyebrow">Staff</div>
<h2>Exam Office sign in</h2>
<p class="lead-sm">For exam officers and invigilators. Use the email and password issued by the Head of the Exam Office.</p>
<?php render_flashes(); ?>
<?php if ($error): ?><div class="alert alert-danger d-flex gap-2"><?= icon('alert', 'mt-1') ?><div><?= e($error) ?></div></div><?php endif; ?>
<form method="post" novalidate>
  <?= csrf_field() ?>
  <input type="hidden" name="next" value="<?= e((string)input('next')) ?>">
  <div class="mb-3">
    <label class="form-label" for="email">Email address</label>
    <input class="form-control form-control-lg" type="email" id="email" name="email" value="<?= e($email) ?>" autocomplete="username" required autofocus>
  </div>
  <div class="mb-4">
    <label class="form-label" for="password">Password</label>
    <input class="form-control form-control-lg" type="password" id="password" name="password" autocomplete="current-password" required>
  </div>
  <button class="btn btn-primary btn-lg w-100"><?= icon('lock') ?>Sign in</button>
</form>
<a class="portal-switch" href="<?= e(url('index.php')) ?>">
  <span class="ic" style="background:var(--brand)"><?= icon('user') ?></span>
  <span><span class="t d-block">Candidate sign in</span><span class="d">For students writing an examination</span></span>
  <span class="go"><?= icon('right') ?></span>
</a>
<?php auth_end(); ?>
