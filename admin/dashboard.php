<?php
/** Exam Office dashboard: what is happening now, what needs attention, and recent activity. */
require dirname(__DIR__) . '/app/bootstrap.php';
$me = require_admin('view');
$pdo = db();
$one = function (string $sql) use ($pdo) { return (int)$pdo->query($sql)->fetchColumn(); };

$stats = [
    'candidates' => $one('SELECT COUNT(*) FROM candidates'),
    'no_pin'     => $one('SELECT COUNT(*) FROM candidates WHERE pin_hash IS NULL'),
    'papers'     => $one('SELECT COUNT(*) FROM exams'),
    'available'  => $one("SELECT COUNT(*) FROM exams WHERE status = 'active'"),
    'writing'    => $one("SELECT COUNT(*) FROM attempts WHERE status = 'in_progress'"),
    'locked'     => $one("SELECT COUNT(*) FROM attempts WHERE status = 'in_progress' AND locked_at IS NOT NULL"),
    'nosignal'   => $one("SELECT COUNT(*) FROM attempts WHERE status = 'in_progress' AND locked_at IS NULL AND (last_seen_at IS NULL OR last_seen_at < NOW() - INTERVAL 90 SECOND)"),
    'today'      => $one("SELECT COUNT(*) FROM attempts WHERE status = 'submitted' AND submitted_at >= CURDATE()"),
    'violations' => $one('SELECT COUNT(*) FROM proctor_events WHERE counted = 1 AND created_at >= CURDATE()'),
    'unreleased' => $one("SELECT COUNT(*) FROM exams e WHERE e.show_result = 0 AND EXISTS (SELECT 1 FROM attempts a WHERE a.exam_id = e.id AND a.status = 'submitted')"),
];

// Papers available now, with live progress.
$open = $pdo->query(
    "SELECT e.*, si.title AS sitting_title,
            SUM(a.status = 'assigned') AS waiting, SUM(a.status = 'in_progress') AS writing, SUM(a.status = 'submitted') AS done,
            SUM(a.status = 'in_progress' AND a.locked_at IS NOT NULL) AS locked, COALESCE(SUM(a.violations), 0) AS violations,
            COUNT(a.id) AS assigned, (SELECT COUNT(*) FROM questions q WHERE q.exam_id = e.id) AS questions
     FROM exams e LEFT JOIN attempts a ON a.exam_id = e.id LEFT JOIN sittings si ON si.id = e.sitting_id
     WHERE e.status = 'active' GROUP BY e.id ORDER BY e.sitting_id IS NULL, e.sitting_id, e.sitting_position, e.id DESC"
)->fetchAll();

// Submissions per day, last 14 days.
$days = [];
for ($i = 13; $i >= 0; $i--) {
    $days[date('Y-m-d', strtotime("-$i day"))] = 0;
}
foreach ($pdo->query("SELECT DATE(submitted_at) d, COUNT(*) n FROM attempts WHERE status = 'submitted' AND submitted_at >= CURDATE() - INTERVAL 13 DAY GROUP BY DATE(submitted_at)") as $r) {
    if (isset($days[$r['d']])) {
        $days[$r['d']] = (int)$r['n'];
    }
}
$maxDay = max(1, max($days));
$fortnight = array_sum($days);

// Things that need attention before candidates sit.
$attention = [];
foreach ($pdo->query("SELECT e.id, e.title, (SELECT COUNT(*) FROM questions q WHERE q.exam_id = e.id) qn,
                             (SELECT COUNT(*) FROM questions q WHERE q.exam_id = e.id AND q.image IS NULL AND q.image_ref IS NOT NULL) missing,
                             (SELECT COUNT(*) FROM attempts a WHERE a.exam_id = e.id) cand
                      FROM exams e WHERE e.status <> 'closed' ORDER BY e.id DESC LIMIT 50") as $x) {
    if ((int)$x['qn'] === 0) {
        $attention[] = ['danger', $x['title'], 'has no questions yet', url('admin/exam.php', ['id' => $x['id'], 'tab' => 'questions'])];
    } elseif ((int)$x['missing'] > 0) {
        $attention[] = ['warn', $x['title'], (int)$x['missing'] . ' picture(s) still to upload', url('admin/exam.php', ['id' => $x['id'], 'tab' => 'questions', 'pic' => 'missing'])];
    }
    if ((int)$x['cand'] === 0 && (int)$x['qn'] > 0) {
        $attention[] = ['warn', $x['title'], 'no candidates assigned', url('admin/exam.php', ['id' => $x['id'], 'tab' => 'candidates'])];
    }
}
if ($stats['no_pin'] && setting('require_pin', '1') === '1') {
    array_unshift($attention, ['danger', number_format($stats['no_pin']) . ' candidate(s)', 'have no PIN and cannot sign in', url('admin/candidates.php')]);
}
$lastBackup = setting('last_backup');
if (admin_can('settings') && (!$lastBackup || time() - strtotime($lastBackup) > 2 * 86400)) {
    array_unshift($attention, ['warn', 'Backups', $lastBackup ? 'last one ' . format_datetime($lastBackup) : 'no backup has been made', url('admin/system.php')]);
}

$alerts = admin_can('monitor') ? $pdo->query(
    "SELECT pe.*, c.full_name, c.reg_no FROM proctor_events pe JOIN attempts a ON a.id = pe.attempt_id JOIN candidates c ON c.id = a.candidate_id
     WHERE (pe.counted = 1 OR pe.type IN ('locked', 'clock_paused', 'other_window')) AND pe.created_at >= CURDATE() - INTERVAL 1 DAY
     ORDER BY pe.id DESC LIMIT 7"
)->fetchAll() : [];

$pending = admin_can('results') ? $pdo->query(
    "SELECT e.id, e.title, e.pass_mark, COUNT(a.id) n, AVG(a.score_percent) avg, SUM(a.score_percent >= e.pass_mark) passed, MAX(a.submitted_at) last
     FROM exams e JOIN attempts a ON a.exam_id = e.id AND a.status = 'submitted'
     WHERE e.show_result = 0 GROUP BY e.id ORDER BY last DESC LIMIT 6"
)->fetchAll() : [];

$sittings = $pdo->query(
    "SELECT s.*, (SELECT COUNT(*) FROM exams e WHERE e.sitting_id = s.id) AS papers,
            (SELECT COUNT(DISTINCT a.candidate_id) FROM attempts a JOIN exams e ON e.id = a.exam_id WHERE e.sitting_id = s.id) AS candidates,
            (SELECT COUNT(*) FROM attempts a JOIN exams e ON e.id = a.exam_id WHERE e.sitting_id = s.id) AS slots,
            (SELECT COUNT(*) FROM attempts a JOIN exams e ON e.id = a.exam_id WHERE e.sitting_id = s.id AND a.status = 'submitted') AS submitted
     FROM sittings s WHERE s.scheduled_for >= CURDATE() - INTERVAL 1 DAY OR s.scheduled_for IS NULL OR EXISTS (SELECT 1 FROM exams e WHERE e.sitting_id = s.id AND e.status = 'active')
     ORDER BY s.scheduled_for IS NULL, s.scheduled_for LIMIT 5"
)->fetchAll();

$recent = $pdo->query(
    "SELECT a.id, a.submitted_at, a.score_percent, a.submit_reason, c.id AS cid, c.full_name, c.reg_no, c.photo, e.title
     FROM attempts a JOIN candidates c ON c.id = a.candidate_id JOIN exams e ON e.id = a.exam_id
     WHERE a.status = 'submitted' ORDER BY a.submitted_at DESC LIMIT 6"
)->fetchAll();

$hour = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
admin_start('Dashboard', 'dashboard');
$actions = '';
if (admin_can('manage')) {
    $actions .= '<a class="btn btn-light" href="' . e(url('admin/exam_edit.php')) . '">' . icon('plus') . 'New paper</a><a class="btn btn-light" href="' . e(url('admin/sittings.php')) . '">' . icon('layers') . 'Sittings</a>';
}
$actions .= '<a class="btn btn-primary" href="' . e(url('admin/monitor.php')) . '">' . icon('monitor') . 'Live monitor</a>';
page_head($greet . ', ' . explode(' ', $me['name'])[0], e(date('l j F Y')) . ' · <span class="tabular" id="clock">' . e(date('g:i a')) . '</span> · ' . e(ROLE_LABELS[$me['role']] ?? ''), $actions, 'Exam Office');
?>
<div class="kpi-grid mb-4">
  <?= stat_tile('Candidates', number_format($stats['candidates']), 'users', '', $stats['no_pin'] ? number_format($stats['no_pin']) . ' without a PIN' : 'All have PINs', url('admin/candidates.php')) ?>
  <?= stat_tile('Papers available', (string)$stats['available'], 'exam', 'green', 'of ' . $stats['papers'] . ' papers', url('admin/exams.php', ['status' => 'active'])) ?>
  <?= stat_tile('Writing now', (string)$stats['writing'], 'monitor', 'amber', $stats['locked'] ? $stats['locked'] . ' locked' : ($stats['nosignal'] ? $stats['nosignal'] . ' without signal' : 'In the examination hall'), url('admin/monitor.php')) ?>
  <?= stat_tile('Submitted today', (string)$stats['today'], 'check', '', $fortnight . ' in the last 14 days', admin_can('results') ? url('admin/results.php') : '') ?>
  <?= stat_tile('Violations today', (string)$stats['violations'], 'shield', 'red', 'Proctoring reports', url('admin/monitor.php')) ?>
  <?php if (admin_can('results')): ?><?= stat_tile('Results hidden', (string)$stats['unreleased'], 'award', '', 'Written, not yet shown to students', url('admin/exams.php')) ?><?php endif; ?>
</div>

<div class="row g-4 mb-4">
  <div class="col-xxl-8">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center"><span><span class="live-dot"></span>Available now</span><a class="small fw-normal" href="<?= e(url('admin/exams.php')) ?>">All papers</a></div>
      <?php if (!$open): ?>
        <div class="empty"><?= icon('lock') ?><div class="title">No paper is available to candidates</div><div>Papers stay closed until the Exam Office or ICT presses <em>Make available</em>.</div></div>
      <?php else: ?>
      <div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Paper</th><th class="text-end">Questions</th><th style="width:34%">Progress</th><th class="text-center">Alerts</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($open as $x): $n = max(1, (int)$x['assigned']); ?>
          <tr>
            <td><a class="row-link" href="<?= e(url('admin/exam.php', ['id' => $x['id']])) ?>"><?= e($x['title']) ?></a><span class="sub"><?= $x['sitting_title'] ? e($x['sitting_title']) . ' · Paper ' . (int)$x['sitting_position'] : e($x['code']) ?> · <?= (int)$x['duration_minutes'] ?> min<?= (int)$x['proctoring'] ? ' · proctored' : '' ?></span></td>
            <td class="text-end tabular"><?= (int)$x['questions'] ?></td>
            <td>
              <div class="progress stack mb-1" style="height:8px"><div class="progress-bar bg-success" style="width:<?= (int)$x['done'] * 100 / $n ?>%"></div><div class="progress-bar bg-warning" style="width:<?= (int)$x['writing'] * 100 / $n ?>%"></div></div>
              <div class="small text-muted tabular"><span class="dot-ok"></span><?= (int)$x['done'] ?> submitted · <span class="dot-warn"></span><?= (int)$x['writing'] ?> writing · <?= (int)$x['waiting'] ?> waiting</div>
            </td>
            <td class="text-center small"><?= (int)$x['locked'] ? '<span class="chip chip-danger">' . (int)$x['locked'] . ' locked</span>' : '' ?><?= (int)$x['violations'] ? ' <span class="chip chip-warn">' . (int)$x['violations'] . ' violations</span>' : ((int)$x['locked'] ? '' : '<span class="text-muted">—</span>') ?></td>
            <td class="text-end"><a class="btn btn-light btn-sm" href="<?= e(url('admin/monitor.php', ['exam' => $x['id']])) ?>"><?= icon('monitor') ?>Watch</a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>
  </div>
  <div class="col-xxl-4">
    <div class="card h-100">
      <div class="card-header">Needs attention</div>
      <?php if (!$attention): ?>
        <div class="empty"><?= icon('check') ?><div class="title">Everything is ready</div><div>No paper, candidate or backup needs action.</div></div>
      <?php else: ?>
      <div class="attn-list">
        <?php foreach (array_slice($attention, 0, 7) as [$tone, $what, $why, $href]): ?>
          <a class="attn <?= e($tone) ?>" href="<?= e($href) ?>"><span class="mark"><?= icon($tone === 'danger' ? 'alert' : 'flag') ?></span><span class="flex-grow-1 min-w-0"><span class="d-block fw-semibold text-truncate"><?= e($what) ?></span><span class="small text-muted"><?= e($why) ?></span></span><?= icon('right') ?></a>
        <?php endforeach; ?>
        <?php if (count($attention) > 7): ?><div class="small text-muted px-3 py-2">and <?= count($attention) - 7 ?> more</div><?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="row g-4 mb-4">
  <div class="col-xl-7">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">Papers submitted per day <span class="small text-muted fw-normal">last 14 days · <?= $fortnight ?> in all</span></div>
      <div class="card-body">
        <?php $labels = array_map(function ($d, $n) { return date('D j M', strtotime($d)) . ': ' . $n . ' submitted'; }, array_keys($days), $days); ?>
        <div class="day-chart" role="img" aria-label="Papers submitted per day over the last 14 days. <?= e(implode('; ', $labels)) ?>">
          <div class="grid-line" style="bottom:100%"><span><?= $maxDay ?></span></div>
          <div class="grid-line" style="bottom:50%"><span><?= $maxDay > 1 ? round($maxDay / 2) : '' ?></span></div>
          <?php $i = 0; foreach ($days as $d => $n): $i++; $isToday = $d === date('Y-m-d'); ?>
            <div class="day<?= $isToday ? ' today' : '' ?>" tabindex="0" data-tip="<?= e(date('l j M', strtotime($d))) ?> · <?= $n ?> submitted">
              <?php if ($isToday && $n > 0): ?><span class="val tabular"><?= $n ?></span><?php endif; ?>
              <span class="bar" style="height:<?= $n ? max(3, round($n * 100 / $maxDay)) : 0 ?>%"></span>
              <span class="lbl"><?= $i % 2 === 0 || $isToday ? e($isToday ? 'Today' : date('j M', strtotime($d))) : '' ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  </div>
  <div class="col-xl-5">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center"><span><span class="live-dot"></span>Proctoring alerts</span><a class="small fw-normal" href="<?= e(url('admin/monitor.php')) ?>">Live monitor</a></div>
      <?php if (!$alerts): ?>
        <div class="empty"><?= icon('shield') ?><div class="title">No alerts in the last day</div><div>Violations, locks and power cuts appear here.</div></div>
      <?php else: ?>
      <div class="alert-feed">
        <?php foreach ($alerts as $ev): ?>
          <div class="item <?= (int)$ev['counted'] ? 'v' : ($ev['type'] === 'locked' ? 'l' : '') ?>"><span class="bullet"></span>
            <div class="flex-grow-1"><a class="fw-semibold text-decoration-none" href="<?= e(url('admin/attempt.php', ['id' => $ev['attempt_id']])) ?>"><?= e($ev['full_name']) ?></a> <span class="text-muted"><?= e($ev['reg_no']) ?></span><div><?= e(ExamService::eventLabel($ev['type'])) ?><?= $ev['detail'] ? ' <span class="text-muted">— ' . e($ev['detail']) . '</span>' : '' ?></div></div>
            <span class="when"><?= e(date('g:i a', strtotime($ev['created_at']))) ?></span></div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="row g-4">
  <div class="col-xl-<?= $pending ? '4' : '6' ?>">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">Latest submissions <?php if (admin_can('results')): ?><a class="small fw-normal" href="<?= e(url('admin/results.php')) ?>">All results</a><?php endif; ?></div>
      <?php if (!$recent): ?>
        <div class="empty"><?= icon('results') ?><div>No paper has been submitted yet.</div></div>
      <?php else: ?>
      <div class="list-rows">
        <?php foreach ($recent as $r): ?>
          <a class="list-row" href="<?= e(url('admin/attempt.php', ['id' => $r['id']])) ?>">
            <?= passport(['id' => $r['cid'], 'photo' => $r['photo'], 'full_name' => $r['full_name']], 'passport-xs') ?>
            <span class="flex-grow-1 min-w-0"><span class="d-block fw-semibold text-truncate"><?= e($r['full_name']) ?></span><span class="small text-muted d-block text-truncate"><?= e($r['title']) ?> · <?= e(format_datetime($r['submitted_at'], 'j M, g:i a')) ?><?= $r['submit_reason'] === 'timeout' ? ' · time up' : ($r['submit_reason'] === 'proctor' ? ' · by proctoring' : '') ?></span></span>
            <span class="tabular fw-semibold small"><?= staff_score($r['score_percent']) ?></span>
          </a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($pending): ?>
  <div class="col-xl-4">
    <div class="card h-100">
      <div class="card-header">Results hidden from students</div>
      <div class="list-rows">
        <?php foreach ($pending as $x): $pass = (int)$x['n'] ? round((int)$x['passed'] * 100 / (int)$x['n']) : 0; ?>
          <a class="list-row" href="<?= e(url('admin/exam.php', ['id' => $x['id']])) ?>">
            <span class="ic-round" style="width:34px;height:34px"><?= icon('lock') ?></span>
            <span class="flex-grow-1 min-w-0"><span class="d-block fw-semibold text-truncate"><?= e($x['title']) ?></span><span class="small text-muted"><?= (int)$x['n'] ?> written · average <?= e(number_format((float)$x['avg'], 1)) ?>% · <?= $pass ?>% passed</span></span>
            <span class="btn btn-light btn-sm">Review</span>
          </a>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <?php endif; ?>
  <div class="col-xl-<?= $pending ? '4' : '6' ?>">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">Sittings <a class="small fw-normal" href="<?= e(url('admin/sittings.php')) ?>">All</a></div>
      <?php if (!$sittings): ?>
        <div class="empty"><?= icon('layers') ?><div>No sitting is scheduled.</div></div>
      <?php endif; ?>
      <?php foreach ($sittings as $s): $pct = $s['slots'] ? round($s['submitted'] * 100 / $s['slots']) : 0; ?>
        <a class="paper-row text-decoration-none text-body" href="<?= e(url('admin/sitting.php', ['id' => $s['id']])) ?>">
          <span class="paper-num" style="flex-direction:column;line-height:1;font-size:.95rem"><?php if ($s['scheduled_for']): ?><?= e(date('j', strtotime($s['scheduled_for']))) ?><small style="font-size:.6rem;text-transform:uppercase"><?= e(date('M', strtotime($s['scheduled_for']))) ?></small><?php else: ?><?= icon('layers') ?><?php endif; ?></span>
          <div class="flex-grow-1 min-w-0">
            <div class="fw-semibold text-truncate"><?= e($s['title']) ?></div>
            <div class="small text-muted"><?= (int)$s['papers'] ?> papers · <?= (int)$s['candidates'] ?> candidates · <?= $pct ?>% written</div>
            <div class="progress mt-1" style="height:4px"><div class="progress-bar bg-success" style="width:<?= $pct ?>%"></div></div>
          </div>
        </a>
      <?php endforeach; ?>
    </div>
  </div>
</div>
<script>
setInterval(function () { var d = new Date(), h = d.getHours(), m = d.getMinutes(); document.getElementById('clock').textContent = ((h % 12) || 12) + ':' + String(m).padStart(2, '0') + ' ' + (h < 12 ? 'am' : 'pm'); }, 15000);
</script>
<?php admin_end(); ?>
