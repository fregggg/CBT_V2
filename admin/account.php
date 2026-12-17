<?php
/** Change your own name and password. */
require dirname(__DIR__) . '/app/bootstrap.php';
$me = require_admin('view');

if (is_post()) {
    verify_csrf();
    $s = db()->prepare('SELECT password_hash FROM admins WHERE id = ?');
    $s->execute([$me['id']]);
    $hash = (string)$s->fetchColumn();
    $name = (string)input('name');
    $new = (string)($_POST['new_password'] ?? '');
    if (!password_verify((string)($_POST['current_password'] ?? ''), $hash)) {
        flash('error', 'Your current password is not correct.');
    } elseif ($name === '') {
        flash('error', 'Enter your name.');
    } elseif ($new !== '' && strlen($new) < 8) {
        flash('error', 'The new password must be at least 8 characters.');
    } elseif ($new !== '' && $new !== ($_POST['confirm_password'] ?? '')) {
        flash('error', 'The new passwords do not match.');
    } else {
        db()->prepare('UPDATE admins SET name = ? WHERE id = ?')->execute([$name, $me['id']]);
        if ($new !== '') {
            db()->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $me['id']]);
            audit('password_changed');
        }
        flash('success', 'Your account has been updated.');
    }
    redirect('admin/account.php');
}

admin_start('My account');
page_head('My account', e($me['email']) . ' · ' . e(ROLE_LABELS[$me['role']]));
?>
<div class="card" style="max-width:560px"><div class="card-body">
  <form method="post">
    <?= csrf_field() ?>
    <div class="mb-3"><label class="form-label" for="name">Name</label><input class="form-control" id="name" name="name" value="<?= e($me['name']) ?>" required></div>
    <div class="mb-3"><label class="form-label" for="np">New password</label><input class="form-control" type="password" id="np" name="new_password" autocomplete="new-password"><div class="form-text">Leave blank to keep your current password. At least 8 characters.</div></div>
    <div class="mb-3"><label class="form-label" for="cp">Confirm new password</label><input class="form-control" type="password" id="cp" name="confirm_password" autocomplete="new-password"></div>
    <hr>
    <div class="mb-3"><label class="form-label" for="cur">Current password</label><input class="form-control" type="password" id="cur" name="current_password" autocomplete="current-password" required><div class="form-text">Needed to save any change.</div></div>
    <button class="btn btn-primary">Save changes</button>
  </form>
</div></div>
<?php admin_end(); ?>
