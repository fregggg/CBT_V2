<?php
/** Candidate home: assigned exams, grouped by sitting. */
require __DIR__ . '/app/bootstrap.php';
$c = require_candidate();

// Close any attempt whose time ran out while the candidate was away.
foreach (ExamService::candidateExams((int)$c['id']) as $row) {
    if ($row['status'] === 'in_progress') {
        ExamService::finalizeIfExpired(ExamService::attempt((int)$row['id']));
    }
}
$groups = ExamService::candidateGroups((int)$c['id']);
$total = 0;
$done = 0;
foreach ($groups as $g) {
    foreach ($g['papers'] as $p) {
        $total++;
        $done += $p['status'] === 'submitted' ? 1 : 0;
    }
}

$pct = function ($v) { return rtrim(rtrim(number_format((float)$v, 1), '0'), '.') . '%'; };

candidate_start('My exams');
?>
<main class="cand-wrap">
  <?php render_flashes(); ?>
  <section class="welcome">
    <div class="d-flex align-items-center gap-3">
    <?= passport($c, 'passport-md') ?>
    <div>
      <div class="eyebrow">Candidate</div>
      <h1 class="text-uppercase"><?= e($c['full_name']) ?></h1>
      <div class="meta-list">
        <span><?= icon('user') ?>Matric No. <?= e($c['reg_no']) ?></span>
        <?php if ($c['program']): ?><span><?= icon('building') ?><?= e($c['program']) ?></span><?php endif; ?>
        <?php if ($c['level']): ?><span><?= icon('layers') ?><?= e($c['level']) ?><?= $c['semester'] ? ' · ' . e($c['semester']) : '' ?></span><?php endif; ?>
      </div>
    </div>
    </div>
    <?php if ($total): ?>
      <div class="text-end">
        <div class="small text-muted mb-1">Papers completed</div>
        <div class="h3 mb-1 tabular"><?= $done ?> of <?= $total ?></div>
        <div class="progress" style="height:6px;width:180px"><div class="progress-bar bg-success" style="width:<?= $total ? $done * 100 / $total : 0 ?>%"></div></div>
      </div>
    <?php endif; ?>
  </section>

  <?php if (!$groups): ?>
    <div class="group-card"><div class="empty"><?= icon('exam') ?><div class="title">No examinations are assigned to you yet</div><div>If you expected one, please tell the invigilator.</div></div></div>
  <?php endif; ?>

  <div class="d-grid gap-4">
  <?php foreach ($groups as $g):
      $isSitting = $g['sitting'] !== null;
      $papers = $g['papers'];
      $gDone = count(array_filter($papers, function ($p) { return $p['status'] === 'submitted'; }));
      ?>
    <section class="group-card">
      <?php if ($isSitting): ?>
      <div class="group-head">
        <div>
          <div class="eyebrow">Sitting · <?= count($papers) ?> papers</div>
          <h2><?= e($g['title']) ?></h2>
          <?php if ($g['description']): ?><div class="small text-muted mt-1"><?= e($g['description']) ?></div><?php endif; ?>
        </div>
        <div class="text-end">
          <div class="steps mb-1 justify-content-end" aria-hidden="true">
            <?php foreach ($papers as $p): ?><span class="<?= $p['status'] === 'submitted' ? 'done' : ($p['status'] === 'in_progress' ? 'now' : '') ?>"></span><?php endforeach; ?>
          </div>
          <div class="small text-muted"><?= $gDone ?> of <?= count($papers) ?> submitted<?= $g['sequential'] ? ' · write in order' : '' ?></div>
        </div>
      </div>
      <?php endif; ?>

      <?php foreach ($papers as $i => $x):
          $exam = ['id' => $x['exam_id'], 'status' => $x['exam_status'], 'starts_at' => $x['starts_at'], 'ends_at' => $x['ends_at'],
                   'sitting_id' => $x['sitting_id'], 'sitting_position' => $x['sitting_position']];
          $reason = ExamService::unavailableReason($exam, $x);
          $locked = $x['status'] === 'assigned' && $reason !== null && strpos($reason, 'Finish ') === 0;
          $state = $x['status'] === 'submitted' ? 'is-done' : ($x['status'] === 'in_progress' ? 'is-progress' : ($locked ? 'is-locked' : ''));
          $count = (int)$x['question_limit'] > 0 ? min((int)$x['question_limit'], (int)$x['question_bank']) : (int)$x['question_bank'];
          ?>
        <div class="paper <?= $state ?>">
          <div class="num"><?= $x['status'] === 'submitted' ? icon('check') : ($locked ? icon('lock') : ($isSitting ? $i + 1 : icon('exam'))) ?></div>
          <div class="body">
            <div class="d-flex flex-wrap align-items-center gap-2"><span class="title"><?= e($x['title']) ?></span><?= attempt_chip($x) ?></div>
            <div class="meta-list mt-1">
              <?php if ($x['code']): ?><span><?= e($x['code']) ?></span><?php endif; ?>
              <span><?= icon('exam') ?><?= $count ?> questions</span>
              <span><?= icon('clock') ?><?= (int)$x['duration_minutes'] ?> minutes</span>
              <?php if ($x['status'] === 'submitted'): ?>
                <span><?= icon('check') ?>Submitted <?= e(format_datetime($x['submitted_at'], 'j M, g:i a')) ?></span>
              <?php elseif ($x['status'] === 'in_progress'): ?>
                <span class="fw-semibold" style="color:var(--warn)"><?= icon('clock') ?><?= e(format_duration(max(0, ExamService::remainingSeconds($x)))) ?> left</span>
              <?php elseif ($x['starts_at']): ?>
                <span><?= icon('calendar') ?>Opens <?= e(format_datetime($x['starts_at'])) ?></span>
              <?php endif; ?>
            </div>
            <?php if ($reason !== null && $x['status'] === 'assigned'): ?><div class="small text-muted mt-1"><?= e($reason) ?></div><?php endif; ?>
          </div>
          <div class="text-end">
            <?php if ($x['status'] === 'submitted'): ?>
              <?php if ((int)$x['show_result'] === 1 && $x['score_percent'] !== null): ?>
                <div class="h3 mb-0 tabular"><?= e($pct($x['score_percent'])) ?></div><div class="small text-muted"><?= (int)$x['correct_count'] ?> of <?= (int)$x['total_count'] ?> correct</div><a class="small" href="<?= e(url('slip.php', ['attempt' => $x['id']])) ?>"><?= icon('printer') ?>Result slip</a>
              <?php else: ?>
                <span class="small text-muted">Result not yet published</span>
              <?php endif; ?>
            <?php elseif ($x['status'] === 'in_progress'): ?>
              <a class="btn btn-primary" href="<?= e(url('start.php', ['attempt' => $x['id']])) ?>"><?= icon('play') ?>Continue</a>
            <?php elseif ($reason === null): ?>
              <a class="btn btn-primary" href="<?= e(url('start.php', ['attempt' => $x['id']])) ?>"><?= icon('play') ?>Start</a>
            <?php else: ?>
              <button class="btn btn-light" disabled><?= $locked ? icon('lock') . 'Locked' : 'Not open' ?></button>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </section>
  <?php endforeach; ?>
  </div>
</main>
<?php candidate_end(); ?>
