<?php
/** Activity log: sign-ins, uploads, resets, time added and more. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('manage');
$pdo = db();

$where = [];
$args = [];
if (input('a') !== '') {
    $where[] = 'l.action = ?';
    $args[] = input('a');
}
if (in_array(input('who'), ['admin', 'candidate', 'system'], true)) {
    $where[] = 'l.actor_type = ?';
    $args[] = input('who');
}
if (input('from') !== '' && strtotime((string)input('from'))) {
    $where[] = 'l.created_at >= ?';
    $args[] = date('Y-m-d 00:00:00', strtotime((string)input('from')));
}
if (input('to') !== '' && strtotime((string)input('to'))) {
    $where[] = 'l.created_at <= ?';
    $args[] = date('Y-m-d 23:59:59', strtotime((string)input('to')));
}
if (input('q') !== '') {
    $q = '%' . input('q') . '%';
    $where[] = '(l.details LIKE ? OR l.ip_address LIKE ? OR ad.name LIKE ? OR c.full_name LIKE ? OR c.reg_no LIKE ?)';
    array_push($args, $q, $q, $q, $q, $q);
}
$from = "FROM audit_log l
         LEFT JOIN admins ad ON l.actor_type = 'admin' AND ad.id = l.actor_id
         LEFT JOIN candidates c ON l.actor_type = 'candidate' AND c.id = l.actor_id" . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
$s = $pdo->prepare("SELECT COUNT(*) $from");
$s->execute($args);
$p = paginate((int)$s->fetchColumn(), 100);
$s = $pdo->prepare("SELECT l.*, ad.name AS admin_name, c.full_name AS cand_name, c.reg_no $from ORDER BY l.id DESC LIMIT {$p['per_page']} OFFSET {$p['offset']}");
$s->execute($args);
$rows = $s->fetchAll();
$actions = $pdo->query('SELECT DISTINCT action FROM audit_log ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
$labels = [];
foreach ($actions as $a) {
    $labels[$a] = ucfirst(str_replace('_', ' ', $a));
}

admin_start('Activity log', 'audit');
page_head('Activity log', 'Every sign-in, upload, assignment, reset, time extension and setting change.', '', 'Administration');
render_filters([
    'q'    => ['label' => 'Search', 'type' => 'search', 'placeholder' => 'Details, person or IP address', 'col' => 'col-12 col-lg-4'],
    'a'    => ['label' => 'Event', 'options' => $labels, 'col' => 'col-6 col-lg-2'],
    'who'  => ['label' => 'By', 'options' => ['admin' => 'Staff', 'candidate' => 'Candidates', 'system' => 'System'], 'col' => 'col-6 col-lg-2'],
    'from' => ['label' => 'From', 'type' => 'date', 'col' => 'col-6 col-lg-2'],
    'to'   => ['label' => 'To', 'type' => 'date', 'col' => 'col-6 col-lg-2'],
]);
?>
<div class="card">
  <div class="card-header d-flex justify-content-between"><span class="result-count"><strong class="text-body"><?= number_format($p['total']) ?></strong> event(s)</span><span class="small text-muted">Page <?= $p['page'] ?> of <?= $p['pages'] ?></span></div>
  <?php if (!$rows): ?><div class="empty"><?= icon('log') ?><div>No events match.</div></div><?php else: ?>
  <div class="table-responsive"><table class="table table-sm">
    <thead><tr><th>Time</th><th>Who</th><th>Event</th><th>Details</th><th>IP address</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td class="small text-nowrap tabular"><?= e(format_datetime($r['created_at'], 'j M Y, g:i:s a')) ?></td>
        <td class="small"><?= $r['actor_type'] === 'admin' ? e($r['admin_name'] ?: 'Staff #' . $r['actor_id']) . '<span class="sub">Staff</span>' : ($r['actor_type'] === 'candidate' ? e($r['cand_name'] ?: 'Candidate') . '<span class="sub">' . e($r['reg_no']) . '</span>' : '<span class="text-muted">System</span>') ?></td>
        <td><span class="chip chip-plain<?= strpos($r['action'], 'failed') !== false ? ' chip-danger' : (strpos($r['action'], 'reset') !== false || strpos($r['action'], 'deleted') !== false ? ' chip-warn' : '') ?>"><?= e($labels[$r['action']] ?? $r['action']) ?></span></td>
        <td class="small" style="max-width:480px"><?= e($r['details']) ?></td>
        <td class="small text-muted tabular"><?= e($r['ip_address']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="card-footer d-flex justify-content-end"><?= pagination_links($p) ?></div>
  <?php endif; ?>
</div>
<?php admin_end(); ?>
