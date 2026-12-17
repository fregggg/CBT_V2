<?php
/** One candidate: details and exam attempts. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('view');
$pdo = db();

$s = $pdo->prepare('SELECT * FROM candidates WHERE id = ?');
$s->execute([input_int('id')]);
$c = $s->fetch();
if (!$c) {
    flash('error', 'Candidate not found.');
    redirect('admin/candidates.php');
}
$FIELDS = ['reg_no', 'full_name', 'email', 'phone', 'program', 'department', 'level', 'semester'];

if (is_post()) {
    verify_csrf();
    // Invigilators may re-issue a PIN in the hall when a candidate has lost the slip.
    require_admin(input('action') === 'pin' ? 'monitor' : 'manage');
    try {
        if (input('action') === 'save') {
            $vals = [];
            foreach ($FIELDS as $f) {
                $v = (string)input($f);
                $vals[$f] = $v === '' ? null : $v;
            }
            $vals['reg_no'] = preg_replace('/\s+/', '', strtoupper((string)$vals['reg_no']));
            if ($vals['reg_no'] === '' || !$vals['full_name']) {
                throw new RuntimeException('Registration number and full name are required.');
            }
            $d = $pdo->prepare('SELECT COUNT(*) FROM candidates WHERE reg_no = ? AND id <> ?');
            $d->execute([$vals['reg_no'], $c['id']]);
            if ($d->fetchColumn()) {
                throw new RuntimeException('Another candidate already has that registration number.');
            }
            $set = implode(', ', array_map(function ($f) { return "$f = ?"; }, $FIELDS));
            $pdo->prepare("UPDATE candidates SET $set WHERE id = ?")->execute(array_merge(array_values($vals), [$c['id']]));
            audit('candidate_updated', $vals['reg_no']);
            flash('success', 'Details saved.');
        } elseif (input('action') === 'photo') {
            if (empty($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Choose a photo to upload.');
            }
            store_candidate_photo((int)$c['id'], $_FILES['photo']['tmp_name'], (int)$_FILES['photo']['size']);
            audit('photo_uploaded', $c['reg_no']);
            flash('success', 'Passport photo saved.');
        } elseif (input('action') === 'pin') {
            render_pin_slips(issue_pins([(int)$c['id']], false));
            exit;
        } elseif (input('action') === 'remove_photo') {
            if ($c['photo'] && is_file(APP_ROOT . '/storage/photos/' . basename($c['photo']))) {
                @unlink(APP_ROOT . '/storage/photos/' . basename($c['photo']));
            }
            $pdo->prepare('UPDATE candidates SET photo = NULL WHERE id = ?')->execute([$c['id']]);
            flash('success', 'Passport photo removed.');
        } elseif (input('action') === 'assign') {
            $n = ExamService::assign(input_int('exam'), [(int)$c['id']]);
            flash($n ? 'success' : 'info', $n ? 'Exam assigned.' : 'The candidate already has that exam.');
        } elseif (input('action') === 'unassign') {
            $pdo->prepare("DELETE FROM attempts WHERE id = ? AND candidate_id = ? AND status = 'assigned'")->execute([input_int('attempt'), $c['id']]);
            flash('success', 'Exam removed from this candidate.');
        } elseif (input('action') === 'delete') {
            $d = $pdo->prepare("SELECT COUNT(*) FROM attempts WHERE candidate_id = ? AND status <> 'assigned'");
            $d->execute([$c['id']]);
            if ($d->fetchColumn()) {
                throw new RuntimeException('This candidate has started or written an exam, so they cannot be deleted. Reset their attempts first if you are sure.');
            }
            $pdo->prepare('DELETE FROM candidates WHERE id = ?')->execute([$c['id']]);
            audit('candidate_deleted', $c['reg_no']);
            flash('success', $c['full_name'] . ' deleted.');
            redirect('admin/candidates.php');
        }
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('admin/candidate.php', ['id' => $c['id']]);
}

$s = $pdo->prepare('SELECT a.*, e.title, e.code, e.pass_mark FROM attempts a JOIN exams e ON e.id = a.exam_id WHERE a.candidate_id = ? ORDER BY a.created_at DESC');
$s->execute([$c['id']]);
$attempts = $s->fetchAll();
$exams = $pdo->query("SELECT id, title FROM exams WHERE status <> 'closed' ORDER BY created_at DESC")->fetchAll();
$canManage = admin_can('manage');

admin_start($c['full_name'], 'candidates', ['Candidates' => url('admin/candidates.php')]);
$hasResults = admin_can('results') && (int)db()->query("SELECT COUNT(*) FROM attempts WHERE status = 'submitted' AND candidate_id = " . (int)$c['id'])->fetchColumn() > 0;
page_head($c['full_name'], e($c['reg_no']) . ($c['program'] ? ' · ' . e($c['program']) : ''), $hasResults ? '<a class="btn btn-primary" href="' . e(url('admin/report_cards.php', ['candidate' => (int)$c['id']])) . '">' . icon('printer') . 'Report card</a>' : '', 'Candidate');
?>
<div class="row g-4">
  <div class="col-lg-5">
    <div class="card mb-4"><div class="card-body d-flex align-items-center gap-3">
      <?= passport($c, 'passport-md') ?>
      <div class="flex-grow-1">
        <div class="fw-semibold">Passport photograph</div>
        <div class="small text-muted mb-2"><?= $c['photo'] ? 'Shown on the exam screen and the live monitor.' : 'None uploaded. The nursing emblem is shown instead.' ?></div>
        <?php if ($canManage): ?>
          <form method="post" enctype="multipart/form-data" class="d-flex gap-2 flex-wrap"><?= csrf_field() ?><input type="hidden" name="action" value="photo">
            <input class="form-control form-control-sm" style="max-width:220px" type="file" name="photo" accept="image/jpeg,image/png,image/webp" required aria-label="Passport photo">
            <button class="btn btn-light btn-sm"><?= icon('upload') ?>Upload</button>
          </form>
          <?php if ($c['photo']): ?><form method="post" class="mt-1"><?= csrf_field() ?><input type="hidden" name="action" value="remove_photo"><button class="btn btn-link btn-sm text-danger p-0" data-confirm="Remove this passport photo?">Remove photo</button></form><?php endif; ?>
        <?php endif; ?>
      </div>
    </div></div>
    <div class="card mb-4"><div class="card-body d-flex align-items-center gap-3">
      <span class="ic-round"><?= icon('lock') ?></span>
      <div class="flex-grow-1">
        <div class="fw-semibold">Sign-in PIN</div>
        <div class="small text-muted"><?= $c['pin_issued_at'] ? 'Issued ' . e(format_datetime($c['pin_issued_at'])) . '. PINs are stored encrypted and cannot be looked up.' : 'No PIN issued yet: this candidate cannot sign in.' ?></div>
      </div>
      <?php if (admin_can('monitor')): ?>
        <form method="post" target="_blank"><?= csrf_field() ?><input type="hidden" name="action" value="pin"><button class="btn btn-<?= $c['pin_issued_at'] ? 'light' : 'primary' ?> btn-sm"<?= $c['pin_issued_at'] ? ' data-confirm="Issue a new PIN? The old slip stops working."' : '' ?>><?= icon('printer') ?><?= $c['pin_issued_at'] ? 'New PIN' : 'Issue PIN' ?></button></form>
      <?php endif; ?>
    </div></div>
    <form method="post" class="card"><fieldset<?= $canManage ? '' : ' disabled' ?>>
      <?= csrf_field() ?><input type="hidden" name="action" value="save">
      <div class="card-header">Details</div>
      <div class="card-body"><div class="row g-3">
        <?php foreach (['reg_no' => 'Registration number', 'full_name' => 'Full name', 'email' => 'Email', 'phone' => 'Phone', 'program' => 'Programme', 'department' => 'Department', 'level' => 'Level', 'semester' => 'Semester'] as $f => $label): ?>
          <div class="<?= in_array($f, ['reg_no', 'full_name'], true) ? 'col-12' : 'col-sm-6' ?>"><label class="form-label" for="f-<?= $f ?>"><?= $label ?></label><input class="form-control" id="f-<?= $f ?>" name="<?= $f ?>" value="<?= e($c[$f]) ?>"<?= in_array($f, ['reg_no', 'full_name'], true) ? ' required' : '' ?>></div>
        <?php endforeach; ?>
      </div></div>
      <?php if ($canManage): ?><div class="card-body border-top"><button class="btn btn-primary">Save details</button></div><?php endif; ?>
    </fieldset></form>
    <?php if ($canManage): ?>
    <form method="post" class="mt-3"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><button class="btn btn-link text-danger p-0" data-confirm="Delete this candidate?"><?= icon('trash') ?>Delete candidate</button></form>
    <?php endif; ?>
  </div>
  <div class="col-lg-7">
    <div class="card">
      <div class="card-header d-flex justify-content-between align-items-center">Exams
        <?php if ($canManage && $exams): ?>
        <form method="post" class="toolbar"><?= csrf_field() ?><input type="hidden" name="action" value="assign">
          <select class="form-select form-select-sm" name="exam" required><option value="">Assign an exam…</option><?php foreach ($exams as $x): ?><option value="<?= (int)$x['id'] ?>"><?= e($x['title']) ?></option><?php endforeach; ?></select>
          <button class="btn btn-light btn-sm"><?= icon('plus') ?>Assign</button>
        </form>
        <?php endif; ?>
      </div>
      <?php if (!$attempts): ?>
        <div class="empty"><?= icon('exam') ?><div>No exams assigned.</div></div>
      <?php else: ?>
      <div class="table-responsive"><table class="table">
        <thead><tr><th>Exam</th><th>Status</th><th class="text-end">Score</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($attempts as $a): ?>
          <tr>
            <td><?= e($a['title']) ?><div class="small text-muted"><?= e($a['code']) ?><?= $a['submitted_at'] ? ' · ' . e(format_datetime($a['submitted_at'])) : '' ?></div></td>
            <td><?= attempt_chip($a) ?></td>
            <td class="text-end tabular"><?= staff_score($a['score_percent']) ?></td>
            <td class="text-end">
              <?php if ($a['status'] !== 'assigned'): ?>
                <a class="btn btn-light btn-sm" href="<?= e(url('admin/attempt.php', ['id' => $a['id']])) ?>">View</a>
              <?php elseif ($canManage): ?>
                <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="unassign"><input type="hidden" name="attempt" value="<?= (int)$a['id'] ?>"><button class="btn btn-light btn-sm" data-confirm="Remove this exam from the candidate?">Remove</button></form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php admin_end(); ?>
