<?php
/** Shown after a paper is submitted. In a sitting, leads on to the next paper. */
require __DIR__ . '/app/bootstrap.php';
$c = require_candidate();

$attempt = ExamService::attempt(input_int('attempt'));
if (!$attempt || (int)$attempt['candidate_id'] !== (int)$c['id'] || $attempt['status'] !== 'submitted') {
    redirect('home.php');
}
$exam = ExamService::exam((int)$attempt['exam_id']);
$show = (int)$exam['show_result'] === 1;
$p = (float)$attempt['score_percent'];
$s = db()->prepare('SELECT COUNT(*) FROM answers WHERE attempt_id = ? AND choice IS NOT NULL');
$s->execute([(int)$attempt['id']]);
$answered = (int)$s->fetchColumn();
unset($_SESSION['exam_tokens'][(int)$attempt['id']]);

$next = ExamService::nextInSitting($attempt);
$nextExam = $next ? ExamService::exam((int)$next['exam_id']) : null;
$nextReason = $next ? ExamService::unavailableReason($nextExam, $next) : null;
$sitting = $exam['sitting_id'] ? ExamService::sitting((int)$exam['sitting_id']) : null;
$papers = $sitting ? ExamService::sittingExams((int)$sitting['id']) : [];

candidate_start('Paper submitted');
?>
<main class="cand-wrap" style="max-width:660px">
  <div class="group-card text-center"><div class="p-4 p-md-5">
    <div class="done-icon"><?= icon('check') ?></div>
    <div class="eyebrow">Submitted</div>
    <h1 class="mb-1 mt-1"><?= e($exam['title']) ?></h1>
    <p class="text-muted mb-0"><?= e(format_datetime($attempt['submitted_at'])) ?></p>
    <?php if ($attempt['submit_reason'] === 'timeout'): ?>
      <div class="alert alert-warning mt-3 mb-0 text-start">Your time ran out, so this paper was submitted automatically with the answers you had chosen.</div>
    <?php endif; ?>

    <?php if ($show): ?>
      <div class="score-ring my-4" style="--p: <?= e((string)$p) ?>"><div class="tabular"><?= e(rtrim(rtrim(number_format($p, 1), '0'), '.')) ?>%</div></div>
      <p class="mb-1"><strong><?= (int)$attempt['correct_count'] ?></strong> of <?= (int)$attempt['total_count'] ?> correct</p>
      <p class="mb-0"><?= $p >= (float)$exam['pass_mark'] ? '<span class="chip chip-ok">Pass</span>' : '<span class="chip chip-danger">Below pass mark</span>' ?></p>
      <p class="mt-3 mb-0"><a class="btn btn-light btn-sm" href="<?= e(url('slip.php', ['attempt' => $attempt['id']])) ?>"><?= icon('printer') ?>Print result slip</a></p>
    <?php else: ?>
      <p class="mt-3 mb-0">You answered <strong><?= $answered ?></strong> of <?= (int)$attempt['total_count'] ?> questions. Your result will be shown here once it has been approved and published.</p>
    <?php endif; ?>
  </div>

  <?php if ($sitting): ?>
    <div class="border-top text-start">
      <div class="px-4 pt-3 small text-muted fw-semibold"><?= e($sitting['title']) ?></div>
      <?php foreach ($papers as $i => $pp):
          $st = db()->prepare('SELECT status FROM attempts WHERE exam_id = ? AND candidate_id = ?');
          $st->execute([(int)$pp['id'], (int)$c['id']]);
          $status = $st->fetchColumn();
          if ($status === false) continue; ?>
        <div class="paper py-2 px-4 <?= $status === 'submitted' ? 'is-done' : '' ?>">
          <div class="num" style="width:30px;height:30px;font-size:.85rem"><?= $status === 'submitted' ? icon('check') : $i + 1 ?></div>
          <div class="body"><?= e($pp['title']) ?></div>
          <div><?= $status === 'submitted' ? '<span class="chip chip-ok">Submitted</span>' : ($status === 'in_progress' ? '<span class="chip chip-warn">Writing</span>' : '<span class="chip">Not started</span>') ?></div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div class="d-flex flex-wrap justify-content-center gap-2 p-4 border-top" style="background:#fafbfe">
    <?php if ($next && $nextReason === null): ?>
      <a class="btn btn-primary btn-lg" href="<?= e(url('start.php', ['attempt' => $next['id']])) ?>">Continue to <?= e($next['title']) ?><?= icon('right') ?></a>
      <a class="btn btn-light btn-lg" href="<?= e(url('home.php')) ?>">My exams</a>
    <?php else: ?>
      <?php if ($next): ?><p class="w-100 text-center small text-muted mb-2">Next paper: <?= e($next['title']) ?>. <?= e((string)$nextReason) ?></p><?php endif; ?>
      <a class="btn btn-light" href="<?= e(url('home.php')) ?>">My exams</a>
      <form method="post" action="<?= e(url('logout.php')) ?>"><?= csrf_field() ?><button class="btn btn-primary"><?= icon('logout') ?>Sign out</button></form>
    <?php endif; ?>
  </div>
  </div>
</main>
<?php candidate_end(); ?>
