<?php
/** Manage administrator accounts (super administrators only). */
require dirname(__DIR__) . '/app/bootstrap.php';
$me = require_admin('admins');
$pdo = db();

if (is_post()) {
    verify_csrf();
    try {
        $action = (string)input('action');
        if ($action === 'add') {
            $name = (string)input('name');
            $email = strtolower((string)input('email'));
            $role = (string)input('role');
            $pw = (string)($_POST['password'] ?? '');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Enter a name and a valid email address.');
            }
            if (!isset(ROLE_LABELS[$role])) {
                throw new RuntimeException('Choose a role.');
            }
            if (strlen($pw) < 8) {
                throw new RuntimeException('The password must be at least 8 characters.');
            }
            $s = $pdo->prepare('SELECT COUNT(*) FROM admins WHERE email = ?');
            $s->execute([$email]);
            if ($s->fetchColumn()) {
                throw new RuntimeException('An account with that email already exists.');
            }
            $pdo->prepare('INSERT INTO admins (name, email, password_hash, role) VALUES (?, ?, ?, ?)')->execute([$name, $email, password_hash($pw, PASSWORD_DEFAULT), $role]);
            audit('admin_created', "$email ($role)");
            flash('success', "Account created for $name. Give them the password in person.");
        } else {
            $target = input_int('admin');
            if ($target === (int)$me['id']) {
                throw new RuntimeException('You cannot change your own role or status here. Use My account.');
            }
            if ($action === 'role' && isset(ROLE_LABELS[input('role')])) {
                $pdo->prepare('UPDATE admins SET role = ? WHERE id = ?')->execute([input('role'), $target]);
                audit('admin_role', "#$target → " . input('role'));
                flash('success', 'Role updated.');
            } elseif ($action === 'toggle') {
                $pdo->prepare('UPDATE admins SET is_active = 1 - is_active WHERE id = ?')->execute([$target]);
                audit('admin_toggled', "#$target");
                flash('success', 'Account updated.');
            } elseif ($action === 'password') {
                $pw = (string)($_POST['password'] ?? '');
                if (strlen($pw) < 8) {
                    throw new RuntimeException('The password must be at least 8 characters.');
                }
                $pdo->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $target]);
                audit('admin_password_reset', "#$target");
                flash('success', 'Password changed.');
            }
        }
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('admin/admins.php');
}

$admins = $pdo->query('SELECT * FROM admins ORDER BY is_active DESC, name')->fetchAll();
admin_start('Staff accounts', 'admins');
page_head('Staff accounts', 'Who can sign in to the Exam Office, and what each person may do.', '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addModal">' . icon('plus') . 'Add staff account</button>');
?>
<div class="card mb-4"><div class="card-body small">
  <div class="row g-3">
    <div class="col-md-6 col-xl-3"><strong>Head of Exam Office</strong><br>Papers, candidates, results, staff accounts and settings. Cannot show results to students (ICT decides).</div>
    <div class="col-md-6 col-xl-3"><strong>Exam officer</strong><br>Sittings, papers, questions, candidates, resets and results. Cannot show results to students.</div>
    <div class="col-md-6 col-xl-3"><strong>ICT administrator</strong><br>Live monitor and proctoring, results, staff accounts and settings. <strong>Alone decides</strong> whether students see their results. Cannot change papers.</div>
    <div class="col-md-6 col-xl-3"><strong>Invigilator</strong><br>Live monitor: unlock, add time, submit, announcements. <em>Never sees scores or answer keys.</em></div>
  </div>
</div></div>
<div class="card"><div class="table-responsive"><table class="table">
  <thead><tr><th>Name</th><th>Role</th><th>Status</th><th>Last sign in</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($admins as $a): $self = (int)$a['id'] === (int)$me['id']; ?>
    <tr>
      <td><span class="fw-semibold"><?= e($a['name']) ?></span><?= $self ? ' <span class="chip chip-info chip-plain">you</span>' : '' ?><div class="small text-muted"><?= e($a['email']) ?></div></td>
      <td>
        <?php if ($self): ?><?= e(ROLE_LABELS[$a['role']]) ?><?php else: ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="role"><input type="hidden" name="admin" value="<?= (int)$a['id'] ?>">
          <select class="form-select form-select-sm" name="role" onchange="this.form.submit()" aria-label="Role"><?php foreach (ROLE_LABELS as $k => $l): ?><option value="<?= $k ?>"<?= $a['role'] === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
        </form><?php endif; ?>
      </td>
      <td><?= (int)$a['is_active'] ? '<span class="chip chip-ok">Active</span>' : '<span class="chip">Disabled</span>' ?></td>
      <td class="small"><?= e(format_datetime($a['last_login_at'])) ?></td>
      <td class="text-end text-nowrap">
        <?php if (!$self): ?>
          <form method="post" class="d-inline-flex gap-1"><?= csrf_field() ?><input type="hidden" name="action" value="password"><input type="hidden" name="admin" value="<?= (int)$a['id'] ?>">
            <input class="form-control form-control-sm" type="password" name="password" placeholder="New password" style="width:150px" autocomplete="new-password" aria-label="New password"><button class="btn btn-light btn-sm">Set</button></form>
          <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="admin" value="<?= (int)$a['id'] ?>"><button class="btn btn-light btn-sm"><?= (int)$a['is_active'] ? 'Disable' : 'Enable' ?></button></form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div></div>

<div class="modal fade" id="addModal" tabindex="-1" aria-labelledby="addTitle" aria-hidden="true"><div class="modal-dialog"><form method="post" class="modal-content">
  <?= csrf_field() ?><input type="hidden" name="action" value="add">
  <div class="modal-header"><h2 class="modal-title h3" id="addTitle">Add staff account</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body">
    <div class="mb-3"><label class="form-label" for="n">Name</label><input class="form-control" id="n" name="name" required></div>
    <div class="mb-3"><label class="form-label" for="em">Email</label><input class="form-control" type="email" id="em" name="email" required></div>
    <div class="mb-3"><label class="form-label" for="r">Role</label><select class="form-select" id="r" name="role"><?php foreach (ROLE_LABELS as $k => $l): ?><option value="<?= $k ?>"<?= $k === 'invigilator' ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
    <div><label class="form-label" for="pw">Password</label><input class="form-control" type="password" id="pw" name="password" minlength="8" required autocomplete="new-password"><div class="form-text">At least 8 characters. They can change it under My account.</div></div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Create account</button></div>
</form></div></div>
<?php admin_end(); ?>
