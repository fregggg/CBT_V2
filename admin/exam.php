<?php
/** One exam: overview, question bank and assigned candidates. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('view');

$id = input_int('id');
$exam = ExamService::exam($id);
if (!$exam) {
    flash('error', 'Exam not found.');
    redirect('admin/exams.php');
}
$tab = in_array(input('tab'), ['overview', 'questions', 'candidates'], true) ? (string)input('tab') : 'overview';
// The answer key is for the Exam Office and ICT only, never invigilators.
$canKey = admin_can('manage') || admin_can('results');
if ($tab === 'questions' && !$canKey) {
    $tab = 'overview';
}
$pdo = db();

$startedCount = function () use ($pdo, $id): int {
    $s = $pdo->prepare("SELECT COUNT(*) FROM attempts WHERE exam_id = ? AND status <> 'assigned'");
    $s->execute([$id]);
    return (int)$s->fetchColumn();
};

// ---------------------------------------------------------------- downloads
if (input('export') === 'questions') {
    require_admin('manage');
    $s = $pdo->prepare('SELECT body, option_a, option_b, option_c, option_d, option_e, correct FROM questions WHERE exam_id = ? ORDER BY position, id');
    $s->execute([$id]);
    send_csv(($exam['code'] ?: $exam['title']) . ' questions.csv', ['question', 'option_a', 'option_b', 'option_c', 'option_d', 'option_e', 'answer'], $s->fetchAll(PDO::FETCH_NUM));
}

// ---------------------------------------------------------------- actions
if (is_post()) {
    verify_csrf();
    $action = (string)input('action');
    require_admin(in_array($action, ['release', 'withhold'], true) ? 'release' : (in_array($action, ['status', 'finish'], true) ? 'publish' : 'manage'));
    try {
        switch ($action) {
            case 'release':
            case 'withhold':
                ExamService::releaseResults($id, $action === 'release');
                flash('success', $action === 'release' ? 'Results are now visible to students for this paper.' : 'Results are hidden. Students no longer see their scores.');
                break;

            case 'status':
                $st = (string)input('status');
                if (in_array($st, ['draft', 'active', 'closed'], true)) {
                    if ($st === 'active' && ExamService::questionCount($id) === 0) {
                        throw new RuntimeException('Add questions before opening the exam.');
                    }
                    $pdo->prepare('UPDATE exams SET status = ? WHERE id = ?')->execute([$st, $id]);
                    audit('exam_status', "Exam #$id → $st by " . current_admin()['name']);
                    $done = $st === 'closed' && input('finish') ? ExamService::submitUnfinished([$id]) : 0;
                    flash('success', ['active' => 'The paper is now available. Assigned candidates can start it.', 'closed' => 'The paper is closed to new starts.' . ($done ? " $done unfinished paper(s) were submitted." : ''), 'draft' => 'The paper is now a draft and hidden from candidates.'][$st]);
                }
                break;

            case 'finish':
                $n = ExamService::submitUnfinished([$id]);
                flash($n ? 'success' : 'info', $n ? "$n unfinished paper(s) submitted with the answers chosen so far." : 'Nobody is writing this paper.');
                break;

            case 'images':
                // Pictures matched by the name used in the question file ([img:heart.jpg]),
                // or by question number (12.jpg is question 12 in the bank's order).
                $tab = 'questions';
                $files = $_FILES['images'] ?? null;
                if (!$files || !is_array($files['name']) || !array_filter($files['name'])) {
                    throw new RuntimeException('Choose the pictures to upload.');
                }
                $qs = $pdo->prepare('SELECT id, image_ref FROM questions WHERE exam_id = ? ORDER BY position, id');
                $qs->execute([$id]);
                $byRef = [];
                $byNum = [];
                foreach ($qs->fetchAll() as $i => $row) {
                    $byNum[$i + 1] = (int)$row['id'];
                    if ($row['image_ref']) {
                        $byRef[strtolower($row['image_ref'])][] = (int)$row['id'];
                    }
                }
                $saved = 0;
                $unmatched = [];
                foreach ($files['name'] as $k => $name) {
                    if ($files['error'][$k] !== UPLOAD_ERR_OK) {
                        $unmatched[] = $name;
                        continue;
                    }
                    $targets = $byRef[strtolower(basename((string)$name))] ?? [];
                    $stem = pathinfo((string)$name, PATHINFO_FILENAME);
                    if (!$targets && ctype_digit($stem) && isset($byNum[(int)$stem])) {
                        $targets = [$byNum[(int)$stem]];
                    }
                    if (!$targets) {
                        $unmatched[] = $name;
                        continue;
                    }
                    try {
                        foreach ($targets as $qid) {
                            store_question_image($qid, $files['tmp_name'][$k], (int)$files['size'][$k]);
                            $saved++;
                        }
                    } catch (RuntimeException $e) {
                        $unmatched[] = $name . ' (' . $e->getMessage() . ')';
                    }
                }
                audit('question_images', "Exam #$id: $saved picture(s)");
                flash($saved ? 'success' : 'warning', "$saved picture(s) attached to questions.");
                if ($unmatched) {
                    flash('warning', 'Not matched to any question: ' . implode(', ', array_slice($unmatched, 0, 12)));
                }
                break;

            case 'upload':
                $tab = 'questions';
                $mode = input('mode') === 'replace' ? 'replace' : 'append';
                // Either a file, or a paper pasted from Word into the text box.
                $pasted = trim((string)($_POST['pasted'] ?? ''));
                if ($pasted !== '') {
                    if (strlen($pasted) > 5 * 1024 * 1024) {
                        throw new RuntimeException('The pasted text is too long (over 5 MB).');
                    }
                    $tmp = tempnam(sys_get_temp_dir(), 'q');
                    file_put_contents($tmp, $pasted);
                    $_FILES['file'] = ['tmp_name' => $tmp, 'name' => 'pasted-paper.txt', 'size' => strlen($pasted), 'error' => UPLOAD_ERR_OK];
                    $ext = 'txt';
                } else {
                    if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                        throw new RuntimeException('Paste the questions into the box, or choose a .txt or .csv question file.');
                    }
                    $ext = strtolower(pathinfo((string)$_FILES['file']['name'], PATHINFO_EXTENSION));
                    if (!in_array($ext, ['txt', 'csv'], true) || $_FILES['file']['size'] > 5 * 1024 * 1024) {
                        throw new RuntimeException('The file must be a .txt or .csv file under 5 MB.');
                    }
                }
                $parsed = QuestionParser::parseFile($_FILES['file']['tmp_name'], (string)$_FILES['file']['name']);
                if (!$parsed['questions']) {
                    throw new RuntimeException('No questions could be read from that file. ' . implode(' ', array_slice($parsed['errors'], 0, 3)));
                }
                if ($mode === 'replace' && $startedCount() > 0) {
                    throw new RuntimeException('Candidates have already started this exam, so its questions cannot be replaced. Add questions instead, or edit them one by one.');
                }
                // Keep a copy of every uploaded file.
                @copy($_FILES['file']['tmp_name'], APP_ROOT . '/storage/imports/' . date('Ymd-His') . "-exam$id." . $ext);
                if ($pasted !== '') {
                    @unlink($_FILES['file']['tmp_name']);
                }
                $pdo->beginTransaction();
                if ($mode === 'replace') {
                    $pdo->prepare('DELETE FROM questions WHERE exam_id = ?')->execute([$id]);
                }
                $pos = (int)$pdo->query('SELECT COALESCE(MAX(position), 0) FROM questions WHERE exam_id = ' . $id)->fetchColumn();
                $ins = $pdo->prepare('INSERT INTO questions (exam_id, position, body, option_a, option_b, option_c, option_d, option_e, correct, image_ref) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                foreach ($parsed['questions'] as $q) {
                    $ins->execute([$id, ++$pos, $q['body'], $q['option_a'], $q['option_b'], $q['option_c'], $q['option_d'], $q['option_e'], $q['correct'], $q['image_ref'] ?? null]);
                }
                $pdo->commit();
                $n = count($parsed['questions']);
                audit('questions_uploaded', "Exam #$id: $n question(s), $mode, file " . $_FILES['file']['name']);
                flash('success', "$n question(s) " . ($mode === 'replace' ? 'loaded, replacing the previous set.' : 'added.'));
                if ($parsed['errors']) {
                    $more = count($parsed['errors']) > 8 ? ' (and ' . (count($parsed['errors']) - 8) . ' more)' : '';
                    flash('warning', count($parsed['errors']) . ' line(s) were skipped: ' . implode(' ', array_slice($parsed['errors'], 0, 8)) . $more);
                }
                break;

            case 'delete_question':
                $tab = 'questions';
                if ($startedCount() > 0) {
                    throw new RuntimeException('Candidates have started this exam, so questions cannot be deleted. Edit the question instead, or mark its answer BONUS.');
                }
                $pdo->prepare('DELETE FROM questions WHERE id = ? AND exam_id = ?')->execute([input_int('question'), $id]);
                audit('question_deleted', "Exam #$id, question #" . input_int('question'));
                flash('success', 'Question deleted.');
                break;

            case 'regrade':
                $n = ExamService::regradeExam($id);
                audit('exam_regraded', "Exam #$id: $n attempt(s)");
                flash('success', "Scores recalculated for $n submitted attempt(s).");
                break;

            case 'assign':
                $tab = 'candidates';
                $how = (string)input('how');
                $ids = [];
                if ($how === 'list') {
                    $regs = array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)input('reg_nos'))));
                    if (!$regs) {
                        throw new RuntimeException('Paste at least one registration number.');
                    }
                    $in = implode(',', array_fill(0, count($regs), '?'));
                    $s = $pdo->prepare("SELECT id, reg_no FROM candidates WHERE reg_no IN ($in)");
                    $s->execute(array_values($regs));
                    $found = $s->fetchAll();
                    $ids = array_column($found, 'id');
                    $missing = array_diff(array_map('strtoupper', $regs), array_map('strtoupper', array_column($found, 'reg_no')));
                    if ($missing) {
                        flash('warning', count($missing) . ' registration number(s) were not found: ' . implode(', ', array_slice($missing, 0, 15)) . (count($missing) > 15 ? '…' : ''));
                    }
                } else {
                    $where = [];
                    $args = [];
                    foreach (['program', 'department', 'level', 'semester'] as $f) {
                        if (input($f) !== '') {
                            $where[] = "$f = ?";
                            $args[] = input($f);
                        }
                    }
                    if (!$where && !input('all')) {
                        throw new RuntimeException('Choose at least one group, or tick "every candidate".');
                    }
                    $s = $pdo->prepare('SELECT id FROM candidates' . ($where ? ' WHERE ' . implode(' AND ', $where) : ''));
                    $s->execute($args);
                    $ids = $s->fetchAll(PDO::FETCH_COLUMN);
                }
                $n = ExamService::assign($id, $ids);
                audit('candidates_assigned', "Exam #$id: $n new");
                flash('success', "$n candidate(s) assigned." . (count($ids) > $n ? ' ' . (count($ids) - $n) . ' already had this exam.' : ''));
                break;

            case 'unassign':
                $tab = 'candidates';
                $sel = array_map('intval', (array)($_POST['attempts'] ?? []));
                if ($sel) {
                    $in = implode(',', array_fill(0, count($sel), '?'));
                    $s = $pdo->prepare("DELETE FROM attempts WHERE exam_id = ? AND status = 'assigned' AND id IN ($in)");
                    $s->execute(array_merge([$id], $sel));
                    audit('candidates_unassigned', "Exam #$id: " . $s->rowCount());
                    flash('success', $s->rowCount() . ' candidate(s) removed. Candidates who had started were kept.');
                }
                break;

            case 'delete_exam':
                $s = $pdo->prepare("SELECT COUNT(*) FROM attempts WHERE exam_id = ? AND status = 'submitted'");
                $s->execute([$id]);
                if ((int)$s->fetchColumn() > 0 && input('confirm_title') !== $exam['title']) {
                    throw new RuntimeException('This exam has results. To delete it, type its exact title in the box.');
                }
                $pdo->prepare('DELETE FROM exams WHERE id = ?')->execute([$id]);
                audit('exam_deleted', "Exam #$id: " . $exam['title']);
                flash('success', 'Exam deleted.');
                redirect('admin/exams.php');
        }
    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('error', $e->getMessage());
    }
    redirect('admin/exam.php', ['id' => $id, 'tab' => $tab]);
}

// ---------------------------------------------------------------- data
$counts = $pdo->prepare("SELECT COUNT(*) total, SUM(status = 'assigned') waiting, SUM(status = 'in_progress') writing, SUM(status = 'submitted') done,
                                AVG(CASE WHEN status = 'submitted' THEN score_percent END) avg_score,
                                SUM(status = 'submitted' AND score_percent >= ?) passed
                         FROM attempts WHERE exam_id = ?");
$counts->execute([$exam['pass_mark'], $id]);
$counts = $counts->fetch();
$qCount = ExamService::questionCount($id);
$canManage = admin_can('manage');

$sitCrumb = $exam['sitting_id'] ? ExamService::sitting((int)$exam['sitting_id']) : null;
admin_start($exam['title'], 'exams', $sitCrumb ? ['Sittings' => url('admin/sittings.php'), $sitCrumb['title'] => url('admin/sitting.php', ['id' => $sitCrumb['id']])] : ['Papers' => url('admin/exams.php')]);
$actions = '';
if ($canManage) {
    $actions .= '<a class="btn btn-light" href="' . e(url('admin/exam_edit.php', ['id' => $id])) . '">' . icon('settings') . 'Settings</a>';
}
if (admin_can('publish')) {
    // Making a paper available is always a deliberate act by the Exam Office or ICT.
    if ($exam['status'] === 'active') {
        $actions .= '<button class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#closeModal">' . icon('lock') . 'Close paper</button>';
    } else {
        $actions .= '<form method="post" class="d-inline">' . csrf_field() . '<input type="hidden" name="action" value="status"><input type="hidden" name="status" value="active">'
            . '<button class="btn btn-success" data-confirm="Make this paper available? Every candidate assigned to it (' . (int)$counts['waiting'] . ' not started) can start it straight away.">' . icon('play') . ($exam['status'] === 'closed' ? 'Make available again' : 'Make available') . '</button></form>';
    }
}
page_head($exam['title'], exam_chip($exam['status']) . ' &nbsp;' . e($exam['code'] ?: '') . ' · ' . (int)$exam['duration_minutes'] . ' minutes' . ($exam['access_code'] ? ' · access code set' : ''), $actions, $sitCrumb ? 'Paper ' . (int)$exam['sitting_position'] . ' · ' . $sitCrumb['title'] : 'Paper');
?>
<ul class="nav nav-tabs mb-4">
  <?php foreach (array_filter(['overview' => 'Overview', 'questions' => $canKey ? "Questions ($qCount)" : null, 'candidates' => 'Candidates (' . (int)$counts['total'] . ')']) as $k => $label): ?>
    <li class="nav-item"><a class="nav-link<?= $tab === $k ? ' active' : '' ?>" href="<?= e(url('admin/exam.php', ['id' => $id, 'tab' => $k])) ?>"><?= e($label) ?></a></li>
  <?php endforeach; ?>
</ul>

<?php if ($tab === 'overview'): ?>
  <div class="row g-3 mb-4">
    <?php foreach ([
        ['Assigned', (int)$counts['total'], ''],
        ['Not started', (int)$counts['waiting'], ''],
        ['Writing now', (int)$counts['writing'], ''],
        ['Submitted', (int)$counts['done'], ''],
        admin_can('results') ? ['Average score', $counts['avg_score'] !== null ? number_format((float)$counts['avg_score'], 1) . '%' : '—', ''] : ['Average score', 'Restricted', 'Exam Office only'],
        admin_can('results') ? ['Passed', (int)$counts['done'] ? (int)$counts['passed'] . ' (' . round((int)$counts['passed'] * 100 / (int)$counts['done']) . '%)' : '—', 'Pass mark ' . (float)$exam['pass_mark'] . '%'] : ['Passed', 'Restricted', 'Exam Office only'],
    ] as [$l, $v, $h]): ?>
      <div class="col-6 col-md-4 col-xl-2"><div class="card stat h-100"><div class="label"><?= e($l) ?></div><div class="value" style="font-size:1.4rem"><?= e((string)$v) ?></div><?php if ($h): ?><div class="hint"><?= e($h) ?></div><?php endif; ?></div></div>
    <?php endforeach; ?>
  </div>

  <div class="row g-4">
    <div class="col-lg-7">
      <div class="card h-100"><div class="card-header">Checklist</div><div class="card-body">
        <?php $steps = [
            [$qCount > 0, "Questions loaded ($qCount)", $canKey ? url('admin/exam.php', ['id' => $id, 'tab' => 'questions']) : null],
            [(int)$counts['total'] > 0, 'Candidates assigned (' . (int)$counts['total'] . ')', url('admin/exam.php', ['id' => $id, 'tab' => 'candidates'])],
            [$exam['status'] === 'active', 'Exam open to candidates', null],
        ]; ?>
        <ul class="list-unstyled mb-0">
          <?php foreach ($steps as [$ok, $label, $href]): ?>
            <li class="d-flex align-items-center gap-2 mb-2">
              <span class="d-grid" style="width:22px;height:22px;border-radius:50%;place-items:center;<?= $ok ? 'background:var(--ok-50);color:var(--ok)' : 'background:#eef0f4;color:var(--ink-3)' ?>"><?= icon($ok ? 'check' : 'x') ?></span>
              <?= $href ? '<a href="' . e($href) . '">' . e($label) . '</a>' : e($label) ?>
            </li>
          <?php endforeach; ?>
        </ul>
        <hr>
        <dl class="row small mb-0">
          <dt class="col-sm-5">Opens</dt><dd class="col-sm-7"><?= $exam['starts_at'] ? e(format_datetime($exam['starts_at'])) : 'Any time while open' ?></dd>
          <dt class="col-sm-5">Closes</dt><dd class="col-sm-7"><?= $exam['ends_at'] ? e(format_datetime($exam['ends_at'])) : 'When you close it' ?></dd>
          <dt class="col-sm-5">Questions per candidate</dt><dd class="col-sm-7"><?= (int)$exam['question_limit'] > 0 ? (int)$exam['question_limit'] . ' drawn at random' : 'All' ?></dd>
          <dt class="col-sm-5">Order</dt><dd class="col-sm-7"><?= (int)$exam['shuffle_questions'] ? 'Questions shuffled' : 'Questions in bank order' ?><?= (int)$exam['shuffle_options'] ? ', options shuffled' : '' ?></dd>
          <dt class="col-sm-5">Proctoring</dt><dd class="col-sm-7"><?= e(proctoring_summary($exam)) ?></dd>
          <dt class="col-sm-5">Clock</dt><dd class="col-sm-7"><?= (int)$exam['pause_offline'] ? 'Stops while a computer is off, resumes where it stopped' : 'Runs continuously from the start' ?></dd>
        </dl>
      </div></div>
    </div>
    <div class="col-lg-5">
      <?= release_card($exam, 'admin/exam.php?id=' . $id) ?>
      <div class="card mb-4"><div class="card-header">Quick links</div><div class="card-body d-grid gap-2">
        <a class="btn btn-light justify-content-start" href="<?= e(url('admin/monitor.php', ['exam' => $id])) ?>"><?= icon('monitor') ?>Live monitor</a>
        <?php if (admin_can('publish') && (int)$counts['writing'] > 0): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="finish"><button class="btn btn-light w-100 justify-content-start" data-confirm="Submit the <?= (int)$counts['writing'] ?> unfinished paper(s) now, with the answers chosen so far?"><?= icon('check') ?>Submit all unfinished (<?= (int)$counts['writing'] ?>)</button></form>
        <?php endif; ?>
        <?php if (admin_can('results')): ?><a class="btn btn-light justify-content-start" href="<?= e(url('admin/results.php', ['exam' => $id])) ?>"><?= icon('results') ?>Results and analysis</a><?php endif; ?>
        <?php if ($canManage): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="regrade"><button class="btn btn-light w-100 justify-content-start" data-confirm="Recalculate every submitted score using the current answer key?"><?= icon('refresh') ?>Recalculate scores</button></form>
        <?php endif; ?>
      </div></div>
      <?php if ($canManage): ?>
      <div class="card border-danger-subtle"><div class="card-header text-danger">Delete paper</div><div class="card-body">
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="action" value="delete_exam">
          <p class="small text-muted">Deletes the exam, its questions and every candidate's attempt and score. This cannot be undone.</p>
          <?php if ((int)$counts['done'] > 0): ?><input class="form-control form-control-sm mb-2" name="confirm_title" placeholder="Type the exam title to confirm"><?php endif; ?>
          <button class="btn btn-outline-danger btn-sm" data-confirm="Delete this paper and all its results?"><?= icon('trash') ?>Delete paper</button>
        </form>
      </div></div>
      <?php endif; ?>
    </div>
  </div>

<?php elseif ($tab === 'questions'):
    $all = $pdo->prepare('SELECT * FROM questions WHERE exam_id = ? ORDER BY position, id');
    $all->execute([$id]);
    $all = $all->fetchAll();
    $started = $startedCount();
    // Numbers follow the bank's order, whatever the filter.
    foreach ($all as $i => &$row) {
        $row['n'] = $i + 1;
    }
    unset($row);
    $keys = array_fill_keys(['A', 'B', 'C', 'D', 'E', 'BONUS'], 0);
    $withPic = 0;
    $missingPic = 0;
    foreach ($all as $row) {
        $keys[$row['correct']] = ($keys[$row['correct']] ?? 0) + 1;
        $withPic += $row['image'] ? 1 : 0;
        $missingPic += !$row['image'] && $row['image_ref'] ? 1 : 0;
    }
    $fq = trim((string)input('qs'));
    $fkey = (string)input('key');
    $fpic = (string)input('pic');
    $questions = array_values(array_filter($all, function ($row) use ($fq, $fkey, $fpic) {
        if ($fq !== '' && mb_stripos($row['body'] . ' ' . implode(' ', array_filter([$row['option_a'], $row['option_b'], $row['option_c'], $row['option_d'], $row['option_e']])), $fq) === false && (string)$row['n'] !== $fq) {
            return false;
        }
        if ($fkey !== '' && $row['correct'] !== $fkey) {
            return false;
        }
        if ($fpic === 'yes' && !$row['image']) {
            return false;
        }
        if ($fpic === 'missing' && ($row['image'] || !$row['image_ref'])) {
            return false;
        }
        return true;
    }));
    $per = in_array(input_int('per'), [10, 25, 50, 100], true) ? input_int('per') : 25;
    $pages = max(1, (int)ceil(count($questions) / $per));
    $page = min($pages, max(1, input_int('page', 1)));
    $shown = array_slice($questions, ($page - 1) * $per, $per);
    $link = function (array $over) use ($id, $fq, $fkey, $fpic, $per, $page) {
        return url('admin/exam.php', array_filter(array_merge(['id' => $id, 'tab' => 'questions', 'qs' => $fq, 'key' => $fkey, 'pic' => $fpic, 'per' => $per, 'page' => $page], $over), function ($v) { return $v !== '' && $v !== null; }));
    };
    $total = count($all);
    $maxKey = max(1, max($keys));
    ?>
  <div class="row g-3 mb-4">
    <div class="col-lg-7">
      <div class="card h-100"><div class="card-body">
        <div class="d-flex flex-wrap gap-4 mb-3">
          <div><div class="small text-muted">Questions in bank</div><div class="h2 mb-0 tabular"><?= $total ?></div></div>
          <div><div class="small text-muted">Each candidate gets</div><div class="h2 mb-0 tabular"><?= (int)$exam['question_limit'] > 0 ? min((int)$exam['question_limit'], $total) : $total ?></div></div>
          <div><div class="small text-muted">With pictures</div><div class="h2 mb-0 tabular"><?= $withPic ?></div><?php if ($missingPic): ?><div class="small text-danger fw-semibold"><?= $missingPic ?> picture(s) still to upload</div><?php endif; ?></div>
          <div><div class="small text-muted">Bonus</div><div class="h2 mb-0 tabular"><?= (int)$keys['BONUS'] ?></div></div>
        </div>
        <div class="small text-muted mb-1">Answer key balance <span class="text-muted">· a good paper spreads its answers across the letters</span></div>
        <div class="key-bars">
          <?php foreach (['A', 'B', 'C', 'D', 'E'] as $l): ?>
            <a class="key-bar<?= $fkey === $l ? ' on' : '' ?>" href="<?= e($link(['key' => $fkey === $l ? '' : $l, 'page' => 1])) ?>" title="<?= (int)$keys[$l] ?> question(s) with answer <?= $l ?>">
              <span class="bar"><span style="height:<?= round($keys[$l] * 100 / $maxKey) ?>%"></span></span><span class="l"><?= $l ?></span><span class="n tabular"><?= (int)$keys[$l] ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      </div></div>
    </div>
    <?php if ($canManage): ?>
    <div class="col-lg-5">
      <div class="card h-100"><div class="card-body">
        <form method="post" enctype="multipart/form-data" class="mb-3">
          <?= csrf_field() ?><input type="hidden" name="action" value="upload">
          <label class="form-label" for="pasted"><?= icon('upload') ?> Paste the paper from Word <span class="text-muted fw-normal">(questions, then the marking scheme)</span></label>
          <textarea class="form-control mb-2 font-monospace small" id="pasted" name="pasted" rows="6" placeholder="1. The first modern nurse to define nursing is&#10;(a) Florence Nightingale&#10;(b) Virginia Henderson&#10;(c) Mary Breckinridge&#10;(d) Mary Mahoney&#10;2. ...&#10;&#10;Marking scheme&#10;1. B&#10;2. C"></textarea>
          <label class="form-label small text-muted mb-1" for="file">or choose a file (.txt or .csv)</label>
          <input class="form-control mb-2" type="file" id="file" name="file" accept=".txt,.csv">
          <div class="input-group">
            <select class="form-select" name="mode" aria-label="What to do">
              <option value="append">Add to the questions already in the bank</option>
              <option value="replace"<?= $started ? ' disabled' : '' ?>>Replace every question<?= $started ? ' (candidates have started)' : '' ?></option>
            </select>
            <button class="btn btn-primary">Upload</button>
          </div>
        </form>
        <form method="post" enctype="multipart/form-data">
          <?= csrf_field() ?><input type="hidden" name="action" value="images">
          <label class="form-label" for="images"><?= icon('image') ?> Upload pictures <span class="text-muted fw-normal">(select many at once)</span></label>
          <div class="input-group"><input class="form-control" type="file" id="images" name="images[]" accept="image/jpeg,image/png,image/webp,image/gif" multiple required><button class="btn btn-light">Attach</button></div>
        </form>
        <details class="mt-3 small">
          <summary class="text-primary" style="cursor:pointer">File formats and pictures</summary>
          <div class="mt-2">
            <p class="mb-1"><strong>A paper typed in Word</strong>: in Word press Ctrl+A, Ctrl+C, then paste into the box. Questions are numbered (1. 2. 3.), options are (a) (b) (c) (d) or A. B. C. D., and the answers follow a line that says <em>Marking scheme</em> or <em>Answers</em> (1. B, 2. C …). The title at the top is ignored. The same text saved as a .txt file works too.</p>
            <p class="mb-1"><strong>Text (.txt)</strong>, one question per line, as in the old system:</p>
            <pre class="bg-light p-2 rounded mb-2">The length of the ureter measures:|{'10-15cm'_'15-20cm'_'20-24cm'_'25-30cm'}|{D}</pre>
            <p class="mb-1"><strong>CSV</strong> with a header row (Excel: “CSV UTF-8”):</p>
            <pre class="bg-light p-2 rounded mb-2">question,option_a,option_b,option_c,option_d,option_e,answer,image</pre>
            <p class="mb-1"><strong>Pictures:</strong> name the picture in the question, e.g. <code>Identify the part labelled X [img:heart.jpg]</code> (or in the CSV <code>image</code> column), then upload <code>heart.jpg</code> here. A picture called <code>12.jpg</code> goes to question 12.</p>
            <p class="mb-0">Answers are A to E. <code>BONUS</code> gives every candidate the mark.</p>
          </div>
        </details>
      </div></div>
    </div>
    <?php endif; ?>
  </div>

  <form class="filters no-print" method="get">
    <input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="tab" value="questions">
    <div class="row g-2 align-items-end">
      <div class="col-md-5"><label class="form-label" for="qs">Search the bank</label><div class="search"><?= icon('search') ?><input class="form-control form-control-sm" id="qs" name="qs" value="<?= e($fq) ?>" placeholder="Words in the question or options, or a question number"></div></div>
      <div class="col-6 col-md-2"><label class="form-label" for="key">Answer</label><select class="form-select form-select-sm" id="key" name="key"><option value="">Any</option><?php foreach (['A', 'B', 'C', 'D', 'E', 'BONUS'] as $l): ?><option<?= $fkey === $l ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
      <div class="col-6 col-md-2"><label class="form-label" for="pic">Pictures</label><select class="form-select form-select-sm" id="pic" name="pic"><option value="">All questions</option><option value="yes"<?= $fpic === 'yes' ? ' selected' : '' ?>>With a picture</option><option value="missing"<?= $fpic === 'missing' ? ' selected' : '' ?>>Picture missing</option></select></div>
      <div class="col-6 col-md-1"><label class="form-label" for="per">Show</label><select class="form-select form-select-sm" id="per" name="per"><?php foreach ([10, 25, 50, 100] as $n): ?><option<?= $per === $n ? ' selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select></div>
      <div class="col-6 col-md-2 d-flex gap-2"><button class="btn btn-primary btn-sm flex-grow-1"><?= icon('filter') ?>Apply</button><?php if ($fq !== '' || $fkey !== '' || $fpic !== ''): ?><a class="btn btn-light btn-sm" href="<?= e(url('admin/exam.php', ['id' => $id, 'tab' => 'questions'])) ?>">Clear</a><?php endif; ?></div>
    </div>
  </form>

  <div class="card">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span><?= count($questions) === $total ? $total . ' question(s)' : count($questions) . ' of ' . $total . ' question(s) match' ?><?= $pages > 1 ? ' · page ' . $page . ' of ' . $pages : '' ?></span>
      <span class="d-flex gap-2">
        <?php if ($canManage && $all): ?><a class="btn btn-light btn-sm" href="<?= e(url('admin/exam.php', ['id' => $id, 'export' => 'questions'])) ?>"><?= icon('download') ?>Download CSV</a><?php endif; ?>
        <button class="btn btn-light btn-sm" type="button" onclick="window.print()"><?= icon('printer') ?>Print</button>
      </span>
    </div>
    <?php if (!$shown): ?>
      <div class="empty"><?= icon('exam') ?><div class="title"><?= $all ? 'No question matches' : 'No questions yet' ?></div><div><?= $all ? 'Change the search or filters.' : 'Upload a question file above.' ?></div></div>
    <?php else: ?>
      <div class="qbank">
      <?php foreach ($shown as $q): $pic = question_image_url($q); ?>
        <article class="qb-item">
          <div class="qb-num"><?= (int)$q['n'] ?></div>
          <div class="qb-main">
            <div class="qb-text"><?= e($q['body']) ?></div>
            <?php if ($pic): ?><a href="<?= e($pic) ?>" target="_blank" rel="noopener"><img class="qb-pic" src="<?= e($pic) ?>" alt="Picture for question <?= (int)$q['n'] ?>" loading="lazy"></a>
            <?php elseif ($q['image_ref']): ?><div class="qb-missing"><?= icon('image') ?>Picture <code><?= e($q['image_ref']) ?></code> not uploaded yet</div><?php endif; ?>
            <div class="qb-opts">
            <?php foreach (ExamService::LETTERS as $l): $o = $q['option_' . strtolower($l)]; if ($o === null || $o === '') continue; $ok = $q['correct'] === $l; ?>
              <div class="qb-opt<?= $ok ? ' ok' : '' ?>"><span class="l"><?= $ok ? icon('check') : $l ?></span><span><?= e($o) ?></span></div>
            <?php endforeach; ?>
            </div>
          </div>
          <div class="qb-side">
            <span class="chip <?= $q['correct'] === 'BONUS' ? 'chip-info' : 'chip-ok' ?>"><?= $q['correct'] === 'BONUS' ? 'Bonus' : 'Answer ' . e($q['correct']) ?></span>
            <?php if ($canManage): ?>
              <a class="btn btn-light btn-sm" href="<?= e(url('admin/question_edit.php', ['id' => $q['id']])) ?>"><?= icon('edit') ?>Edit</a>
              <?php if (!$started): ?>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete_question"><input type="hidden" name="question" value="<?= (int)$q['id'] ?>"><button class="btn btn-light btn-sm text-danger" data-confirm="Delete question <?= (int)$q['n'] ?>?"><?= icon('trash') ?>Delete</button></form>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>
      </div>
      <?php if ($pages > 1): ?>
      <div class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2 no-print">
        <span class="small text-muted">Questions <?= ($page - 1) * $per + 1 ?>–<?= ($page - 1) * $per + count($shown) ?> of <?= count($questions) ?></span>
        <nav class="qb-pages">
          <a class="btn btn-light btn-sm<?= $page <= 1 ? ' disabled' : '' ?>" href="<?= e($link(['page' => $page - 1])) ?>"><?= icon('left') ?>Previous</a>
          <?php for ($pg = 1; $pg <= $pages; $pg++):
              if ($pages > 9 && $pg !== 1 && $pg !== $pages && abs($pg - $page) > 2) { if ($pg === 2 || $pg === $pages - 1) echo '<span class="px-1 text-muted">…</span>'; continue; } ?>
            <a class="btn btn-sm <?= $pg === $page ? 'btn-primary' : 'btn-light' ?>" href="<?= e($link(['page' => $pg])) ?>"><?= $pg ?></a>
          <?php endfor; ?>
          <a class="btn btn-light btn-sm<?= $page >= $pages ? ' disabled' : '' ?>" href="<?= e($link(['page' => $page + 1])) ?>">Next<?= icon('right') ?></a>
        </nav>
      </div>
      <?php endif; ?>
    <?php endif; ?>
  </div>

<?php else: // candidates
    $s = $pdo->prepare('SELECT a.*, c.full_name, c.reg_no, c.program, c.level FROM attempts a JOIN candidates c ON c.id = a.candidate_id WHERE a.exam_id = ? ORDER BY c.full_name');
    $s->execute([$id]);
    $rows = $s->fetchAll();
    $groups = [];
    foreach (['program', 'department', 'level', 'semester'] as $f) {
        $groups[$f] = $pdo->query("SELECT DISTINCT $f FROM candidates WHERE $f IS NOT NULL AND $f <> '' ORDER BY $f")->fetchAll(PDO::FETCH_COLUMN);
    }
    ?>
  <?php if ($canManage): ?>
  <div class="row g-4 mb-4">
    <div class="col-lg-6"><div class="card h-100"><div class="card-header">Assign by group</div><div class="card-body">
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="assign"><input type="hidden" name="how" value="group">
        <div class="row g-2 mb-2">
          <?php foreach ($groups as $f => $vals): ?>
            <div class="col-sm-6"><label class="form-label small" for="g-<?= $f ?>"><?= e(ucfirst($f)) ?></label>
              <select class="form-select form-select-sm" id="g-<?= $f ?>" name="<?= $f ?>"><option value="">Any</option><?php foreach ($vals as $v): ?><option><?= e($v) ?></option><?php endforeach; ?></select>
            </div>
          <?php endforeach; ?>
        </div>
        <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="all" value="1" id="all"><label class="form-check-label small" for="all">Every candidate (when no group is chosen)</label></div>
        <button class="btn btn-primary btn-sm"><?= icon('plus') ?>Assign</button>
      </form>
    </div></div></div>
    <div class="col-lg-6"><div class="card h-100"><div class="card-header">Assign by registration number</div><div class="card-body">
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="assign"><input type="hidden" name="how" value="list">
        <textarea class="form-control form-control-sm mb-2" name="reg_nos" rows="4" placeholder="Paste registration numbers, one per line or separated by commas"></textarea>
        <button class="btn btn-primary btn-sm"><?= icon('plus') ?>Assign</button>
        <span class="small text-muted ms-2">Candidates must exist first: <a href="<?= e(url('admin/candidates.php')) ?>">add or import them</a>.</span>
      </form>
    </div></div></div>
  </div>
  <?php endif; ?>

  <form method="post" class="card">
    <?= csrf_field() ?><input type="hidden" name="action" value="unassign">
    <div class="card-header d-flex justify-content-between align-items-center">
      <span><?= count($rows) ?> assigned candidate(s)</span>
      <?php if ($canManage && $rows): ?><button class="btn btn-light btn-sm" data-confirm="Remove the selected candidates from this exam? Only candidates who have not started are removed."><?= icon('x') ?>Remove selected</button><?php endif; ?>
    </div>
    <?php if (!$rows): ?>
      <div class="empty"><?= icon('users') ?><div>No candidates are assigned yet.</div></div>
    <?php else: ?>
    <div class="table-responsive"><table class="table table-hover">
      <thead><tr><?php if ($canManage): ?><th style="width:32px"><input class="form-check-input" type="checkbox" onclick="document.querySelectorAll('.pick').forEach(c => c.checked = this.checked)" aria-label="Select all"></th><?php endif; ?><th>Candidate</th><th>Programme</th><th>Status</th><th class="text-end">Score</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <?php if ($canManage): ?><td><?php if ($r['status'] === 'assigned'): ?><input class="form-check-input pick" type="checkbox" name="attempts[]" value="<?= (int)$r['id'] ?>" aria-label="Select"><?php endif; ?></td><?php endif; ?>
          <td><?= e($r['full_name']) ?><div class="small text-muted"><?= e($r['reg_no']) ?></div></td>
          <td class="small"><?= e($r['program']) ?><div class="text-muted"><?= e($r['level']) ?></div></td>
          <td><?= attempt_chip($r) ?></td>
          <td class="text-end tabular"><?= staff_score($r['score_percent']) ?></td>
          <td class="text-end"><?php if ($r['status'] !== 'assigned'): ?><a class="btn btn-light btn-sm" href="<?= e(url('admin/attempt.php', ['id' => $r['id']])) ?>">View</a><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </form>
<?php endif; ?>
<?php if (admin_can('publish') && $exam['status'] === 'active'): ?>
<div class="modal fade" id="closeModal" tabindex="-1" aria-labelledby="closeTitle" aria-hidden="true"><div class="modal-dialog"><form method="post" class="modal-content">
  <?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="status" value="closed">
  <div class="modal-header"><h2 class="modal-title h3" id="closeTitle">Close this paper</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body">
    <p>Candidates who have not started will no longer be able to start.</p>
    <?php if ((int)$counts['writing'] > 0): ?>
      <div class="form-check p-3 rounded border bg-light">
        <input class="form-check-input ms-0 me-2" type="checkbox" name="finish" value="1" id="finish" checked>
        <label class="form-check-label" for="finish"><strong>Also submit the <?= (int)$counts['writing'] ?> candidate(s) still writing</strong>, with the answers they have chosen. Leave unticked to let them finish their time.</label>
      </div>
    <?php else: ?><p class="small text-muted mb-0">Nobody is writing this paper now.</p><?php endif; ?>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-danger"><?= icon('lock') ?>Close paper</button></div>
</form></div></div>
<?php endif; ?>
<?php admin_end(); ?>
