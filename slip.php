<?php
/** A candidate's printable result slip, available once ICT has made the paper's results visible. */
require __DIR__ . '/app/bootstrap.php';

$admin = current_admin();
$attempt = ExamService::attempt(input_int('attempt'));
$me = current_candidate();
$allowed = $attempt && (($admin && admin_can('results')) || ($me && (int)$attempt['candidate_id'] === (int)$me['id']));
if (!$allowed || $attempt['status'] !== 'submitted') {
    redirect($admin ? 'admin/dashboard.php' : 'home.php');
}
$exam = ExamService::exam((int)$attempt['exam_id']);
if (!$admin && (int)$exam['show_result'] !== 1) {
    flash('info', 'The result of this paper has not been published yet.');
    redirect('home.php');
}
$s = db()->prepare('SELECT * FROM candidates WHERE id = ?');
$s->execute([(int)$attempt['candidate_id']]);
$c = $s->fetch();
$p = (float)$attempt['score_percent'];
$passed = $p >= (float)$exam['pass_mark'];
$code = result_code($attempt);
$sitting = $exam['sitting_id'] ? ExamService::sitting((int)$exam['sitting_id']) : null;

html_head('Result slip', 'slip-page');
?>
<div class="slips-bar no-print">
  <div><strong>Result slip</strong> · <?= e($exam['title']) ?></div>
  <div class="d-flex gap-2"><button class="btn btn-primary" onclick="window.print()"><?= icon('printer') ?>Print</button><a class="btn btn-light" href="<?= e(url($admin ? 'admin/attempt.php' : 'home.php', $admin ? ['id' => $attempt['id']] : [])) ?>">Back</a></div>
</div>
<main class="result-slip">
  <header class="rs-head">
    <?= logo_badge() ?>
    <div class="flex-grow-1">
      <div class="inst"><?= e(setting('institution_name')) ?></div>
      <div class="motto"><?= e(setting('motto', 'Learning and Caring for Humanity')) ?></div>
      <div class="doc">Computer Based Test · Statement of Result</div>
    </div>
    <?= passport($c, 'passport-md') ?>
  </header>
  <section class="rs-grid">
    <div><span>Candidate</span><b class="text-uppercase"><?= e($c['full_name']) ?></b></div>
    <div><span>Matric No.</span><b><?= e($c['reg_no']) ?></b></div>
    <div><span>Programme</span><b><?= e($c['program'] ?: '—') ?></b></div>
    <div><span>Level</span><b><?= e($c['level'] ?: '—') ?></b></div>
    <div class="wide"><span>Paper</span><b><?= e($exam['title']) ?><?= $exam['code'] ? ' (' . e($exam['code']) . ')' : '' ?></b></div>
    <?php if ($sitting): ?><div class="wide"><span>Sitting</span><b><?= e($sitting['title']) ?></b></div><?php endif; ?>
    <div><span>Written on</span><b><?= e(format_datetime($attempt['submitted_at'], 'j F Y')) ?></b></div>
    <div><span>Questions</span><b><?= (int)$attempt['total_count'] ?></b></div>
  </section>
  <section class="rs-score">
    <div class="score-ring" style="--p: <?= e((string)$p) ?>"><div class="tabular"><?= e(rtrim(rtrim(number_format($p, 1), '0'), '.')) ?>%</div></div>
    <div>
      <div class="big"><?= (int)$attempt['correct_count'] ?> of <?= (int)$attempt['total_count'] ?> correct</div>
      <?php $g = grade_for($p); if ($g['letter'] !== ''): ?><div class="mt-1 d-flex align-items-center gap-2"><span class="small text-muted text-uppercase fw-semibold" style="letter-spacing:.06em">Grade</span><?= grade_chip($p) ?><span class="fw-semibold"><?= e($g['remark']) ?></span></div><?php endif; ?>
      <div class="mt-1"><?= $passed ? '<span class="chip chip-ok">Pass</span>' : '<span class="chip chip-danger">Below the pass mark</span>' ?> <span class="text-muted small ms-1">Pass mark <?= e((string)(float)$exam['pass_mark']) ?>%</span></div>
    </div>
  </section>
  <footer class="rs-foot">
    <div>Verification code <b class="tabular"><?= e($code) ?></b><br><span class="text-muted">The Exam Office can confirm this slip against its records.</span></div>
    <div class="text-end">Printed <?= e(date('j M Y, g:i a')) ?><br><span class="text-muted">Results published <?= e(format_datetime($exam['results_released_at'], 'j M Y')) ?></span></div>
  </footer>
</main>
</body></html>
