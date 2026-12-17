<?php
/** Exam instructions and the Start / Continue button. */
require __DIR__ . '/app/bootstrap.php';
$c = require_candidate();

$attempt = ExamService::attempt(input_int('attempt'));
if (!$attempt || (int)$attempt['candidate_id'] !== (int)$c['id']) {
    flash('error', 'That exam was not found.');
    redirect('home.php');
}
$attempt = ExamService::finalizeIfExpired($attempt);
$exam = ExamService::exam((int)$attempt['exam_id']);
$reason = ExamService::unavailableReason($exam, $attempt);
if ($reason !== null) {
    flash('info', $reason);
    redirect('home.php');
}

$resuming = $attempt['status'] === 'in_progress';
$needsCode = !$resuming && trim((string)$exam['access_code']) !== '';
$error = '';

if (is_post()) {
    verify_csrf();
    $codeKey = 'Exam #' . $exam['id'] . ' · ' . $c['reg_no'];
    if ($needsCode && too_many_attempts('access_code', 10, 15, $codeKey)) {
        $error = 'Too many wrong access codes. Please call an invigilator.';
    } elseif ($needsCode && strcasecmp(trim((string)input('access_code')), trim((string)$exam['access_code'])) !== 0) {
        audit('access_code_failed', $codeKey);
        $error = 'That access code is not correct. The invigilator will announce it.';
    } elseif (!$resuming && !input('agree')) {
        $error = 'Please confirm that you have read the instructions.';
    } else {
        $token = ExamService::start((int)$attempt['id']);
        $_SESSION['exam_tokens'][(int)$attempt['id']] = $token;
        redirect('exam.php', ['attempt' => $attempt['id']]);
    }
}

$total = (int)$exam['question_limit'] > 0 ? min((int)$exam['question_limit'], ExamService::questionCount((int)$exam['id'])) : ExamService::questionCount((int)$exam['id']);
$sittingLabel = '';
if ($exam['sitting_id']) {
    $papers = ExamService::sittingExams((int)$exam['sitting_id']);
    $sit = ExamService::sitting((int)$exam['sitting_id']);
    $pos = array_search((int)$exam['id'], array_map('intval', array_column($papers, 'id')), true);
    $sittingLabel = 'Paper ' . ($pos + 1) . ' of ' . count($papers) . ' · ' . $sit['title'];
}
candidate_start($exam['title']);
?>
<main class="cand-wrap" style="max-width:780px">
  <a href="<?= e(url('home.php')) ?>" class="small text-decoration-none"><?= icon('left') ?> My exams</a>
  <?php if ($sittingLabel): ?><div class="eyebrow mt-3"><?= e($sittingLabel) ?></div><?php endif; ?>
  <h1 class="mt-1 mb-1"><?= e($exam['title']) ?></h1>
  <div class="meta-list mb-4">
    <?php if ($exam['code']): ?><span><?= e($exam['code']) ?></span><?php endif; ?>
    <span><?= icon('exam') ?><?= $total ?> questions</span>
    <span><?= icon('clock') ?><?= (int)$exam['duration_minutes'] ?> minutes</span>
  </div>

  <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>

  <div class="card mb-3 id-card"><div class="card-body d-flex align-items-center gap-3">
    <?= passport($c, 'passport-md') ?>
    <div class="flex-grow-1">
      <div class="eyebrow">Candidate</div>
      <div class="h3 mb-1 text-uppercase"><?= e($c['full_name']) ?></div>
      <div class="meta-list">
        <span>Matric No. <strong><?= e($c['reg_no']) ?></strong></span>
        <?php if ($c['level']): ?><span><?= e($c['level']) ?></span><?php endif; ?>
        <?php if ($c['program']): ?><span><?= e($c['program']) ?></span><?php endif; ?>
      </div>
    </div>
    <?php if ((int)$exam['proctoring'] === 1): ?><span class="chip chip-danger d-none d-sm-inline-flex"><?= icon('shield') ?>Proctored</span><?php endif; ?>
  </div></div>

  <?php if ($resuming): ?>
    <div class="card mb-3"><div class="card-body">
      <h2>Continue your exam</h2>
      <p class="mb-2">Your answers have been saved and you will continue on <strong>question <?= (int)$attempt['current_index'] + 1 ?></strong>. You have <strong class="tabular"><?= e(format_duration(max(0, ExamService::remainingSeconds($attempt)))) ?></strong> left.</p>
      <?php if ((int)$attempt['pausable'] === 1): ?>
        <p class="text-muted small mb-0">Your clock stopped while your computer was off and starts again when you continue.</p>
      <?php else: ?>
        <p class="text-muted small mb-0">The clock kept running while you were away. If you lost time because of a technical problem, tell the invigilator: they can add time for you.</p>
      <?php endif; ?>
      <p class="text-muted small mb-0 mt-2">If the exam is still open on another computer, that computer will stop saving answers once you continue here.</p>
    </div></div>
  <?php else: ?>
    <div class="card mb-3">
      <div class="card-header">Instructions</div>
      <div class="card-body">
        <?php if (trim((string)$exam['instructions']) !== ''): ?>
          <div class="mb-3" style="white-space:pre-line"><?= e($exam['instructions']) ?></div>
          <hr>
        <?php endif; ?>
        <ul class="mb-0 ps-3">
          <li>You have <strong><?= (int)$exam['duration_minutes'] ?> minutes</strong>. The clock starts when you press <em>Start exam</em>.<?= (int)$exam['pause_offline'] ? ' If your computer goes off, the clock stops and you continue where you left off when you sign in again.' : '' ?></li>
          <li>Choose one answer for each question. Every answer is saved as soon as you click it.</li>
          <li>You can move between questions freely, change answers and <strong>flag</strong> questions to come back to.</li>
          <li>When time runs out, your exam is submitted automatically with the answers you have chosen.</li>
          <li>Keyboard: <span class="kbd">A</span>–<span class="kbd">E</span> choose an option, <span class="kbd">←</span> <span class="kbd">→</span> previous / next, <span class="kbd">F</span> flag.</li>
          <?php if ((int)$exam['proctoring'] === 1): ?>
            <li><strong>This examination is proctored.</strong> It runs in full screen. Leaving full screen, switching windows or opening another tab is a violation and is reported live to the Exam Office.<?= (int)$exam['max_violations'] ? ' After ' . (int)$exam['max_violations'] . ' violations ' . ['warn' => 'the invigilator is alerted.', 'lock' => 'the exam is locked until an invigilator unlocks it.', 'submit' => 'the exam is submitted automatically.'][$exam['violation_action']] : '' ?></li>
            <?php if ((int)$exam['webcam'] === 1): ?><li>Your camera takes a photo every minute. Allow camera access when the browser asks.</li><?php endif; ?>
          <?php else: ?>
            <li>Do not close the browser or switch to other programs. Leaving the exam page is recorded.</li>
          <?php endif; ?>
        </ul>
      </div>
    </div>
  <?php endif; ?>

  <form method="post" class="card"><div class="card-body">
    <?= csrf_field() ?>
    <?php if ($needsCode): ?>
      <label class="form-label" for="access_code">Exam access code</label>
      <input class="form-control mb-3" id="access_code" name="access_code" autocomplete="off" style="max-width:240px" required>
    <?php endif; ?>
    <?php if (!$resuming): ?>
      <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" value="1" id="agree" name="agree">
        <label class="form-check-label" for="agree">I confirm that I am the candidate shown above, I have read the instructions and I agree to the examination rules.</label>
      </div>
    <?php endif; ?>
    <button class="btn btn-primary btn-lg"><?= icon('play') ?><?= $resuming ? 'Continue exam' : 'Start exam' ?></button>
  </div></form>
</main>
<?php candidate_end(); ?>
