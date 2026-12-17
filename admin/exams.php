<?php
/** All papers, with filters. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('view');
$pdo = db();

$where = [];
$args = [];
$status = (string)input('status');
if (in_array($status, ['draft', 'active', 'closed'], true)) {
    $where[] = 'e.status = ?';
    $args[] = $status;
}
if (input('q') !== '') {
    $where[] = '(e.title LIKE ? OR e.code LIKE ?)';
    array_push($args, '%' . input('q') . '%', '%' . input('q') . '%');
}
$sit = (string)input('sitting');
if ($sit === 'none') {
    $where[] = 'e.sitting_id IS NULL';
} elseif ($sit !== '') {
    $where[] = 'e.sitting_id = ?';
    $args[] = (int)$sit;
}
$bank = (string)input('bank');
if ($bank === 'empty') {
    $where[] = 'NOT EXISTS (SELECT 1 FROM questions qq WHERE qq.exam_id = e.id)';
} elseif ($bank === 'ready') {
    $where[] = 'EXISTS (SELECT 1 FROM questions qq WHERE qq.exam_id = e.id)';
}
$s = $pdo->prepare(
    "SELECT e.*, si.title AS sitting_title,
            (SELECT COUNT(*) FROM questions qq WHERE qq.exam_id = e.id) AS questions,
            (SELECT COUNT(*) FROM attempts a WHERE a.exam_id = e.id) AS assigned,
            (SELECT COUNT(*) FROM attempts a WHERE a.exam_id = e.id AND a.status = 'in_progress') AS writing,
            (SELECT COUNT(*) FROM attempts a WHERE a.exam_id = e.id AND a.status = 'submitted') AS submitted
     FROM exams e LEFT JOIN sittings si ON si.id = e.sitting_id" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . "
     ORDER BY FIELD(e.status, 'active', 'draft', 'closed'), e.created_at DESC"
);
$s->execute($args);
$exams = $s->fetchAll();
$sittings = $pdo->query('SELECT id, title FROM sittings ORDER BY id DESC')->fetchAll(PDO::FETCH_KEY_PAIR);

admin_start('Papers', 'exams');
page_head('Papers', 'Each paper has its own questions, timing and settings. Group papers written together into a <a href="' . e(url('admin/sittings.php')) . '">sitting</a>.',
    admin_can('manage') ? '<a class="btn btn-primary" href="' . e(url('admin/exam_edit.php')) . '">' . icon('plus') . 'New paper</a>' : '', 'Examinations');
render_filters([
    'q'       => ['label' => 'Search', 'type' => 'search', 'placeholder' => 'Title or code'],
    'status'  => ['label' => 'Status', 'options' => ['active' => 'Available', 'draft' => 'Not available', 'closed' => 'Closed']],
    'sitting' => ['label' => 'Sitting', 'options' => ['none' => 'Not in a sitting'] + $sittings, 'col' => 'col-6 col-md-3'],
    'bank'    => ['label' => 'Questions', 'options' => ['ready' => 'Has questions', 'empty' => 'No questions yet']],
]);
?>
<div class="card">
  <div class="card-header"><span class="result-count"><?= count($exams) ?> paper(s)</span></div>
  <?php if (!$exams): ?>
    <div class="empty"><?= icon('exam') ?><div class="title">No papers found</div><div>Change the filters, or create a paper and upload its questions.</div></div>
  <?php else: ?>
  <div class="table-responsive"><table class="table table-hover">
    <thead><tr><th>Paper</th><th>Sitting</th><th>Status</th><th class="text-end">Questions</th><th class="text-end">Duration</th><th style="width:16%">Candidates</th><th>Opens</th></tr></thead>
    <tbody>
    <?php foreach ($exams as $x): $n = max(1, (int)$x['assigned']); ?>
      <tr>
        <td><a class="row-link" href="<?= e(url('admin/exam.php', ['id' => $x['id']])) ?>"><?= e($x['title']) ?></a><span class="sub"><?= e($x['code'] ?: '—') ?></span></td>
        <td class="small"><?= $x['sitting_title'] ? '<a href="' . e(url('admin/sitting.php', ['id' => $x['sitting_id']])) . '">' . e($x['sitting_title']) . '</a><span class="sub">Paper ' . (int)$x['sitting_position'] . '</span>' : '<span class="text-muted">—</span>' ?></td>
        <td><?= exam_chip($x['status']) ?></td>
        <td class="text-end tabular"><?= (int)$x['questions'] ?: '<span class="chip chip-danger chip-plain">none</span>' ?><?= (int)$x['question_limit'] > 0 ? '<span class="sub">' . (int)$x['question_limit'] . ' per candidate</span>' : '' ?></td>
        <td class="text-end tabular"><?= (int)$x['duration_minutes'] ?> min</td>
        <td>
          <div class="progress mb-1" style="height:6px"><div class="progress-bar bg-success" style="width:<?= (int)$x['submitted'] * 100 / $n ?>%"></div><div class="progress-bar bg-warning" style="width:<?= (int)$x['writing'] * 100 / $n ?>%"></div></div>
          <span class="small text-muted tabular"><?= (int)$x['submitted'] ?> / <?= (int)$x['assigned'] ?> submitted</span>
        </td>
        <td class="small"><?= $x['starts_at'] ? e(format_datetime($x['starts_at'])) : '<span class="text-muted">When opened</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php admin_end(); ?>
