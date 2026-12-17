<?php
/**
 * The official result sheet of one paper, for printing and signing: every candidate by matric
 * number with score, grade and result, a summary, the candidates who did not write, and
 * signature lines for the Exam Officer, the Head of Exam Office and ICT.
 */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('results');
$pdo = db();

$exam = ExamService::exam(input_int('exam'));
if (!$exam) {
    flash('error', 'Choose a paper first.');
    redirect('admin/results.php');
}
$sitting = $exam['sitting_id'] ? ExamService::sitting((int)$exam['sitting_id']) : null;

$where = ['a.exam_id = ?'];
$args = [(int)$exam['id']];
$scope = [];
foreach (['program' => 'Programme', 'department' => 'Department', 'level' => 'Level'] as $f => $label) {
    if (input($f) !== '') {
        $where[] = "c.$f = ?";
        $args[] = input($f);
        $scope[] = input($f);
    }
}
$s = $pdo->prepare(
    'SELECT a.id, a.status, a.correct_count, a.total_count, a.score_percent, a.submitted_at, a.submit_reason,
            c.reg_no, c.full_name, c.program, c.level
     FROM attempts a JOIN candidates c ON c.id = a.candidate_id
     WHERE ' . implode(' AND ', $where) . ' ORDER BY c.reg_no'
);
$s->execute($args);
$written = [];
$absent = [];
foreach ($s->fetchAll() as $r) {
    if ($r['status'] === 'submitted') {
        $written[] = $r;
    } else {
        $absent[] = $r;
    }
}

$pass = (float)$exam['pass_mark'];
$scores = array_map(function ($r) { return (float)$r['score_percent']; }, $written);
$passed = count(array_filter($scores, function ($p) use ($pass) { return $p >= $pass; }));
$gradeCount = [];
foreach (grade_scale() as $b) {
    $gradeCount[$b['letter']] = 0;
}
foreach ($scores as $p) {
    $l = grade_for($p)['letter'];
    $gradeCount[$l] = ($gradeCount[$l] ?? 0) + 1;
}
$dates = array_filter(array_map(function ($r) { return substr((string)$r['submitted_at'], 0, 10); }, $written));
$dateText = $dates ? (min($dates) === max($dates) ? date('j F Y', strtotime(min($dates))) : date('j M Y', strtotime(min($dates))) . ' – ' . date('j M Y', strtotime(max($dates)))) : '—';
$questions = $written ? max(array_map(function ($r) { return (int)$r['total_count']; }, $written)) : 0;
$fmt = function ($p) { return rtrim(rtrim(number_format((float)$p, 1), '0'), '.'); };
$released = (int)$exam['show_result'] === 1;

audit('result_sheet_printed', 'Exam #' . $exam['id'] . ($scope ? ' (' . implode(', ', $scope) . ')' : ''));
html_head('Result sheet · ' . $exam['title'], 'slip-page');
?>
<div class="slips-bar no-print">
  <div><strong>Result sheet</strong> · <?= e($exam['title']) ?><?= $scope ? ' · ' . e(implode(' · ', $scope)) : '' ?> · <?= count($written) ?> candidate(s)</div>
  <div class="d-flex gap-2">
    <button class="btn btn-primary" onclick="window.print()"><?= icon('printer') ?>Print</button>
    <a class="btn btn-light" href="<?= e(url('admin/results.php', array_filter(['exam' => $exam['id'], 'program' => input('program'), 'department' => input('department'), 'level' => input('level')], 'strlen'))) ?>">Back</a>
  </div>
</div>
<main class="doc-sheet">
  <header class="rs-head">
    <?= logo_badge() ?>
    <div class="flex-grow-1">
      <div class="inst"><?= e(setting('institution_name')) ?></div>
      <div class="motto"><?= e(setting('motto', 'Learning and Caring for Humanity')) ?></div>
      <div class="doc">Exam Office · Official Result Sheet</div>
    </div>
    <div class="ds-status <?= $released ? 'is-pub' : '' ?>"><?= $released ? 'Published' : 'Provisional' ?><small><?= $released ? e(format_datetime($exam['results_released_at'], 'j M Y')) : 'not yet shown to students' ?></small></div>
  </header>

  <section class="ds-info">
    <div class="wide"><span>Paper</span><b><?= e($exam['title']) ?><?= $exam['code'] ? ' (' . e($exam['code']) . ')' : '' ?></b></div>
    <?php if ($sitting): ?><div class="wide"><span>Sitting</span><b><?= e($sitting['title']) ?></b></div><?php endif; ?>
    <div><span>Date written</span><b><?= e($dateText) ?></b></div>
    <div><span>Questions</span><b><?= $questions ?: '—' ?></b></div>
    <div><span>Pass mark</span><b><?= e($fmt($pass)) ?>%</b></div>
    <div><span>Candidates</span><b><?= $scope ? e(implode(' · ', $scope)) : 'All' ?></b></div>
  </section>

  <section class="ds-summary">
    <div><span>Wrote</span><b><?= count($written) ?></b></div>
    <div><span>Passed</span><b><?= $passed ?><?= $written ? ' <small>(' . round($passed * 100 / count($written)) . '%)</small>' : '' ?></b></div>
    <div><span>Failed</span><b><?= count($written) - $passed ?></b></div>
    <div><span>Average</span><b><?= $scores ? e($fmt(array_sum($scores) / count($scores))) . '%' : '—' ?></b></div>
    <div><span>Highest</span><b><?= $scores ? e($fmt(max($scores))) . '%' : '—' ?></b></div>
    <div><span>Lowest</span><b><?= $scores ? e($fmt(min($scores))) . '%' : '—' ?></b></div>
    <div><span>Did not write</span><b><?= count($absent) ?></b></div>
  </section>

  <table class="ds-table">
    <thead><tr><th class="num">S/N</th><th>Matric No.</th><th>Full name</th><th>Programme</th><th class="num">Correct</th><th class="num">Score</th><th class="mid">Grade</th><th>Remark</th><th>Result</th></tr></thead>
    <tbody>
    <?php foreach ($written as $i => $r): $g = grade_for($r['score_percent']); $ok = (float)$r['score_percent'] >= $pass; ?>
      <tr>
        <td class="num"><?= $i + 1 ?></td>
        <td class="nowrap"><?= e($r['reg_no']) ?></td>
        <td class="text-uppercase"><?= e($r['full_name']) ?></td>
        <td><?= e($r['program']) ?></td>
        <td class="num"><?= (int)$r['correct_count'] ?>/<?= (int)$r['total_count'] ?></td>
        <td class="num fw-semibold"><?= e($fmt($r['score_percent'])) ?>%</td>
        <td class="mid"><?= grade_chip($r['score_percent']) ?></td>
        <td class="nowrap"><?= e($g['remark']) ?></td>
        <td class="<?= $ok ? 'ok' : 'bad' ?>"><?= $ok ? 'Pass' : 'Fail' ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$written): ?><tr><td colspan="9" class="text-center text-muted py-3">No candidate has written this paper<?= $scope ? ' in this group' : '' ?>.</td></tr><?php endif; ?>
    </tbody>
  </table>

  <section class="ds-grades">
    <span class="lbl">Grades</span>
    <?php $prev = null; foreach (grade_scale() as $b): ?>
      <span class="g-item"><?= grade_chip($b['min']) ?> <b><?= (int)($gradeCount[$b['letter']] ?? 0) ?></b> <small><?= e($fmt($b['min'])) ?>–<?= $prev === null ? '100' : e($fmt($prev - 0.1)) ?>% <?= e($b['remark']) ?></small></span>
    <?php $prev = $b['min']; endforeach; ?>
  </section>

  <?php if ($absent): ?>
  <section class="ds-absent">
    <div class="lbl">Did not write (<?= count($absent) ?>)</div>
    <div><?= implode(' · ', array_map(function ($r) { return '<span class="nowrap">' . e($r['reg_no']) . '</span> ' . e(mb_convert_case($r['full_name'], MB_CASE_TITLE, 'UTF-8')) . ($r['status'] === 'in_progress' ? ' <em>(not submitted)</em>' : ''); }, $absent)) ?></div>
  </section>
  <?php endif; ?>

  <section class="ds-sign">
    <?php foreach (['Exam Officer', 'Head of Exam Office', 'ICT Administrator'] as $role): ?>
      <div><div class="line"></div><b><?= e($role) ?></b><div class="sub">Name, signature and date</div></div>
    <?php endforeach; ?>
  </section>

  <footer class="rs-foot">
    <div>Printed <?= e(date('j M Y, g:i a')) ?> by <?= e(current_admin()['name']) ?></div>
    <div class="text-end">Computer Based Test · <?= e(setting('institution_name')) ?></div>
  </footer>
</main>
</body></html>
