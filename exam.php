<?php
/** The exam screen. The questions are drawn by assets/js/exam.js from the data below. */
require __DIR__ . '/app/bootstrap.php';
$c = require_candidate();

$attemptId = input_int('attempt');
$attempt = ExamService::attempt($attemptId);
if (!$attempt || (int)$attempt['candidate_id'] !== (int)$c['id']) {
    redirect('home.php');
}
$attempt = ExamService::finalizeIfExpired($attempt);
if ($attempt['status'] === 'submitted') {
    redirect('done.php', ['attempt' => $attemptId]);
}
$token = $_SESSION['exam_tokens'][$attemptId] ?? '';
if ($attempt['status'] !== 'in_progress' || !hash_equals((string)$attempt['session_token'], (string)$token)) {
    // Not started here, or opened on another computer since: go through the start page.
    redirect('start.php', ['attempt' => $attemptId]);
}

// Opening the exam screen takes it over: any other window or tab with this exam stops working.
$token = ExamService::rotateToken($attemptId);
$_SESSION['exam_tokens'][$attemptId] = $token;
$attempt = ExamService::tick(ExamService::attempt($attemptId));

$exam = ExamService::exam((int)$attempt['exam_id']);
$paper = ExamService::paper($attempt);
$proctored = (int)$exam['proctoring'] === 1;

header('Cache-Control: no-store');
$data = [
    'attempt'   => $attemptId,
    'token'     => $token,
    'csrf'      => csrf_token(),
    'api'       => url('api/exam.php'),
    'snapApi'   => url('api/snapshot.php'),
    'home'      => url('home.php'),
    'remaining' => ExamService::remainingSeconds($attempt),
    'duration'  => (int)$attempt['duration_seconds'] + (int)$attempt['extra_seconds'],
    'position'  => (int)$attempt['current_index'],
    'resumed'   => (int)$attempt['time_used_seconds'] > 30 || (int)$attempt['current_index'] > 0,
    'proctor'   => [
        'on'         => $proctored,
        'max'        => $proctored ? (int)$exam['max_violations'] : 0,
        'action'     => $exam['violation_action'],
        'webcam'     => (int)$exam['webcam'] === 1,
        'violations' => (int)$attempt['violations'],
        'locked'     => !empty($attempt['locked_at']),
        'reason'     => (string)$attempt['lock_reason'],
    ],
    'questions' => $paper,
];
$level = trim((string)$c['level']);
$levelText = preg_match('/^\d+$/', $level) ? $level . ' Level' : $level; // "300" becomes "300 Level"; "Year 3" stays as it is
$mark = $c['reg_no'] . ' · ' . $c['full_name'];
html_head($exam['title'], 'exam-body x-exam');
?>
<div class="x-loading" id="xLoading"><div class="x-loader"></div><div class="t">Loading your examination</div><div class="s">Preparing your questions…</div></div>
<div class="x-offline d-none" id="xOffline"><?= icon('wifi-off') ?><span>You are offline. Your answers are kept on this computer and will be sent as soon as the connection returns.</span></div>
<div class="x-toast" id="xToast" role="status" aria-live="polite"><?= icon('check') ?><span>Answer saved</span></div>

<!-- Top bar -->
<header class="x-top">
  <div class="x-brand">
    <?= logo_badge() ?>
    <div class="x-title"><span class="t"><?= e($exam['title']) ?></span><span class="s"><?= e(trim(($exam['code'] ? $exam['code'] . ' · ' : '') . setting('institution_name'))) ?></span></div>
  </div>
  <div class="x-meta">
    <div class="x-timer" id="timer" role="timer" aria-live="off"><?= icon('clock') ?><span class="tm"><span class="tl">Time left</span><span id="timerText">--:--</span></span></div>
    <button type="button" class="x-icon-btn" id="calcBtn" title="Calculator" aria-label="Calculator"><?= icon('calc') ?></button>
    <div class="x-cand">
      <?= passport($c, 'passport-sm') ?>
      <div class="lh-sm">
        <div class="name"><?= e($c['full_name']) ?></div>
        <div class="meta">Matric No. <b><?= e($c['reg_no']) ?></b><?= $levelText !== '' ? ' · <b>' . e($levelText) . '</b>' : '' ?></div>
      </div>
    </div>
    <button type="button" class="x-submit-top" id="submitTop"><?= icon('check') ?><span>Submit</span></button>
  </div>
</header>

<!-- Phone / tablet: position and progress -->
<div class="x-mhead">
  <span class="q">Question <b id="mCur">1</b> / <?= count($paper) ?></span>
  <div class="bar"><span id="mBar"></span></div>
  <span class="a"><b id="mAns">0</b> answered</span>
</div>

<div class="x-wrap">
  <!-- Question panel (a slide-up drawer on phones) -->
  <aside class="x-side" id="xSide" aria-label="Questions">
    <div class="x-side-head">
      <div class="d-flex justify-content-between align-items-center">
        <div class="x-side-title"><?= icon('grid') ?>Questions</div>
        <button type="button" class="x-icon-btn x-drawer-close" id="drawerClose" aria-label="Close"><?= icon('x') ?></button>
      </div>
      <div class="x-legend">
        <span><i class="lg-a"></i>Answered</span><span><i class="lg-c"></i>Current</span><span><i class="lg-f"></i>Flagged</span><span><i class="lg-u"></i>Not answered</span>
      </div>
      <div class="pal-tabs w-100 mt-2" role="tablist" aria-label="Show questions">
        <button type="button" class="on" data-show="all">All</button><button type="button" data-show="unanswered">Unanswered</button><button type="button" data-show="flagged">Flagged</button>
      </div>
    </div>
    <div class="x-side-body">
      <div class="pal-blocks d-none" id="palBlocks" aria-label="Question blocks"></div>
      <div class="palette" id="palette" aria-label="Question navigator"></div>
      <div class="pal-empty d-none" id="palEmpty">Nothing here.</div>
    </div>
    <div class="x-side-foot">
      <?php if ((int)$exam['webcam'] === 1): ?><div class="x-cam d-none" id="camBox"><div class="x-cam-head" id="camHead"><span><?= icon('monitor') ?>Camera monitoring</span></div><video id="camView" autoplay muted playsinline></video></div><?php endif; ?>
      <div class="counters">
        <button type="button" class="counter c-done" data-filter="answered"><span class="n tabular" id="cAnswered">0</span><span class="t">Answered</span></button>
        <button type="button" class="counter c-left" data-filter="unanswered"><span class="n tabular" id="cLeft"><?= count($paper) ?></span><span class="t">Not answered</span></button>
        <button type="button" class="counter c-flag" data-filter="flagged"><span class="n tabular" id="cFlagged">0</span><span class="t">Flagged</span></button>
      </div>
      <div class="d-flex justify-content-between small mt-2 mb-1" style="color:var(--ink-2)"><span>Progress</span><span class="tabular"><span id="answeredCount">0</span> / <?= count($paper) ?> · <span id="pct">0</span>%</span></div>
      <div class="progress mb-3" style="height:8px"><div class="progress-bar bg-success" id="progressBar" style="width:0%"></div></div>
      <div class="d-grid gap-2">
        <button class="btn x-btn-outline" id="reviewBtn" type="button"><?= icon('list') ?>Review all answers</button>
        <button class="btn x-btn-success" id="submitBtn" type="button"><?= icon('check') ?>Submit exam</button>
      </div>
    </div>
  </aside>
  <div class="x-backdrop" id="xBackdrop"></div>

  <main class="x-main">
    <!-- Monitoring strip -->
    <div class="x-strip">
      <span class="it"><?= icon('shield') ?><?= $proctored ? 'Exam monitoring active' : 'Examination in progress' ?></span>
      <span class="it"><span class="lbl">Connection</span><span id="sConn" class="ok">Online</span></span>
      <?php if ($proctored): ?><span class="it"><span class="lbl">Violations</span><span id="sViol" class="tabular"><?= (int)$attempt['violations'] ?><?= (int)$exam['max_violations'] ? ' of ' . (int)$exam['max_violations'] : '' ?></span></span><?php endif; ?>
      <?php if ((int)$exam['webcam'] === 1): ?><span class="it"><span class="lbl">Camera</span><span id="sCam">Starting…</span></span><?php endif; ?>
      <span class="ms-auto save-state" id="saveState"></span>
    </div>

    <section class="x-card q-card" aria-live="polite">
      <div class="watermark" aria-hidden="true"><?= str_repeat('<span>' . e($mark) . '</span>', 24) ?></div>
      <div class="x-card-head">
        <div class="d-flex align-items-center gap-2 flex-wrap">
          <span class="x-qpill"><?= icon('exam') ?>Question <b id="qBadge">1</b><span class="of">of <?= count($paper) ?></span></span>
          <span id="qNum" class="visually-hidden">Question 1</span>
          <span class="q-state" id="qState">Not answered</span>
          <span class="q-flagged d-none" id="qFlagged"><?= icon('flag') ?>Flagged</span>
        </div>
        <div class="d-flex align-items-center gap-2">
          <div class="text-size" role="group" aria-label="Text size"><button type="button" id="fontDown" title="Smaller text">A<small>−</small></button><button type="button" id="fontUp" title="Larger text">A<small>+</small></button></div>
        </div>
      </div>
      <div class="x-card-body">
        <div class="q-text" id="qText"></div>
        <figure class="q-figure d-none" id="qFigure"><img id="qImg" alt="Picture for this question"><figcaption>Click the picture to enlarge it</figcaption></figure>
        <div class="x-options q-options" id="qOptions" role="radiogroup" aria-labelledby="qNum"></div>
      </div>
      <nav class="x-nav" aria-label="Move between questions">
        <button class="btn btn-prev" id="prevBtn" type="button"><?= icon('left') ?><span>Previous</span></button>
        <div class="x-nav-mid">
          <button class="btn btn-flag" id="flagBtn" type="button" aria-pressed="false"><?= icon('flag') ?><span>Flag</span></button>
          <button class="btn btn-clear" id="clearBtn" type="button"><?= icon('x') ?><span>Clear</span></button>
        </div>
        <button class="btn btn-next" id="nextBtn" type="button"><span>Next</span><?= icon('right') ?></button>
      </nav>
      <div class="q-hints"><span><span class="kbd">A</span>–<span class="kbd">E</span> choose an answer</span><span><span class="kbd">←</span> <span class="kbd">→</span> previous / next</span><span><span class="kbd">F</span> flag</span><span>Every answer is saved the moment you choose it</span></div>
    </section>
  </main>
</div>

<!-- Phone / tablet action bar -->
<div class="x-mbar" aria-label="Exam actions">
  <button type="button" class="x-mbtn" id="mPrev"><?= icon('left') ?><span>Previous</span></button>
  <button type="button" class="x-mbtn" id="mQuestions"><?= icon('grid') ?><span>Questions</span></button>
  <button type="button" class="x-mbtn x-mbtn-next" id="mNext"><span>Next</span><?= icon('right') ?></button>
  <button type="button" class="x-mbtn x-mbtn-finish" id="mFinish"><?= icon('check') ?><span>Finish exam</span></button>
</div>


<!-- Review: every question on one page before submitting. -->
<div class="review d-none" id="review" role="dialog" aria-modal="true" aria-labelledby="reviewTitle">
  <div class="review-card">
    <div class="review-head">
      <div>
        <div class="eyebrow">Before you submit</div>
        <h2 class="h3 mb-0" id="reviewTitle">Review your answers</h2>
      </div>
      <div class="review-stats"><span class="rs-a"><b id="rA">0</b> answered</span><span class="rs-u"><b id="rU">0</b> not answered</span><span class="rs-f"><b id="rF">0</b> flagged</span></div>
      <button type="button" class="btn-close" id="reviewClose" aria-label="Back to the exam"></button>
    </div>
    <div class="review-tools">
      <div class="pal-tabs" id="reviewTabs"><button type="button" class="on" data-show="all">All questions</button><button type="button" data-show="unanswered">Not answered</button><button type="button" data-show="flagged">Flagged</button></div>
      <div class="search"><?= icon('search') ?><input class="form-control form-control-sm" id="reviewSearch" placeholder="Find a question"></div>
    </div>
    <div class="review-list" id="reviewList"></div>
    <div class="review-foot">
      <span class="small text-muted">Click a question to go back to it. Time keeps running while you review.</span>
      <div class="d-flex gap-2"><button type="button" class="btn btn-prev" id="reviewBack"><?= icon('left') ?>Back to the exam</button><button type="button" class="btn btn-success" id="reviewSubmit"><?= icon('check') ?>Submit exam</button></div>
    </div>
  </div>
</div>

<div class="lightbox d-none" id="lightbox" role="dialog" aria-label="Picture"><img id="lightImg" alt="Picture for this question, enlarged"></div>

<div class="calc d-none" id="calc" role="dialog" aria-label="Calculator">
  <div class="calc-head" id="calcHead"><span>Calculator</span><button type="button" class="btn-close btn-sm" id="calcClose" aria-label="Close"></button></div>
  <div class="calc-screen tabular" id="calcScreen">0</div>
  <div class="calc-keys" id="calcKeys">
    <button data-k="C">C</button><button data-k="back">⌫</button><button data-k="%" class="op">%</button><button data-k="/" class="op">÷</button>
    <button data-k="7">7</button><button data-k="8">8</button><button data-k="9">9</button><button data-k="*" class="op">×</button>
    <button data-k="4">4</button><button data-k="5">5</button><button data-k="6">6</button><button data-k="-" class="op">−</button>
    <button data-k="1">1</button><button data-k="2">2</button><button data-k="3">3</button><button data-k="+" class="op">+</button>
    <button data-k="0" style="grid-column:span 2">0</button><button data-k=".">.</button><button data-k="=" class="eq">=</button>
  </div>
</div>

<!-- Full-screen gate: shown before the paper, after leaving full screen, and while the exam is locked. -->
<div class="gate d-none" id="gate" role="dialog" aria-modal="true" aria-labelledby="gateTitle">
  <div class="gate-card">
    <div class="gate-head">
      <?= logo_badge() ?>
      <div><div class="inst"><?= e(setting('institution_name')) ?></div><div class="sub"><?= e($exam['title']) ?></div></div>
    </div>
    <div class="gate-body">
      <div class="gate-id">
        <?= passport($c, 'passport-lg') ?>
        <div>
          <div class="name"><?= e($c['full_name']) ?></div>
          <div class="meta">Matric No. <b><?= e($c['reg_no']) ?></b></div>
          <div class="meta"><?= e(trim($levelText . ($c['program'] ? ' · ' . $c['program'] : ''), ' ·')) ?></div>
        </div>
      </div>
      <div class="gate-state" id="gateState">
        <span class="gate-icon" id="gateIcon"><?= icon('shield') ?></span>
        <h2 class="h3 mb-1" id="gateTitle">Proctored examination</h2>
        <p class="mb-0" id="gateText"></p>
      </div>
      <ul class="gate-rules" id="gateRules">
        <li>The paper runs in <strong>full screen</strong>. Leaving full screen, switching to another window or opening another tab is a <strong>violation</strong>.</li>
        <?php if ($proctored && (int)$exam['max_violations'] > 0): ?>
          <li>After <strong><?= (int)$exam['max_violations'] ?> violations</strong> <?= ['warn' => 'the invigilator is alerted', 'lock' => 'the exam is <strong>locked</strong> until an invigilator unlocks it', 'submit' => 'the exam is <strong>submitted automatically</strong>'][$exam['violation_action']] ?>.</li>
        <?php endif; ?>
        <li>Every violation is reported live to the Exam Office.</li>
        <?php if ((int)$exam['webcam'] === 1): ?><li>Your <strong>camera</strong> takes a photo every minute. Allow camera access when asked.</li><?php endif; ?>
        <li>If your computer goes off, sign in again on any computer: you continue on the same question<?= (int)$exam['pause_offline'] ? ' with the time you had left' : '' ?>.</li>
      </ul>
      <button class="btn btn-primary btn-lg w-100" id="gateBtn" type="button"><?= icon('play') ?><span>Enter full screen and begin</span></button>
      <div class="gate-wait d-none" id="gateWait"><span class="spinner-border spinner-border-sm"></span> Waiting for the invigilator…</div>
    </div>
  </div>
</div>

<div class="modal fade" id="submitModal" tabindex="-1" aria-labelledby="submitTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header"><h2 class="modal-title h3" id="submitTitle">Submit your exam?</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body">
        <div class="sub-tiles">
          <div class="st st-a"><b id="sA">0</b><span>Answered</span></div>
          <div class="st st-u"><b id="sU">0</b><span>Not answered</span></div>
          <div class="st st-f"><b id="sF">0</b><span>Flagged</span></div>
        </div>
        <div class="sub-warn d-none" id="submitWarn"><?= icon('alert') ?><span id="submitWarnText"></span></div>
        <p class="mb-0 mt-3"><strong>Once you submit, you cannot change any answer.</strong></p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-prev" data-bs-dismiss="modal"><?= icon('left') ?>Go back to the exam</button>
        <button type="button" class="btn btn-finish" id="confirmSubmit"><?= icon('check') ?>Yes, submit my exam</button>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="blockModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-body p-4 text-center">
    <div class="mb-2" style="color:var(--warn)"><?= icon('alert', 'fs-1') ?></div>
    <h2 class="h3" id="blockTitle">Please wait</h2>
    <p id="blockText" class="mb-3"></p>
    <a class="btn btn-primary" id="blockAction" href="<?= e(url('home.php')) ?>">Go to my exams</a>
  </div></div></div>
</div>

<div class="notice-toast" id="notices"></div>

<script src="<?= e(asset('vendor/bootstrap.bundle.min.js')) ?>"></script>
<script>window.EXAM = <?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= e(asset('js/exam.js')) ?>"></script>
</body>
</html>
