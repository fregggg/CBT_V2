<?php
/** Sittings: several papers written on the same occasion. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('view');
$pdo = db();

if (is_post()) {
    verify_csrf();
    require_admin('manage');
    $title = (string)input('title');
    if ($title === '') {
        flash('error', 'Give the sitting a title.');
        redirect('admin/sittings.php');
    }
    $date = (string)input('scheduled_for');
    $pdo->prepare('INSERT INTO sittings (title, description, sequential, scheduled_for, created_by) VALUES (?, ?, ?, ?, ?)')
        ->execute([$title, (string)input('description') ?: null, input('sequential') ? 1 : 0, $date !== '' && strtotime($date) ? date('Y-m-d', strtotime($date)) : null, current_admin()['id']]);
    $id = (int)$pdo->lastInsertId();
    $pos = 0;
    $u = $pdo->prepare('UPDATE exams SET sitting_id = ?, sitting_position = ? WHERE id = ? AND sitting_id IS NULL');
    foreach (array_map('intval', (array)($_POST['papers'] ?? [])) as $eid) {
        $u->execute([$id, ++$pos, $eid]);
    }
    audit('sitting_created', "Sitting #$id: $title ($pos paper(s))");
    flash('success', 'Sitting created.' . ($pos ? '' : ' Now add its papers.'));
    redirect('admin/sitting.php', ['id' => $id]);
}

$q = (string)input('q');
$when = (string)input('when');
$where = [];
$args = [];
if ($q !== '') {
    $where[] = 's.title LIKE ?';
    $args[] = "%$q%";
}
if ($when === 'upcoming') {
    $where[] = 's.scheduled_for >= CURDATE()';
} elseif ($when === 'past') {
    $where[] = 's.scheduled_for < CURDATE()';
}
$s = $pdo->prepare(
    "SELECT s.*,
            (SELECT COUNT(*) FROM exams e WHERE e.sitting_id = s.id) AS papers,
            (SELECT COUNT(*) FROM exams e WHERE e.sitting_id = s.id AND e.status = 'active') AS open_papers,
            (SELECT COUNT(DISTINCT a.candidate_id) FROM attempts a JOIN exams e ON e.id = a.exam_id WHERE e.sitting_id = s.id) AS candidates,
            (SELECT COUNT(*) FROM attempts a JOIN exams e ON e.id = a.exam_id WHERE e.sitting_id = s.id) AS slots,
            (SELECT COUNT(*) FROM attempts a JOIN exams e ON e.id = a.exam_id WHERE e.sitting_id = s.id AND a.status = 'submitted') AS submitted
     FROM sittings s" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . '
     ORDER BY s.scheduled_for IS NULL, s.scheduled_for DESC, s.id DESC'
);
$s->execute($args);
$sittings = $s->fetchAll();
$free = $pdo->query("SELECT id, title, code, status FROM exams WHERE sitting_id IS NULL ORDER BY created_at DESC")->fetchAll();
$canManage = admin_can('manage');

admin_start('Sittings', 'sittings');
page_head('Sittings', 'Group papers written on the same occasion, such as Paper 1, 2 and 3 of a hospital final. Assigning a candidate to a sitting assigns every paper in it.',
    $canManage ? '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newSitting">' . icon('plus') . 'New sitting</button>' : '', 'Examinations');
render_filters([
    'q'    => ['label' => 'Search', 'type' => 'search', 'placeholder' => 'Sitting title'],
    'when' => ['label' => 'Date', 'options' => ['upcoming' => 'Today and later', 'past' => 'Past'], 'all' => 'Any date', 'col' => 'col-6 col-md-3'],
]);
?>
<?php if (!$sittings): ?>
  <div class="card"><div class="empty"><?= icon('layers') ?><div class="title">No sittings yet</div><div>Create a sitting when candidates must write several papers on the same occasion.</div></div></div>
<?php else: ?>
<div class="row g-3">
  <?php foreach ($sittings as $x): $pct = $x['slots'] ? round($x['submitted'] * 100 / $x['slots']) : 0; ?>
    <div class="col-md-6 col-xl-4">
      <a class="card h-100 text-decoration-none text-body" href="<?= e(url('admin/sitting.php', ['id' => $x['id']])) ?>">
        <div class="card-body d-flex flex-column">
          <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
            <span class="paper-num"><?= icon('layers') ?></span>
            <?= (int)$x['open_papers'] ? '<span class="chip chip-ok">' . (int)$x['open_papers'] . ' open</span>' : '<span class="chip">Not open</span>' ?>
          </div>
          <h2 class="h3 mb-1"><?= e($x['title']) ?></h2>
          <div class="meta-list small mb-3">
            <span><?= icon('calendar') ?><?= $x['scheduled_for'] ? e(date('D j M Y', strtotime($x['scheduled_for']))) : 'No date' ?></span>
            <span><?= icon('exam') ?><?= (int)$x['papers'] ?> paper(s)</span>
            <span><?= icon('users') ?><?= (int)$x['candidates'] ?> candidate(s)</span>
          </div>
          <div class="mt-auto">
            <div class="d-flex justify-content-between small text-muted mb-1"><span>Papers submitted</span><span class="tabular"><?= (int)$x['submitted'] ?> / <?= (int)$x['slots'] ?></span></div>
            <div class="progress" style="height:6px"><div class="progress-bar bg-success" style="width:<?= $pct ?>%"></div></div>
          </div>
        </div>
      </a>
    </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($canManage): ?>
<div class="modal fade" id="newSitting" tabindex="-1" aria-labelledby="nsTitle" aria-hidden="true"><div class="modal-dialog modal-lg"><form method="post" class="modal-content">
  <?= csrf_field() ?>
  <div class="modal-header"><h2 class="modal-title h3" id="nsTitle">New sitting</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body">
    <div class="row g-3">
      <div class="col-md-8"><label class="form-label" for="ns-t">Title</label><input class="form-control" id="ns-t" name="title" required placeholder="e.g. BM23 / PCM24 Hospital Final Examination, June 2026"></div>
      <div class="col-md-4"><label class="form-label" for="ns-d">Date</label><input class="form-control" type="date" id="ns-d" name="scheduled_for"></div>
      <div class="col-12"><label class="form-label" for="ns-x">Note for candidates <span class="text-muted fw-normal">(optional)</span></label><input class="form-control" id="ns-x" name="description" placeholder="e.g. Write the three papers one after another. Short breaks are allowed between papers."></div>
      <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="ns-s" name="sequential" value="1" checked><label class="form-check-label" for="ns-s">Candidates must write the papers in order</label></div></div>
      <div class="col-12">
        <label class="form-label">Papers <span class="text-muted fw-normal">(optional; you can add and reorder papers later)</span></label>
        <?php if (!$free): ?><div class="small text-muted">Every paper already belongs to a sitting. Create papers from the sitting page.</div><?php endif; ?>
        <div class="border rounded-3" style="max-height:260px;overflow:auto">
          <?php foreach ($free as $f): ?>
            <label class="d-flex align-items-center gap-2 px-3 py-2 border-bottom"><input class="form-check-input mt-0" type="checkbox" name="papers[]" value="<?= (int)$f['id'] ?>"><span class="flex-grow-1"><?= e($f['title']) ?> <span class="text-muted small"><?= e($f['code']) ?></span></span><?= exam_chip($f['status']) ?></label>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Create sitting</button></div>
</form></div></div>
<?php endif; ?>
<?php admin_end(); ?>
