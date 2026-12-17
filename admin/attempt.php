<?php
/** One candidate's attempt: answers, timing and the actions an invigilator or admin may take. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('view');

$attempt = ExamService::attempt(input_int('id'));
if (!$attempt) {
    flash('error', 'Attempt not found.');
    redirect('admin/results.php');
}
$id = (int)$attempt['id'];

if (is_post()) {
    verify_csrf();
    try {
        switch (input('action')) {
            case 'add_time':
                require_admin('monitor');
                $m = input_int('minutes');
                if ($m < 1 || $m > 240) {
                    throw new RuntimeException('Enter between 1 and 240 minutes.');
                }
                ExamService::addTime($id, $m);
                flash('success', "$m minute(s) added.");
                break;
            case 'unlock':
                require_admin('monitor');
                ExamService::unlock($id);
                flash('success', 'Exam unlocked. The candidate can continue.');
                break;
            case 'lock':
                require_admin('monitor');
                ExamService::lock($id, 'Locked by ' . current_admin()['name'] . '. Wait for the invigilator.');
                flash('success', 'Exam locked. The candidate\'s screen is covered and the clock is stopped.');
                break;
            case 'force_submit':
                require_admin('monitor');
                ExamService::submit($id, 'admin');
                flash('success', 'The exam was submitted.');
                break;
            case 'reset':
                require_admin('manage');
                $reason = (string)input('reason');
                if ($reason === '') {
                    throw new RuntimeException('Give a reason for the reset. It is kept in the activity log.');
                }
                ExamService::reset($id, $reason);
                flash('success', 'The attempt was reset. A copy of it was archived, and the candidate can start again.');
                break;
        }
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('admin/attempt.php', ['id' => $id]);
}

$attempt = ExamService::finalizeIfExpired($attempt);
$exam = ExamService::exam((int)$attempt['exam_id']);
$s = db()->prepare('SELECT * FROM candidates WHERE id = ?');
$s->execute([$attempt['candidate_id']]);
$c = $s->fetch();
$seeResults = admin_can('results');
$review = ExamService::review($attempt);
$events = ExamService::events($id);
$snaps = array_reverse(glob(APP_ROOT . '/storage/snapshots/' . $id . '/*.jpg') ?: []);
$answered = count(array_filter($review, function ($q) { return $q['choice'] !== null; }));
$archives = db()->prepare('SELECT COUNT(*) FROM attempt_archive WHERE attempt_id = ?');
$archives->execute([$id]);
$archives = (int)$archives->fetchColumn();

admin_start($c['full_name'], $seeResults ? 'results' : 'monitor', $seeResults ? ['Results' => url('admin/results.php', ['exam' => $exam['id']])] : ['Live monitor' => url('admin/monitor.php', ['exam' => $exam['id']])]);
page_head($c['full_name'], e($c['reg_no']) . ($c['level'] ? ' · ' . e($c['level']) : '') . ' · <a href="' . e(url('admin/exam.php', ['id' => $exam['id']])) . '">' . e($exam['title']) . '</a>',
    ($seeResults && $attempt['status'] === 'submitted' ? '<a class="btn btn-light" href="' . e(url('slip.php', ['attempt' => $id])) . '">' . icon('award') . 'Result slip</a>' : '') . '<button class="btn btn-light" onclick="window.print()">' . icon('printer') . 'Print</button>');
?>
<div class="print-only mb-3"><strong><?= e(setting('institution_name')) ?></strong><br><?= e($exam['title']) ?> · <?= e($c['full_name']) ?> (<?= e($c['reg_no']) ?>)</div>
<div class="row g-4 mb-4">
  <div class="col-lg-8">
    <div class="card h-100"><div class="card-body">
      <div class="row g-3">
        <div class="col-6 col-md-3"><div class="small text-muted">Status</div><div class="mt-1"><?= attempt_chip($attempt) ?></div></div>
        <div class="col-6 col-md-3"><div class="small text-muted">Score</div><div class="h3 mb-0 tabular"><?= staff_score($attempt['score_percent']) ?></div><?php if ($attempt['correct_count'] !== null && $seeResults): ?><div class="small text-muted"><?= (int)$attempt['correct_count'] ?> / <?= (int)$attempt['total_count'] ?> correct</div><?php endif; ?></div>
        <div class="col-6 col-md-3"><div class="small text-muted">Answered</div><div class="h3 mb-0 tabular"><?= $answered ?> / <?= count($review) ?></div></div>
        <div class="col-6 col-md-3"><div class="small text-muted">Proctoring violations</div><div class="h3 mb-0 tabular<?= (int)$attempt['violations'] > 0 ? ' text-danger' : '' ?>"><?= (int)$attempt['violations'] ?></div><div class="small text-muted">left the page <?= (int)$attempt['focus_losses'] ?>×</div></div>
      </div>
      <hr>
      <dl class="row small mb-0">
        <dt class="col-sm-3">Started</dt><dd class="col-sm-9"><?= e(format_datetime($attempt['started_at'])) ?></dd>
        <?php if ($attempt['status'] === 'submitted'): ?>
          <dt class="col-sm-3">Submitted</dt><dd class="col-sm-9"><?= e(format_datetime($attempt['submitted_at'])) ?> <span class="text-muted">(<?= e(['candidate' => 'by the candidate', 'timeout' => 'time ran out', 'admin' => 'by an administrator', 'proctor' => 'automatically by proctoring', 'closed' => 'by the Exam Office when the paper was closed', 'imported' => 'imported from the old system'][$attempt['submit_reason']] ?? '') ?>)</span></dd>
        <?php elseif ($attempt['status'] === 'in_progress'): ?>
          <dt class="col-sm-3">Time left</dt><dd class="col-sm-9 tabular"><?= e(format_duration(max(0, ExamService::remainingSeconds($attempt)))) ?><?= (int)$attempt['extra_seconds'] ? ' <span class="text-muted">(includes ' . round((int)$attempt['extra_seconds'] / 60) . ' min added)</span>' : '' ?></dd>
          <dt class="col-sm-3">Last seen</dt><dd class="col-sm-9"><?= e(format_datetime($attempt['last_seen_at'], 'g:i:s a')) ?> <span class="text-muted">· on question <?= (int)$attempt['current_index'] + 1 ?></span></dd>
          <dt class="col-sm-3">Clock</dt><dd class="col-sm-9"><?= (int)$attempt['pausable'] ? 'Stops while the computer is off' : 'Runs continuously' ?><?= $attempt['locked_at'] ? ' <span class="chip chip-danger">Locked since ' . e(format_datetime($attempt['locked_at'], 'g:i a')) . '</span>' : '' ?></dd>
        <?php endif; ?>
        <dt class="col-sm-3">Computer</dt><dd class="col-sm-9"><?= e($attempt['ip_address'] ?: '—') ?></dd>
        <?php if ($archives): ?><dt class="col-sm-3">Earlier attempts</dt><dd class="col-sm-9"><?= $archives ?> reset and archived</dd><?php endif; ?>
      </dl>
    </div></div>
  </div>
  <div class="col-lg-4 no-print">
    <div class="card h-100"><div class="card-header">Actions</div><div class="card-body d-grid gap-3">
      <?php if ($attempt['status'] === 'in_progress' && admin_can('monitor')): ?>
        <?php if ($attempt['locked_at']): ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="unlock"><button class="btn btn-primary w-100"><?= icon('lock') ?>Unlock exam</button><div class="small text-muted mt-1"><?= e((string)$attempt['lock_reason']) ?></div></form>
        <?php else: ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="lock"><button class="btn btn-light btn-sm w-100" data-confirm="Lock this exam? The candidate's screen is covered and the clock stops until you unlock it."><?= icon('lock') ?>Lock exam</button></form>
        <?php endif; ?>
        <form method="post" class="input-group input-group-sm"><?= csrf_field() ?><input type="hidden" name="action" value="add_time">
          <input class="form-control" type="number" name="minutes" min="1" max="240" value="5" aria-label="Minutes"><span class="input-group-text">min</span><button class="btn btn-light"><?= icon('plus') ?>Add time</button></form>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="force_submit"><button class="btn btn-outline-primary btn-sm w-100" data-confirm="Submit this candidate's exam now with the answers they have chosen?">Submit now</button></form>
      <?php endif; ?>
      <?php if ($attempt['status'] !== 'assigned' && admin_can('manage')): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="reset">
          <label class="form-label small" for="reason">Reset so the candidate can write again</label>
          <input class="form-control form-control-sm mb-2" id="reason" name="reason" placeholder="Reason, e.g. computer failure" required>
          <button class="btn btn-outline-danger btn-sm w-100" data-confirm="Reset this attempt? The candidate's answers and score are archived and they start again from the beginning."><?= icon('refresh') ?>Reset attempt</button></form>
      <?php endif; ?>
      <?php if ($attempt['status'] === 'submitted' && !admin_can('manage')): ?><p class="small text-muted mb-0">No actions available.</p><?php endif; ?>
    </div></div>
  </div>
</div>

<div class="row g-4 mb-4">
  <div class="col-lg-<?= $snaps ? '7' : '12' ?>">
    <div class="card h-100"><div class="card-header d-flex justify-content-between"><span>Proctoring timeline</span><span class="small text-muted"><?= count($events) ?> event(s)</span></div><div class="card-body" style="max-height:420px;overflow-y:auto">
      <div class="d-flex align-items-center gap-3 mb-3"><?= passport($c, 'passport-md') ?><div><div class="fw-bold text-uppercase"><?= e($c['full_name']) ?></div><div class="small text-muted">Matric No. <?= e($c['reg_no']) ?><?= $c['level'] ? ' · ' . e($c['level']) : '' ?><?= $c['program'] ? ' · ' . e($c['program']) : '' ?></div></div></div>
      <?php if (!$events): ?><div class="text-muted small">Nothing recorded yet.</div><?php else: ?>
      <ul class="timeline">
        <?php foreach ($events as $ev): ?>
          <li class="<?= (int)$ev['counted'] ? 'v' : '' ?>"><span class="t"><?= e(date('g:i:s a', strtotime($ev['created_at']))) ?></span><span><span class="what"><?= e(ExamService::eventLabel($ev['type'])) ?></span><?= (int)$ev['counted'] ? ' <span class="chip chip-danger chip-plain">violation</span>' : '' ?><?= $ev['detail'] !== null && $ev['detail'] !== '' ? '<span class="d-block small text-muted">' . e($ev['detail']) . '</span>' : '' ?></span></li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </div></div>
  </div>
  <?php if ($snaps): ?>
  <div class="col-lg-5">
    <div class="card h-100"><div class="card-header d-flex justify-content-between"><span>Camera snapshots</span><span class="small text-muted"><?= count($snaps) ?></span></div><div class="card-body" style="max-height:420px;overflow-y:auto">
      <div class="snap-grid">
        <?php foreach (array_slice($snaps, 0, 60) as $file): $b = basename($file); ?>
          <figure><a href="<?= e(url('media.php', ['snap' => $id, 'file' => $b])) ?>" target="_blank" rel="noopener"><img src="<?= e(url('media.php', ['snap' => $id, 'file' => $b])) ?>" alt="Snapshot" loading="lazy"></a>
          <figcaption><?= e(preg_replace('/^(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})\.jpg$/', '$4:$5:$6', $b)) ?></figcaption></figure>
        <?php endforeach; ?>
      </div>
    </div></div>
  </div>
  <?php endif; ?>
</div>

<?php if ($seeResults): ?>
<div class="card">
  <div class="card-header">Answers <span class="text-muted fw-normal small">in the order the candidate saw them<?= $attempt['option_order'] ? '. Option letters are those of the question bank; the candidate saw the options shuffled.' : '' ?></span></div>
  <div class="card-body">
    <?php if (!$review): ?><div class="empty">No answers recorded.</div><?php endif; ?>
    <?php foreach ($review as $i => $q): $right = $q['correct'] === 'BONUS' || ($q['choice'] !== null && $q['choice'] === $q['correct']); ?>
      <div class="q-review">
        <div class="d-flex justify-content-between gap-3">
          <div class="fw-semibold"><span class="text-muted me-1"><?= $i + 1 ?>.</span><?= e($q['body']) ?><?php if ($pic = question_image_url($q)): ?><img class="qb-pic" src="<?= e($pic) ?>" alt="Question picture" loading="lazy"><?php endif; ?></div>
          <div class="flex-shrink-0"><?= $q['choice'] === null ? '<span class="chip">Not answered</span>' : ($right ? '<span class="chip chip-ok">Correct</span>' : '<span class="chip chip-danger">Wrong</span>') ?><?= $q['flagged'] ? ' <span class="chip chip-warn">Flagged</span>' : '' ?></div>
        </div>
        <div class="row g-1 mt-1">
          <?php foreach (ExamService::LETTERS as $l): $o = $q['option_' . strtolower($l)]; if ($o === null || $o === '') continue;
              $cls = $q['correct'] === $l ? ' correct' : ($q['choice'] === $l ? ' wrong' : ''); ?>
            <div class="col-md-6"><div class="opt<?= $cls ?>"><strong><?= $l ?>.</strong> <?= e($o) ?><?= $q['choice'] === $l ? ' ← chosen' : '' ?></div></div>
          <?php endforeach; ?>
        </div>
        <?php if ($q['correct'] === 'BONUS'): ?><div class="mt-2"><span class="chip chip-info">Bonus question</span></div><?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php else: ?>
<div class="card"><div class="empty"><?= icon('lock') ?><div class="title">Answers and scores are restricted</div><div>Only the Exam Office and ICT can see a candidate's answers and score.</div></div></div>
<?php endif; ?>
<?php admin_end(); ?>
