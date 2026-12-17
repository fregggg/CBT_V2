<?php
/** Results of an exam: ranked list, statistics, question analysis, export and print. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('results');
$pdo = db();

$exams = $pdo->query(
    "SELECT e.id, e.title, e.code, e.sitting_id, e.sitting_position, si.title AS sitting_title, COUNT(a.id) AS submitted
     FROM exams e LEFT JOIN attempts a ON a.exam_id = e.id AND a.status = 'submitted' LEFT JOIN sittings si ON si.id = e.sitting_id
     GROUP BY e.id ORDER BY MAX(a.submitted_at) IS NULL, MAX(a.submitted_at) DESC, e.created_at DESC"
)->fetchAll();
$examId = input_int('exam') ?: (int)($exams[0]['id'] ?? 0);
$exam = $examId ? ExamService::exam($examId) : null;
if (!$exam && $exams) {
    $examId = (int)$exams[0]['id'];
    $exam = ExamService::exam($examId);
}
$view = input('view') === 'questions' ? 'questions' : 'list';
$program = (string)input('program');

// Filters
$where = ['a.exam_id = ?', "a.status = 'submitted'"];
$args = [$examId];
foreach (['program', 'department', 'level'] as $f) {
    if (input($f) !== '') {
        $where[] = "c.$f = ?";
        $args[] = input($f);
    }
}
if (input('q') !== '') {
    $where[] = '(c.full_name LIKE ? OR c.reg_no LIKE ?)';
    array_push($args, '%' . input('q') . '%', '%' . input('q') . '%');
}
if ($exam && input('result') === 'pass') {
    $where[] = 'a.score_percent >= ?';
    $args[] = (float)$exam['pass_mark'];
} elseif ($exam && input('result') === 'fail') {
    $where[] = 'a.score_percent < ?';
    $args[] = (float)$exam['pass_mark'];
}
if (is_numeric(input('min'))) {
    $where[] = 'a.score_percent >= ?';
    $args[] = (float)input('min');
}
if (is_numeric(input('max'))) {
    $where[] = 'a.score_percent <= ?';
    $args[] = (float)input('max');
}
if (in_array(input('how'), ['candidate', 'timeout', 'admin', 'imported'], true)) {
    $where[] = 'a.submit_reason = ?';
    $args[] = input('how');
}
$sorts = ['rank' => 'a.score_percent DESC, c.full_name', 'name' => 'c.full_name', 'reg' => 'c.reg_no', 'time' => 'a.submitted_at'];
$sort = $sorts[(string)input('sort')] ?? $sorts['rank'];

$rows = [];
if ($exam) {
    $s = $pdo->prepare(
        'SELECT a.id, a.correct_count, a.total_count, a.score_percent, a.submitted_at, a.submit_reason, a.focus_losses,
                c.full_name, c.reg_no, c.program, c.department, c.level
         FROM attempts a JOIN candidates c ON c.id = a.candidate_id
         WHERE ' . implode(' AND ', $where) . ' ORDER BY a.score_percent DESC, c.full_name'
    );
    $s->execute($args);
    $rows = $s->fetchAll();
    // Equal scores share a rank (rank is always by score, whatever the display order).
    $rank = 0;
    $prev = null;
    foreach ($rows as $i => $r) {
        if ($r['score_percent'] !== $prev) {
            $rank = $i + 1;
            $prev = $r['score_percent'];
        }
        $rows[$i]['rank'] = $rank;
        $rows[$i]['passed'] = (float)$r['score_percent'] >= (float)$exam['pass_mark'];
    }
    if ($sort !== $sorts['rank']) {
        $key = ['c.full_name' => 'full_name', 'c.reg_no' => 'reg_no', 'a.submitted_at' => 'submitted_at'][$sort];
        usort($rows, function ($a, $b) use ($key) { return strcasecmp((string)$a[$key], (string)$b[$key]); });
    }

    if (in_array(input('download'), ['csv', 'xlsx'], true)) {
        $head = ['Rank', 'Matric No.', 'Full name', 'Programme', 'Department', 'Level', 'Correct', 'Questions', 'Score (%)', 'Grade', 'Remark', 'Result', 'Submitted', 'How submitted', 'Left exam page'];
        $data = array_map(function ($r) {
            $g = grade_for($r['score_percent']);
            return [(int)$r['rank'], $r['reg_no'], $r['full_name'], $r['program'], $r['department'], $r['level'], (int)$r['correct_count'], (int)$r['total_count'],
                    round((float)$r['score_percent'], 2), $g['letter'], $g['remark'], $r['passed'] ? 'Pass' : 'Fail', $r['submitted_at'], $r['submit_reason'], (int)$r['focus_losses']];
        }, $rows);
        $base = ($exam['code'] ?: $exam['title']) . ' results';
        if (input('download') === 'xlsx') {
            send_xlsx($base . '.xlsx', $exam['code'] ?: 'Results', $head, $data, [
                setting('institution_name'),
                $exam['title'] . ($exam['code'] ? ' (' . $exam['code'] . ')' : '') . ' · pass mark ' . (float)$exam['pass_mark'] . '%',
                'Downloaded ' . date('j M Y, g:i a') . (trim(implode(' · ', array_filter([input('program'), input('department'), input('level')]))) !== '' ? ' · ' . implode(' · ', array_filter([input('program'), input('department'), input('level')])) : ''),
            ]);
        }
        send_csv($base . '.csv', $head, $data);
    }
}

$scores = array_map(function ($r) { return (float)$r['score_percent']; }, $rows);
$stats = null;
$bands = array_fill(0, 10, 0);
if ($scores) {
    $sorted = $scores;
    sort($sorted);
    $n = count($sorted);
    $stats = [
        'count'  => $n,
        'avg'    => array_sum($sorted) / $n,
        'median' => $n % 2 ? $sorted[intdiv($n, 2)] : ($sorted[$n / 2 - 1] + $sorted[$n / 2]) / 2,
        'high'   => max($sorted),
        'low'    => min($sorted),
        'passed' => count(array_filter($rows, function ($r) { return $r['passed']; })),
    ];
    $gradeCount = [];
    foreach (grade_scale() as $b) {
        $gradeCount[$b['letter']] = 0;
    }
    foreach ($rows as $r) {
        $l = grade_for($r['score_percent'])['letter'];
        if ($l !== '') {
            $gradeCount[$l] = ($gradeCount[$l] ?? 0) + 1;
        }
    }
    foreach ($sorted as $sc) {
        $bands[min(9, (int)floor($sc / 10))]++;
    }
}
$distinct = function (string $f) use ($pdo, $examId): array {
    $s = $pdo->prepare("SELECT DISTINCT c.$f FROM attempts a JOIN candidates c ON c.id = a.candidate_id WHERE a.exam_id = ? AND c.$f IS NOT NULL AND c.$f <> '' ORDER BY 1");
    $s->execute([$examId]);
    $v = $s->fetchAll(PDO::FETCH_COLUMN);
    return array_combine($v, $v) ?: [];
};
$examOptions = [];
foreach ($exams as $x) {
    $group = $x['sitting_title'] ? $x['sitting_title'] : 'Stand-alone papers';
    $examOptions[$group][(string)$x['id']] = ($x['sitting_title'] ? 'P' . (int)$x['sitting_position'] . ' · ' : '') . $x['title'] . ' (' . (int)$x['submitted'] . ' submitted)';
}
$qs = function (array $extra = []) { $q = array_merge($_GET, $extra); unset($q['page']); return '?' . http_build_query($q); };

admin_start('Results', 'results');
$actions = '';
if ($exam && $exam['sitting_id']) {
    $actions .= '<a class="btn btn-light" href="' . e(url('admin/sitting.php', ['id' => $exam['sitting_id'], 'tab' => 'results'])) . '">' . icon('layers') . 'Combined sitting results</a>';
}
if ($exam && $rows) {
    $sheetArgs = array_filter(['exam' => $examId, 'program' => input('program'), 'department' => input('department'), 'level' => input('level')], 'strlen');
    $actions .= '<a class="btn btn-light" href="' . e($qs(['download' => 'xlsx'])) . '" title="Excel workbook">' . icon('download') . 'Excel</a>'
        . '<a class="btn btn-light" href="' . e($qs(['download' => 'csv'])) . '">CSV</a>'
        . '<a class="btn btn-light" href="' . e(url('admin/report_cards.php', array_filter(['sitting' => $exam['sitting_id'] ?: null, 'exam' => $exam['sitting_id'] ? null : $examId, 'program' => input('program'), 'level' => input('level')]))) . '">' . icon('users') . 'Report cards</a>'
        . '<a class="btn btn-primary" href="' . e(url('admin/result_sheet.php', $sheetArgs)) . '">' . icon('printer') . 'Result sheet</a>';
}
page_head($exam ? $exam['title'] : 'Results', $exam ? e(($exam['code'] ? $exam['code'] . ' · ' : '') . 'pass mark ' . (float)$exam['pass_mark'] . '%') : '', $actions, 'Results');
?>
<?php if (!$exams): ?>
  <div class="card"><div class="empty"><?= icon('results') ?><div>No papers yet.</div></div></div>
<?php else: ?>
<?php print_head($exam['title'] . ' — results', e(trim(implode(' · ', array_filter([input('program'), input('department'), input('level')])))) . ' ·'); ?>
<?php render_filters([
    'exam'       => ['label' => 'Paper', 'options' => $examOptions, 'all' => 'Choose a paper', 'col' => 'col-12 col-lg-5'],
    'q'          => ['label' => 'Search', 'type' => 'search', 'placeholder' => 'Name or reg. no.', 'col' => 'col-12 col-md-6 col-lg-3'],
    'program'    => ['label' => 'Programme', 'options' => $distinct('program'), 'col' => 'col-6 col-md-3 col-lg-2'],
    'level'      => ['label' => 'Level', 'options' => $distinct('level'), 'col' => 'col-6 col-md-3 col-lg-2'],
    'department' => ['label' => 'Department', 'options' => $distinct('department'), 'col' => 'col-6 col-md-3 col-lg-2'],
    'result'     => ['label' => 'Result', 'options' => ['pass' => 'Pass', 'fail' => 'Fail'], 'col' => 'col-6 col-md-3 col-lg-2'],
    'min'        => ['label' => 'Score from %', 'type' => 'number', 'min' => 0, 'max' => 100, 'col' => 'col-6 col-md-3 col-lg-2'],
    'max'        => ['label' => 'Score to %', 'type' => 'number', 'min' => 0, 'max' => 100, 'col' => 'col-6 col-md-3 col-lg-2'],
    'how'        => ['label' => 'Submitted', 'options' => ['candidate' => 'By candidate', 'timeout' => 'Time ran out', 'admin' => 'By staff', 'imported' => 'Imported'], 'col' => 'col-6 col-md-3 col-lg-2'],
    'sort'       => ['label' => 'Order', 'options' => ['name' => 'Name A–Z', 'reg' => 'Registration no.', 'time' => 'Time submitted'], 'all' => 'Rank (score)', 'col' => 'col-6 col-md-3 col-lg-2'],
], ['view']); ?>

<?php if (!$rows): ?>
  <div class="card"><div class="empty"><?= icon('results') ?><div class="title">No results</div><div>No submitted scripts match. Change the filters or choose another paper.</div></div></div>
<?php else: ?>
<div class="row g-3 mb-4">
  <?php foreach ([['Submitted', (string)$stats['count']], ['Average', number_format($stats['avg'], 1) . '%'], ['Median', number_format($stats['median'], 1) . '%'],
                  ['Highest', number_format($stats['high'], 1) . '%'], ['Lowest', number_format($stats['low'], 1) . '%'],
                  ['Passed', $stats['passed'] . ' (' . round($stats['passed'] * 100 / $stats['count']) . '%)']] as [$l, $v]): ?>
    <div class="col-6 col-md-4 col-xl-2"><div class="card stat h-100"><div class="label"><?= e($l) ?></div><div class="value" style="font-size:1.35rem"><?= e($v) ?></div></div></div>
  <?php endforeach; ?>
</div>

<div class="card mb-4"><div class="card-body py-2 d-flex flex-wrap align-items-center gap-3">
  <span class="small text-muted fw-semibold text-uppercase" style="letter-spacing:.06em">Grades</span>
  <?php foreach (grade_scale() as $b): ?><span class="d-inline-flex align-items-center gap-1"><?= grade_chip($b['min']) ?><span class="tabular fw-semibold"><?= (int)($gradeCount[$b['letter']] ?? 0) ?></span><span class="small text-muted"><?= e($b['remark']) ?></span></span><?php endforeach; ?>
  <?php if (admin_can('settings')): ?><a class="small ms-auto no-print" href="<?= e(url('admin/settings.php')) ?>">Change the grading scale</a><?php endif; ?>
</div></div>

<div class="card mb-4 no-print"><div class="card-header">Score distribution <span class="text-muted fw-normal small">pass mark <?= e((string)(float)$exam['pass_mark']) ?>%</span></div><div class="card-body">
  <?php $max = max($bands) ?: 1; ?>
  <div class="d-flex align-items-end gap-2" style="height:140px" role="img" aria-label="Number of candidates in each 10% score band">
    <?php foreach ($bands as $b => $cnt): $passBand = ($b * 10) >= (float)$exam['pass_mark']; ?>
      <div class="flex-fill text-center d-flex flex-column justify-content-end h-100">
        <div class="small tabular text-muted"><?= $cnt ?: '' ?></div>
        <div style="height:<?= $cnt ? max(4, round($cnt * 100 / $max)) : 0 ?>%;background:<?= $passBand ? 'var(--brand)' : '#9fb3d9' ?>;border-radius:4px 4px 0 0" title="<?= $b * 10 ?>–<?= $b === 9 ? 100 : $b * 10 + 9 ?>%: <?= $cnt ?>"></div>
      </div>
    <?php endforeach; ?>
  </div>
  <div class="d-flex gap-2 mt-1"><?php for ($b = 0; $b < 10; $b++): ?><div class="flex-fill text-center small text-muted tabular"><?= $b * 10 ?>%</div><?php endfor; ?></div>
</div></div>

<ul class="nav nav-tabs mb-3 no-print">
  <li class="nav-item"><a class="nav-link<?= $view === 'list' ? ' active' : '' ?>" href="<?= e($qs(['view' => 'list'])) ?>">Candidates</a></li>
  <li class="nav-item"><a class="nav-link<?= $view === 'questions' ? ' active' : '' ?>" href="<?= e($qs(['view' => 'questions'])) ?>">Question analysis</a></li>
</ul>

<?php if ($view === 'list'): ?>
<div class="card"><div class="table-responsive"><table class="table table-hover">
  <thead><tr><th class="text-end">#</th><th>Candidate</th><th>Programme</th><th class="text-end">Correct</th><th class="text-end">Score</th><th class="text-center">Grade</th><th>Result</th><th>Submitted</th><th class="no-print"></th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr>
      <td class="text-end tabular text-muted"><?= (int)$r['rank'] ?></td>
      <td><span class="fw-semibold"><?= e($r['full_name']) ?></span><div class="small text-muted"><?= e($r['reg_no']) ?></div></td>
      <td class="small"><?= e($r['program']) ?><div class="text-muted"><?= e($r['level']) ?></div></td>
      <td class="text-end tabular"><?= (int)$r['correct_count'] ?> / <?= (int)$r['total_count'] ?></td>
      <td class="text-end tabular fw-semibold"><?= e(number_format((float)$r['score_percent'], 1)) ?>%</td>
      <td class="text-center"><?= grade_chip($r['score_percent']) ?></td>
      <td><?= $r['passed'] ? '<span class="chip chip-ok">Pass</span>' : '<span class="chip chip-danger">Fail</span>' ?></td>
      <td class="small"><?= e(format_datetime($r['submitted_at'])) ?><?= $r['submit_reason'] === 'timeout' ? ' <span class="chip chip-plain">time up</span>' : '' ?><?= (int)$r['focus_losses'] > 3 ? ' <span class="chip chip-warn chip-plain" title="Times the candidate left the exam page">left page ' . (int)$r['focus_losses'] . '×</span>' : '' ?></td>
      <td class="text-end no-print"><a class="btn btn-light btn-sm" href="<?= e(url('admin/attempt.php', ['id' => $r['id']])) ?>">Answers</a></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div></div>

<?php else:
    // For each question: how many candidates saw it, got it right, and which option they picked.
    $ids = array_map('intval', array_column($rows, 'id'));
    $in = implode(',', $ids);
    $qs = $pdo->prepare('SELECT * FROM questions WHERE exam_id = ? ORDER BY position, id');
    $qs->execute([$examId]);
    $questions = $qs->fetchAll();
    $seen = [];
    foreach ($pdo->query("SELECT question_order FROM attempts WHERE id IN ($in)") as $a) {
        foreach (json_decode((string)$a['question_order'], true) ?: [] as $qid) {
            $seen[$qid] = ($seen[$qid] ?? 0) + 1;
        }
    }
    $picks = [];
    foreach ($pdo->query("SELECT question_id, choice, COUNT(*) n FROM answers WHERE attempt_id IN ($in) AND choice IS NOT NULL GROUP BY question_id, choice") as $p) {
        $picks[(int)$p['question_id']][$p['choice']] = (int)$p['n'];
    }
    ?>
<div class="card">
  <div class="card-header fw-normal small text-muted">Questions most candidates got wrong are listed first. A very low rate, or a wrong option chosen more often than the key, often means the answer key or the question needs checking.</div>
  <div class="table-responsive"><table class="table table-hover">
    <thead><tr><th>Question</th><th class="text-end">Key</th><th class="text-end">Seen by</th><th style="width:18%">Correct</th><th>Choices</th><th class="no-print"></th></tr></thead>
    <tbody>
    <?php
    $list = [];
    foreach ($questions as $i => $q) {
        $n = $seen[(int)$q['id']] ?? 0;
        if (!$n) {
            continue;
        }
        $p = $picks[(int)$q['id']] ?? [];
        $right = $q['correct'] === 'BONUS' ? $n : ($p[$q['correct']] ?? 0);
        $list[] = ['q' => $q, 'num' => $i + 1, 'n' => $n, 'rate' => $right * 100 / $n, 'picks' => $p];
    }
    usort($list, function ($a, $b) { return $a['rate'] <=> $b['rate']; });
    foreach ($list as $it): $q = $it['q']; $suspect = false;
        foreach ($it['picks'] as $l => $cnt) {
            if ($q['correct'] !== 'BONUS' && $l !== $q['correct'] && $cnt > ($it['picks'][$q['correct']] ?? 0)) {
                $suspect = true;
            }
        }
        ?>
      <tr>
        <td style="max-width:420px"><span class="text-muted">Q<?= $it['num'] ?>.</span> <?= e(mb_strimwidth($q['body'], 0, 140, '…')) ?><?= $suspect ? ' <span class="chip chip-warn">check key</span>' : '' ?></td>
        <td class="text-end fw-semibold"><?= e($q['correct']) ?></td>
        <td class="text-end tabular"><?= $it['n'] ?></td>
        <td><div class="progress" style="height:6px"><div class="progress-bar<?= $it['rate'] < 30 ? ' bg-danger' : '' ?>" style="width:<?= round($it['rate']) ?>%"></div></div><div class="small tabular text-muted"><?= round($it['rate']) ?>%</div></td>
        <td class="small tabular text-nowrap"><?php foreach (ExamService::LETTERS as $l): if (($q['option_' . strtolower($l)] ?? '') === '' || $q['option_' . strtolower($l)] === null) continue; ?><span class="me-2<?= $l === $q['correct'] ? ' fw-bold text-success' : '' ?>"><?= $l ?>: <?= $it['picks'][$l] ?? 0 ?></span><?php endforeach; ?></td>
        <td class="text-end no-print"><?php if (admin_can('manage')): ?><a class="btn btn-light btn-sm" href="<?= e(url('admin/question_edit.php', ['id' => $q['id']])) ?>">Edit</a><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
<?php admin_end(); ?>
