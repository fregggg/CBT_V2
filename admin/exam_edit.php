<?php
/** Create or edit an exam's settings. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('manage');

/** Put a paper at the end of a sitting and give it to the candidates already in that sitting. */
function place_in_sitting(int $examId, ?int $from, ?int $to): void
{
    if ($from === $to) {
        return;
    }
    if ($to === null) {
        db()->prepare('UPDATE exams SET sitting_id = NULL, sitting_position = 0 WHERE id = ?')->execute([$examId]);
        return;
    }
    $s = db()->prepare('SELECT COALESCE(MAX(sitting_position), 0) + 1 FROM exams WHERE sitting_id = ?');
    $s->execute([$to]);
    db()->prepare('UPDATE exams SET sitting_id = ?, sitting_position = ? WHERE id = ?')->execute([$to, (int)$s->fetchColumn(), $examId]);
    $c = db()->prepare('SELECT DISTINCT a.candidate_id FROM attempts a JOIN exams e ON e.id = a.exam_id WHERE e.sitting_id = ? AND e.id <> ?');
    $c->execute([$to, $examId]);
    $n = ExamService::assign($examId, $c->fetchAll(PDO::FETCH_COLUMN));
    if ($n) {
        flash('info', "$n candidate(s) already in the sitting were assigned this paper.");
    }
}

$id = input_int('id');
$exam = $id ? ExamService::exam($id) : null;
if ($id && !$exam) {
    flash('error', 'Exam not found.');
    redirect('admin/exams.php');
}
$defaults = [
    'title' => '', 'code' => '', 'instructions' => '', 'duration_minutes' => 60, 'question_limit' => 0,
    'shuffle_questions' => 1, 'shuffle_options' => 0, 'pass_mark' => 50,
    'proctoring' => 1, 'max_violations' => 3, 'violation_action' => 'lock', 'webcam' => 0, 'pause_offline' => 1,
    'access_code' => '', 'starts_at' => null, 'ends_at' => null,
];
$v = $exam ?: $defaults;
$v["sitting_id"] = $exam ? $exam["sitting_id"] : (input_int("sitting") ?: null);
$sittings = db()->query("SELECT id, title FROM sittings ORDER BY id DESC")->fetchAll();
$errors = [];

if (is_post()) {
    verify_csrf();
    $toDate = function (string $s): ?string {
        $s = trim($s);
        if ($s === '') {
            return null;
        }
        $t = strtotime($s);
        return $t ? date('Y-m-d H:i:s', $t) : null;
    };
    $v = [
        'title'             => (string)input('title'),
        'code'              => (string)input('code'),
        'instructions'      => (string)input('instructions'),
        'duration_minutes'  => input_int('duration_minutes'),
        'question_limit'    => max(0, input_int('question_limit')),
        'shuffle_questions' => input('shuffle_questions') ? 1 : 0,
        'shuffle_options'   => input('shuffle_options') ? 1 : 0,
        'proctoring'        => input('proctoring') ? 1 : 0,
        'max_violations'    => max(0, min(50, input_int('max_violations', 3))),
        'violation_action'  => in_array(input('violation_action'), ['warn', 'lock', 'submit'], true) ? (string)input('violation_action') : 'lock',
        'webcam'            => input('webcam') ? 1 : 0,
        'pause_offline'     => input('pause_offline') ? 1 : 0,
        'pass_mark'         => (float)input('pass_mark', '50'),
        'access_code'       => (string)input('access_code'),
        'starts_at'         => $toDate((string)input('starts_at')),
        'ends_at'           => $toDate((string)input('ends_at')),
    ];
    $v['sitting_id'] = input_int('sitting_id') ?: null;
    if ($v['title'] === '') {
        $errors[] = 'Enter a title.';
    }
    if ($v['duration_minutes'] < 1 || $v['duration_minutes'] > 600) {
        $errors[] = 'The duration must be between 1 and 600 minutes.';
    }
    if ($v['pass_mark'] < 0 || $v['pass_mark'] > 100) {
        $errors[] = 'The pass mark must be between 0 and 100.';
    }
    if ($v['starts_at'] && $v['ends_at'] && $v['ends_at'] <= $v['starts_at']) {
        $errors[] = 'The closing time must be after the opening time.';
    }
    if (!$errors) {
        $cols = array_keys($defaults);
        $vals = array_map(function ($k) use ($v) { return $v[$k] === '' && in_array($k, ['code', 'access_code'], true) ? null : $v[$k]; }, $cols);
        if ($exam) {
            $set = implode(', ', array_map(function ($c) { return "$c = ?"; }, $cols));
            db()->prepare("UPDATE exams SET $set WHERE id = ?")->execute(array_merge($vals, [$id]));
            audit('exam_updated', "Exam #$id: " . $v['title']);
            place_in_sitting($id, $exam['sitting_id'] ? (int)$exam['sitting_id'] : null, $v['sitting_id']);
            flash('success', 'Paper settings saved.');
            redirect('admin/exam.php', ['id' => $id]);
        }
        $cols[] = 'created_by';
        $vals[] = current_admin()['id'];
        db()->prepare('INSERT INTO exams (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute($vals);
        $newId = (int)db()->lastInsertId();
        audit('exam_created', "Exam #$newId: " . $v['title']);
        place_in_sitting($newId, null, $v['sitting_id']);
        flash('success', 'Paper created. Now add its questions.');
        redirect('admin/exam.php', ['id' => $newId, 'tab' => 'questions']);
    }
}

$dt = function ($s) { return $s ? date('Y-m-d\TH:i', strtotime($s)) : ''; };
admin_start($exam ? 'Paper settings' : 'New paper', 'exams', ['Papers' => url('admin/exams.php')]);
page_head($exam ? 'Paper settings' : 'New paper', $exam ? e($exam['title']) : 'Set up the paper. You will add questions and candidates next.', '', 'Examinations');
?>
<?php if ($errors): ?><div class="alert alert-danger"><?= implode('<br>', array_map('e', $errors)) ?></div><?php endif; ?>
<form method="post" class="row g-4">
  <?= csrf_field() ?>
  <div class="col-lg-8">
    <div class="card mb-4"><div class="card-header">Details</div><div class="card-body">
      <div class="row g-3">
        <div class="col-md-8"><label class="form-label" for="title">Title</label><input class="form-control" id="title" name="title" value="<?= e($v['title']) ?>" required placeholder="e.g. PCN26 Stream C – Medical Surgical Nursing"></div>
        <div class="col-md-4"><label class="form-label" for="code">Code / paper</label><input class="form-control" id="code" name="code" value="<?= e($v['code']) ?>" placeholder="e.g. MCQ Paper 1"></div>
        <div class="col-12"><label class="form-label" for="instructions">Instructions for candidates</label><textarea class="form-control" id="instructions" name="instructions" rows="4" placeholder="Shown before the exam starts. Standard instructions about the timer and saving are added automatically."><?= e($v['instructions']) ?></textarea></div>
      </div>
    </div></div>

    <div class="card"><div class="card-header">Paper</div><div class="card-body">
      <div class="row g-3">
        <div class="col-sm-4"><label class="form-label" for="dur">Duration (minutes)</label><input class="form-control" type="number" min="1" max="600" id="dur" name="duration_minutes" value="<?= (int)$v['duration_minutes'] ?>" required></div>
        <div class="col-sm-4"><label class="form-label" for="ql">Questions per candidate</label><input class="form-control" type="number" min="0" id="ql" name="question_limit" value="<?= (int)$v['question_limit'] ?>"><div class="form-text">0 = every question in the bank.</div></div>
        <div class="col-sm-4"><label class="form-label" for="pm">Pass mark (%)</label><input class="form-control" type="number" min="0" max="100" step="0.5" id="pm" name="pass_mark" value="<?= e((string)(float)$v['pass_mark']) ?>"></div>
        <div class="col-12">
          <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="sq" name="shuffle_questions" value="1"<?= (int)$v['shuffle_questions'] ? ' checked' : '' ?>><label class="form-check-label" for="sq">Shuffle question order for each candidate</label></div>
          <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="so" name="shuffle_options" value="1"<?= (int)$v['shuffle_options'] ? ' checked' : '' ?>><label class="form-check-label" for="so">Shuffle option order <span class="text-muted">(options such as “All of the above” stay last)</span></label></div>
        </div>
      </div>
    </div></div>

    <div class="card mt-4"><div class="card-header">Proctoring and clock</div><div class="card-body">
      <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" role="switch" id="pr" name="proctoring" value="1"<?= (int)$v['proctoring'] ? ' checked' : '' ?>><label class="form-check-label" for="pr"><strong>Lock-down proctoring</strong> <span class="text-muted">– the exam runs in full screen; leaving it, switching windows or opening another tab is a violation reported live to the monitor</span></label></div>
      <div class="row g-3 mb-3 ps-sm-5">
        <div class="col-sm-4"><label class="form-label" for="mv">Violations allowed</label><input class="form-control" type="number" min="0" max="50" id="mv" name="max_violations" value="<?= (int)$v['max_violations'] ?>"><div class="form-text">0 = record only.</div></div>
        <div class="col-sm-8"><label class="form-label" for="va">When the limit is reached</label>
          <select class="form-select" id="va" name="violation_action">
            <option value="lock"<?= $v['violation_action'] === 'lock' ? ' selected' : '' ?>>Lock the exam until an invigilator unlocks it (clock stops)</option>
            <option value="warn"<?= $v['violation_action'] === 'warn' ? ' selected' : '' ?>>Warn the candidate and alert the monitor only</option>
            <option value="submit"<?= $v['violation_action'] === 'submit' ? ' selected' : '' ?>>Submit the exam automatically</option>
          </select></div>
      </div>
      <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" role="switch" id="wc" name="webcam" value="1"<?= (int)$v['webcam'] ? ' checked' : '' ?>><label class="form-check-label" for="wc"><strong>Camera snapshots</strong> <span class="text-muted">– a photo every minute, shown live on the monitor. Needs a webcam and, on the live site, HTTPS.</span></label></div>
      <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="po" name="pause_offline" value="1"<?= (int)$v['pause_offline'] ? ' checked' : '' ?>><label class="form-check-label" for="po"><strong>Stop the clock while a computer is off</strong> <span class="text-muted">– after a power cut the candidate continues on the same question with the time they had left. Each pause is shown on the monitor.</span></label></div>
    </div></div>
  </div>

  <div class="col-lg-4">
    <div class="card mb-4"><div class="card-header">Sitting</div><div class="card-body">
      <label class="form-label" for="sit">Part of sitting</label>
      <select class="form-select" id="sit" name="sitting_id">
        <option value="">None – a stand-alone paper</option>
        <?php foreach ($sittings as $si): ?><option value="<?= (int)$si['id'] ?>"<?= (int)$v['sitting_id'] === (int)$si['id'] ? ' selected' : '' ?>><?= e($si['title']) ?></option><?php endforeach; ?>
      </select>
      <div class="form-text">Papers in a sitting are assigned together and shown to candidates as one group.</div>
    </div></div>
    <div class="card mb-4"><div class="card-header">Availability</div><div class="card-body">
      <div class="alert alert-info small d-flex gap-2 mb-3"><?= icon('lock', 'flex-shrink-0 mt-1') ?><div><?= $exam ? 'Status: <strong>' . e(['draft' => 'Not available', 'active' => 'Available to candidates', 'closed' => 'Closed'][$exam['status']]) . '</strong>. ' : 'A new paper is <strong>not available</strong> to candidates. ' ?>Only the Exam Office or ICT can make a paper available, with the <em>Make available</em> button on the paper's page.</div></div>
      <div class="mb-3"><label class="form-label" for="sa">Opens at <span class="text-muted fw-normal">(optional)</span></label><input class="form-control" type="datetime-local" id="sa" name="starts_at" value="<?= e($dt($v['starts_at'])) ?>"></div>
      <div class="mb-3"><label class="form-label" for="ea">Closes at <span class="text-muted fw-normal">(optional)</span></label><input class="form-control" type="datetime-local" id="ea" name="ends_at" value="<?= e($dt($v['ends_at'])) ?>"><div class="form-text">No new starts after this time. Candidates already writing can finish.</div></div>
      <div><label class="form-label" for="ac">Access code <span class="text-muted fw-normal">(optional)</span></label><input class="form-control" id="ac" name="access_code" value="<?= e($v['access_code']) ?>" autocomplete="off"><div class="form-text">If set, candidates must enter this code to start. Announce it in the hall.</div></div>
    </div></div>
    <div class="d-grid gap-2">
      <button class="btn btn-primary"><?= $exam ? 'Save settings' : 'Create paper' ?></button>
      <a class="btn btn-light" href="<?= e($exam ? url('admin/exam.php', ['id' => $id]) : url('admin/exams.php')) ?>">Cancel</a>
    </div>
  </div>
</form>
<?php admin_end(); ?>
