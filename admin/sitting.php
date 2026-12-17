<?php
/** One sitting: its papers, its candidates and combined results. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('view');
$pdo = db();

$id = input_int('id');
$sitting = ExamService::sitting($id);
if (!$sitting) {
    flash('error', 'Sitting not found.');
    redirect('admin/sittings.php');
}
$tab = in_array(input('tab'), ['papers', 'candidates', 'results'], true) ? (string)input('tab') : 'papers';
$seeResults = admin_can('results');
if ($tab === 'results' && !$seeResults) {
    $tab = 'papers'; // combined results are for the Exam Office and ICT only
}

/** Candidates already in the sitting (any paper). */
$sittingCandidateIds = function () use ($pdo, $id): array {
    $s = $pdo->prepare('SELECT DISTINCT a.candidate_id FROM attempts a JOIN exams e ON e.id = a.exam_id WHERE e.sitting_id = ?');
    $s->execute([$id]);
    return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
};
$renumber = function () use ($pdo, $id): void {
    $pos = 0;
    $u = $pdo->prepare('UPDATE exams SET sitting_position = ? WHERE id = ?');
    foreach (ExamService::sittingExams($id) as $p) {
        $u->execute([++$pos, $p['id']]);
    }
};

// ---------------------------------------------------------------- actions
if (is_post()) {
    verify_csrf();
    $action = (string)input('action');
    require_admin(in_array($action, ['release_all', 'withhold_all'], true) ? 'release' : (in_array($action, ['status_all', 'finish_all'], true) ? 'publish' : 'manage'));
    try {
        switch ($action) {
            case 'finish_all':
                $n = ExamService::submitUnfinished(array_column(ExamService::sittingExams($id), 'id'));
                flash($n ? 'success' : 'info', $n ? "$n unfinished paper(s) submitted with the answers chosen so far." : 'Nobody is writing any paper of this sitting.');
                break;

            case 'release_all':
            case 'withhold_all':
                foreach (ExamService::sittingExams($id) as $p) {
                    ExamService::releaseResults((int)$p['id'], $action === 'release_all');
                }
                flash('success', $action === 'release_all' ? 'Results of every paper in this sitting are now visible to students.' : 'Results are hidden for every paper in this sitting.');
                $tab = 'results';
                break;

            case 'update':
                $date = (string)input('scheduled_for');
                if ((string)input('title') === '') {
                    throw new RuntimeException('The title cannot be empty.');
                }
                $pdo->prepare('UPDATE sittings SET title = ?, description = ?, sequential = ?, scheduled_for = ? WHERE id = ?')
                    ->execute([(string)input('title'), (string)input('description') ?: null, input('sequential') ? 1 : 0, $date !== '' && strtotime($date) ? date('Y-m-d', strtotime($date)) : null, $id]);
                audit('sitting_updated', "Sitting #$id");
                flash('success', 'Sitting details saved.');
                break;

            case 'add_papers':
                $ids = array_map('intval', (array)($_POST['papers'] ?? []));
                if (!$ids) {
                    throw new RuntimeException('Tick at least one paper to add.');
                }
                $pos = count(ExamService::sittingExams($id));
                $u = $pdo->prepare('UPDATE exams SET sitting_id = ?, sitting_position = ? WHERE id = ? AND sitting_id IS NULL');
                foreach ($ids as $eid) {
                    $u->execute([$id, ++$pos, $eid]);
                }
                // Candidates already in the sitting get the new papers too.
                $cands = $sittingCandidateIds();
                foreach ($ids as $eid) {
                    ExamService::assign($eid, $cands);
                }
                audit('sitting_papers_added', "Sitting #$id: " . count($ids));
                flash('success', count($ids) . ' paper(s) added.' . ($cands ? ' The ' . count($cands) . ' candidate(s) already in this sitting were assigned them.' : ''));
                break;

            case 'move':
                $papers = ExamService::sittingExams($id);
                $ids = array_map('intval', array_column($papers, 'id'));
                $i = array_search(input_int('exam'), $ids, true);
                $j = input('dir') === 'up' ? $i - 1 : $i + 1;
                if ($i !== false && isset($ids[$j])) {
                    [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
                    $u = $pdo->prepare('UPDATE exams SET sitting_position = ? WHERE id = ?');
                    foreach ($ids as $k => $eid) {
                        $u->execute([$k + 1, $eid]);
                    }
                }
                break;

            case 'remove_paper':
                $pdo->prepare('UPDATE exams SET sitting_id = NULL, sitting_position = 0 WHERE id = ? AND sitting_id = ?')->execute([input_int('exam'), $id]);
                $renumber();
                audit('sitting_paper_removed', "Sitting #$id, exam #" . input_int('exam'));
                flash('success', 'Paper removed from the sitting. It still exists under Papers, with its candidates and results.');
                break;

            case 'status_all':
                $st = input('status') === 'active' ? 'active' : 'closed';
                $n = 0;
                $skipped = [];
                foreach (ExamService::sittingExams($id) as $p) {
                    if ($st === 'active' && (int)$p['questions'] === 0) {
                        $skipped[] = $p['title'];
                        continue;
                    }
                    $pdo->prepare('UPDATE exams SET status = ? WHERE id = ?')->execute([$st, $p['id']]);
                    $n++;
                }
                audit('sitting_status', "Sitting #$id → $st ($n) by " . current_admin()['name']);
                $done = $st === 'closed' && input('finish') ? ExamService::submitUnfinished(array_column(ExamService::sittingExams($id), 'id')) : 0;
                flash('success', $st === 'active' ? "$n paper(s) made available to candidates." : "$n paper(s) closed to new starts." . ($done ? " $done unfinished paper(s) submitted." : ''));
                if ($skipped) {
                    flash('warning', 'Not opened because they have no questions: ' . implode(', ', $skipped));
                }
                break;

            case 'assign':
                $tab = 'candidates';
                if (!ExamService::sittingExams($id)) {
                    throw new RuntimeException('Add papers to the sitting before assigning candidates.');
                }
                if (input('how') === 'list') {
                    $regs = array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)input('reg_nos'))));
                    if (!$regs) {
                        throw new RuntimeException('Paste at least one registration number.');
                    }
                    $in = implode(',', array_fill(0, count($regs), '?'));
                    $s = $pdo->prepare("SELECT id, reg_no FROM candidates WHERE reg_no IN ($in)");
                    $s->execute(array_values($regs));
                    $found = $s->fetchAll();
                    $cids = array_column($found, 'id');
                    $missing = array_diff(array_map('strtoupper', $regs), array_map('strtoupper', array_column($found, 'reg_no')));
                    if ($missing) {
                        flash('warning', count($missing) . ' registration number(s) not found: ' . implode(', ', array_slice($missing, 0, 15)) . (count($missing) > 15 ? '…' : ''));
                    }
                } else {
                    $w = [];
                    $a = [];
                    foreach (['program', 'department', 'level', 'semester'] as $f) {
                        if (input($f) !== '') {
                            $w[] = "$f = ?";
                            $a[] = input($f);
                        }
                    }
                    if (!$w && !input('all')) {
                        throw new RuntimeException('Choose at least one group, or tick "every candidate".');
                    }
                    $s = $pdo->prepare('SELECT id FROM candidates' . ($w ? ' WHERE ' . implode(' AND ', $w) : ''));
                    $s->execute($a);
                    $cids = $s->fetchAll(PDO::FETCH_COLUMN);
                }
                $n = ExamService::assignSitting($id, $cids);
                audit('sitting_assigned', "Sitting #$id: $n candidate(s)");
                flash('success', "$n candidate(s) assigned every paper in this sitting." . (count($cids) > $n ? ' ' . (count($cids) - $n) . ' already had them.' : ''));
                break;

            case 'unassign':
                $tab = 'candidates';
                $cids = array_map('intval', (array)($_POST['cands'] ?? []));
                if ($cids) {
                    $in = implode(',', array_fill(0, count($cids), '?'));
                    $s = $pdo->prepare("DELETE a FROM attempts a JOIN exams e ON e.id = a.exam_id WHERE e.sitting_id = ? AND a.status = 'assigned' AND a.candidate_id IN ($in)");
                    $s->execute(array_merge([$id], $cids));
                    audit('sitting_unassigned', "Sitting #$id: " . $s->rowCount() . ' paper slot(s)');
                    flash('success', 'Removed ' . $s->rowCount() . ' unstarted paper(s). Papers already started or written were kept.');
                }
                break;

            case 'delete':
                $pdo->prepare('DELETE FROM sittings WHERE id = ?')->execute([$id]);
                audit('sitting_deleted', "Sitting #$id: " . $sitting['title']);
                flash('success', 'Sitting deleted. Its papers, candidates and results are kept under Papers.');
                redirect('admin/sittings.php');
        }
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('admin/sitting.php', ['id' => $id, 'tab' => $tab]);
}

// ---------------------------------------------------------------- data
$papers = ExamService::sittingExams($id);
$paperIds = array_map('intval', array_column($papers, 'id'));
$canManage = admin_can('manage');

// Candidate × paper grid, with filters.
$where = ['e.sitting_id = ?'];
$args = [$id];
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
$s = $pdo->prepare(
    'SELECT c.id AS cid, c.full_name, c.reg_no, c.program, c.department, c.level, a.id AS attempt_id, a.exam_id, a.status,
            a.score_percent, a.correct_count, a.total_count, a.submitted_at
     FROM attempts a JOIN exams e ON e.id = a.exam_id JOIN candidates c ON c.id = a.candidate_id
     WHERE ' . implode(' AND ', $where) . ' ORDER BY c.full_name'
);
$s->execute($args);
$passMarks = array_combine($paperIds, array_map('floatval', array_column($papers, 'pass_mark'))) ?: [];
$grid = [];
foreach ($s->fetchAll() as $r) {
    $cid = (int)$r['cid'];
    if (!isset($grid[$cid])) {
        $grid[$cid] = ['name' => $r['full_name'], 'reg_no' => $r['reg_no'], 'program' => $r['program'], 'department' => $r['department'], 'level' => $r['level'], 'papers' => []];
    }
    $grid[$cid]['papers'][(int)$r['exam_id']] = $r;
}
foreach ($grid as $cid => $g) {
    $scores = [];
    $done = 0;
    $passedAll = true;
    foreach ($g['papers'] as $eid => $a) {
        if ($a['status'] === 'submitted') {
            $done++;
            $scores[] = (float)$a['score_percent'];
            if ((float)$a['score_percent'] < ($passMarks[$eid] ?? 50)) {
                $passedAll = false;
            }
        }
    }
    $grid[$cid]['done'] = $done;
    $grid[$cid]['assigned'] = count($g['papers']);
    $grid[$cid]['started'] = count(array_filter($g['papers'], function ($a) { return $a['status'] !== 'assigned'; }));
    $grid[$cid]['average'] = $scores ? array_sum($scores) / count($scores) : null;
    $grid[$cid]['result'] = $done < count($g['papers']) ? 'incomplete' : ($passedAll ? 'pass' : 'fail');
}
// Status / result filters apply to the computed rows.
$status = (string)input('status');
if ($status !== '') {
    $grid = array_filter($grid, function ($g) use ($status) {
        if ($status === 'complete') return $g['done'] === $g['assigned'];
        if ($status === 'writing') return $g['started'] > $g['done'];
        if ($status === 'not_started') return $g['started'] === 0;
        return true;
    });
}
$result = (string)input('result');
if ($result !== '') {
    $grid = array_filter($grid, function ($g) use ($result) { return $g['result'] === $result; });
}

if ($tab === 'results') {
    uasort($grid, function ($a, $b) {
        return [$b['result'] !== 'incomplete', $b['average'] ?? -1] <=> [$a['result'] !== 'incomplete', $a['average'] ?? -1];
    });
    if (in_array(input('download'), ['csv', 'xlsx'], true)) {
        $xl = input('download') === 'xlsx';
        $head = ['Rank', 'Matric No.', 'Full name', 'Programme', 'Department', 'Level'];
        foreach ($papers as $p) {
            $head[] = $p['title'] . ' (%)';
        }
        array_push($head, 'Average (%)', 'Grade', 'Remark', 'Papers written', 'Overall result');
        $rows = [];
        $rank = 0;
        foreach ($grid as $g) {
            $row = [$g['result'] === 'incomplete' ? '' : ++$rank, $g['reg_no'], $g['name'], $g['program'], $g['department'], $g['level']];
            foreach ($paperIds as $eid) {
                $a = $g['papers'][$eid] ?? null;
                $row[] = !$a ? 'not assigned' : ($a['status'] === 'submitted' ? ($xl ? round((float)$a['score_percent'], 2) : number_format((float)$a['score_percent'], 2)) : ($a['status'] === 'in_progress' ? 'writing' : 'not written'));
            }
            $gr = grade_for($g['average']);
            array_push($row, $g['average'] !== null ? ($xl ? round($g['average'], 2) : number_format($g['average'], 2)) : '', $gr['letter'], $gr['remark'], $g['done'] . '/' . $g['assigned'], ucfirst($g['result']));
            $rows[] = $row;
        }
        if ($xl) {
            send_xlsx($sitting['title'] . ' combined results.xlsx', 'Combined results', $head, $rows, [
                setting('institution_name'),
                $sitting['title'] . ' · combined results',
                'Downloaded ' . date('j M Y, g:i a'),
            ]);
        }
        send_csv($sitting['title'] . ' combined results.csv', $head, $rows);
    }
}

$groupOpts = [];
foreach (['program', 'department', 'level', 'semester'] as $f) {
    $groupOpts[$f] = $pdo->query("SELECT DISTINCT $f FROM candidates WHERE $f IS NOT NULL AND $f <> '' ORDER BY $f")->fetchAll(PDO::FETCH_COLUMN);
}
$opt = function (array $vals) { return array_combine($vals, $vals) ?: []; };
$candidateTotal = count($sittingCandidateIds());

admin_start($sitting['title'], 'sittings', ['Sittings' => url('admin/sittings.php')]);
$open = count(array_filter($papers, function ($p) { return $p['status'] === 'active'; }));
$actions = '';
if (admin_can('publish') && $papers) {
    $writingNow = (int)db()->query('SELECT COUNT(*) FROM attempts a JOIN exams e ON e.id = a.exam_id WHERE e.sitting_id = ' . (int)$id . " AND a.status = 'in_progress'")->fetchColumn();
    $actions .= '<form method="post" class="d-inline">' . csrf_field() . '<input type="hidden" name="action" value="status_all">'
        . ($open === count($papers)
            ? '<input type="hidden" name="status" value="closed">' . ($writingNow ? '<input type="hidden" name="finish" value="1">' : '') . '<button class="btn btn-outline-danger" data-confirm="Close every paper in this sitting?' . ($writingNow ? ' The ' . $writingNow . ' candidate(s) still writing will be submitted with the answers they have chosen.' : '') . '">' . icon('lock') . 'Close all papers</button>'
            : '<input type="hidden" name="status" value="active"><button class="btn btn-success" data-confirm="Make every paper in this sitting available? Assigned candidates can start straight away.">' . icon('play') . 'Make all available</button>')
        . '</form>';
    if ($writingNow) {
        $actions .= '<form method="post" class="d-inline">' . csrf_field() . '<input type="hidden" name="action" value="finish_all"><button class="btn btn-light" data-confirm="Submit the ' . $writingNow . ' unfinished paper(s) now?">' . icon('check') . 'Submit unfinished (' . $writingNow . ')</button></form>';
    }
}
$actions .= '<a class="btn btn-light" href="' . e(url('admin/monitor.php', ['sitting' => $id])) . '">' . icon('monitor') . 'Monitor</a>';
$released = $papers && count(array_filter($papers, function ($p) { return (int)$p['show_result'] === 1; })) === count($papers);
if (admin_can('release') && $papers) {
    $actions .= '<form method="post" class="d-inline">' . csrf_field() . '<input type="hidden" name="tab" value="results">'
        . ($released
            ? '<input type="hidden" name="action" value="withhold_all"><button class="btn btn-light" data-confirm="Hide the results of every paper in this sitting from students?">' . icon('lock') . 'Hide results from students</button>'
            : '<input type="hidden" name="action" value="release_all"><button class="btn btn-success" data-confirm="Show the results of every paper in this sitting to its students?">' . icon('award') . 'Show results to students</button>')
        . '</form>';
}
page_head($sitting['title'],
    icon('calendar') . ' ' . ($sitting['scheduled_for'] ? e(date('l j F Y', strtotime($sitting['scheduled_for']))) : 'No date set')
    . ' <span class="text-muted">·</span> ' . count($papers) . ' paper(s) <span class="text-muted">·</span> ' . $candidateTotal . ' candidate(s)'
    . ' <span class="text-muted">·</span> ' . ((int)$sitting['sequential'] ? 'written in order' : 'any order'),
    $actions, 'Sitting');
?>
<ul class="nav nav-tabs mb-4">
  <?php foreach (array_filter(['papers' => 'Papers', 'candidates' => 'Candidates', 'results' => $seeResults ? 'Combined results' : null]) as $k => $label): ?>
    <li class="nav-item"><a class="nav-link<?= $tab === $k ? ' active' : '' ?>" href="<?= e(url('admin/sitting.php', ['id' => $id, 'tab' => $k])) ?>"><?= e($label) ?></a></li>
  <?php endforeach; ?>
</ul>

<?php if ($tab === 'papers'):
    $free = $pdo->query('SELECT id, title, code, status FROM exams WHERE sitting_id IS NULL ORDER BY created_at DESC')->fetchAll(); ?>
<div class="row g-4">
  <div class="col-lg-8">
    <div class="card">
      <div class="card-header d-flex justify-content-between align-items-center">Papers in this sitting
        <?php if ($canManage): ?><a class="btn btn-primary btn-sm" href="<?= e(url('admin/exam_edit.php', ['sitting' => $id])) ?>"><?= icon('plus') ?>New paper</a><?php endif; ?>
      </div>
      <?php if (!$papers): ?>
        <div class="empty"><?= icon('exam') ?><div class="title">No papers yet</div><div>Create a new paper here, or add existing ones on the right.</div></div>
      <?php endif; ?>
      <?php foreach ($papers as $i => $p): ?>
        <div class="paper-row">
          <span class="paper-num"><?= $i + 1 ?></span>
          <div class="flex-grow-1">
            <a class="row-link fw-semibold text-decoration-none" href="<?= e(url('admin/exam.php', ['id' => $p['id']])) ?>"><?= e($p['title']) ?></a>
            <div class="meta-list small mt-1"><?php if ($p['code']): ?><span><?= e($p['code']) ?></span><?php endif; ?><span><?= icon('exam') ?><?= (int)$p['questions'] ?> questions</span><span><?= icon('clock') ?><?= (int)$p['duration_minutes'] ?> min</span><span>Pass mark <?= e((string)(float)$p['pass_mark']) ?>%</span></div>
          </div>
          <?= exam_chip($p['status']) ?>
          <?php if ($canManage): ?>
          <form method="post" class="d-flex gap-1"><?= csrf_field() ?><input type="hidden" name="action" value="move"><input type="hidden" name="exam" value="<?= (int)$p['id'] ?>">
            <button class="btn btn-light btn-sm" name="dir" value="up" title="Move up" aria-label="Move up"<?= $i === 0 ? ' disabled' : '' ?>><?= icon('up') ?></button>
            <button class="btn btn-light btn-sm" name="dir" value="down" title="Move down" aria-label="Move down"<?= $i === count($papers) - 1 ? ' disabled' : '' ?>><?= icon('down') ?></button>
          </form>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="remove_paper"><input type="hidden" name="exam" value="<?= (int)$p['id'] ?>"><button class="btn btn-light btn-sm" title="Remove from sitting" aria-label="Remove from sitting" data-confirm="Remove this paper from the sitting? The paper and its results are kept."><?= icon('x') ?></button></form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="col-lg-4">
    <?php if ($canManage): ?>
    <form method="post" class="card mb-4"><?= csrf_field() ?><input type="hidden" name="action" value="add_papers">
      <div class="card-header">Add existing papers</div>
      <?php if (!$free): ?><div class="card-body small text-muted">Every paper already belongs to a sitting.</div><?php else: ?>
      <div style="max-height:280px;overflow:auto">
        <?php foreach ($free as $f): ?><label class="d-flex align-items-center gap-2 px-3 py-2 border-bottom small"><input class="form-check-input mt-0" type="checkbox" name="papers[]" value="<?= (int)$f['id'] ?>"><span class="flex-grow-1"><?= e($f['title']) ?></span></label><?php endforeach; ?>
      </div>
      <div class="card-body"><button class="btn btn-light btn-sm w-100"><?= icon('plus') ?>Add to sitting</button></div>
      <?php endif; ?>
    </form>
    <form method="post" class="card mb-4"><?= csrf_field() ?><input type="hidden" name="action" value="update">
      <div class="card-header">Details</div>
      <div class="card-body">
        <div class="mb-2"><label class="form-label" for="s-t">Title</label><input class="form-control form-control-sm" id="s-t" name="title" value="<?= e($sitting['title']) ?>" required></div>
        <div class="mb-2"><label class="form-label" for="s-d">Date</label><input class="form-control form-control-sm" type="date" id="s-d" name="scheduled_for" value="<?= e((string)$sitting['scheduled_for']) ?>"></div>
        <div class="mb-2"><label class="form-label" for="s-x">Note for candidates</label><textarea class="form-control form-control-sm" id="s-x" name="description" rows="2"><?= e($sitting['description']) ?></textarea></div>
        <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" role="switch" id="s-s" name="sequential" value="1"<?= (int)$sitting['sequential'] ? ' checked' : '' ?>><label class="form-check-label small" for="s-s">Papers must be written in order</label></div>
        <button class="btn btn-primary btn-sm">Save details</button>
      </div>
    </form>
    <form method="post" class="card border-danger-subtle"><?= csrf_field() ?><input type="hidden" name="action" value="delete">
      <div class="card-body small"><p class="text-muted mb-2">Deleting the sitting keeps its papers, candidates and results; it only removes the grouping.</p>
      <button class="btn btn-outline-danger btn-sm" data-confirm="Delete this sitting? Papers and results are kept."><?= icon('trash') ?>Delete sitting</button></div>
    </form>
    <?php endif; ?>
  </div>
</div>

<?php else: // candidates & results share the grid
    $filters = [
        'q'          => ['label' => 'Search', 'type' => 'search', 'placeholder' => 'Name or registration number', 'col' => 'col-12 col-md-3'],
        'program'    => ['label' => 'Programme', 'options' => $opt($groupOpts['program'])],
        'department' => ['label' => 'Department', 'options' => $opt($groupOpts['department'])],
        'level'      => ['label' => 'Level', 'options' => $opt($groupOpts['level'])],
    ];
    if ($tab === 'candidates') {
        $filters['status'] = ['label' => 'Progress', 'options' => ['not_started' => 'Not started', 'writing' => 'Writing', 'complete' => 'All papers written']];
    } else {
        $filters['result'] = ['label' => 'Result', 'options' => ['pass' => 'Passed all papers', 'fail' => 'Failed a paper', 'incomplete' => 'Incomplete']];
    }
    ?>
  <?php if ($tab === 'candidates' && $canManage): ?>
  <div class="row g-4 mb-4">
    <div class="col-lg-6"><div class="card h-100"><div class="card-header">Assign by group <span class="text-muted fw-normal small">every paper in the sitting</span></div><div class="card-body">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="assign"><input type="hidden" name="how" value="group">
        <div class="row g-2 mb-2">
          <?php foreach ($groupOpts as $f => $vals): ?>
            <div class="col-sm-6"><label class="form-label" for="g-<?= $f ?>"><?= e(ucfirst($f === 'program' ? 'programme' : $f)) ?></label>
              <select class="form-select form-select-sm" id="g-<?= $f ?>" name="<?= $f ?>"><option value="">Any</option><?php foreach ($vals as $v): ?><option><?= e($v) ?></option><?php endforeach; ?></select></div>
          <?php endforeach; ?>
        </div>
        <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="all" value="1" id="g-all"><label class="form-check-label small" for="g-all">Every candidate (when no group is chosen)</label></div>
        <button class="btn btn-primary btn-sm"><?= icon('plus') ?>Assign all <?= count($papers) ?> paper(s)</button>
      </form>
    </div></div></div>
    <div class="col-lg-6"><div class="card h-100"><div class="card-header">Assign by registration number</div><div class="card-body">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="assign"><input type="hidden" name="how" value="list">
        <textarea class="form-control form-control-sm mb-2" name="reg_nos" rows="5" placeholder="Paste registration numbers, one per line or separated by commas"></textarea>
        <button class="btn btn-primary btn-sm"><?= icon('plus') ?>Assign all <?= count($papers) ?> paper(s)</button>
      </form>
    </div></div></div>
  </div>
  <?php endif; ?>

  <?php render_filters($filters, ['id', 'tab']); ?>
  <?php if ($tab === 'results'): print_head($sitting['title'] . ' — combined results', $sitting['scheduled_for'] ? e(date('j M Y', strtotime($sitting['scheduled_for']))) . ' ·' : ''); endif; ?>

  <form method="post" class="card">
    <?= csrf_field() ?><input type="hidden" name="action" value="unassign">
    <div class="card-header d-flex flex-wrap gap-2 justify-content-between align-items-center">
      <span><?= count($grid) ?> candidate(s)</span>
      <div class="toolbar">
        <?php if ($tab === 'results' && $grid): ?>
          <a class="btn btn-light btn-sm" href="?<?= e(http_build_query(array_merge($_GET, ['download' => 'xlsx']))) ?>"><?= icon('download') ?>Excel</a>
          <a class="btn btn-light btn-sm" href="?<?= e(http_build_query(array_merge($_GET, ['download' => 'csv']))) ?>">CSV</a>
          <a class="btn btn-light btn-sm" href="<?= e(url('admin/report_cards.php', array_filter(['sitting' => $id, 'program' => input('program'), 'level' => input('level')], 'strlen'))) ?>"><?= icon('users') ?>Report cards</a>
          <button type="button" class="btn btn-light btn-sm" onclick="window.print()"><?= icon('printer') ?>Print</button>
        <?php elseif ($canManage && $grid): ?>
          <button class="btn btn-light btn-sm" data-confirm="Remove the selected candidates from this sitting? Only papers they have not started are removed."><?= icon('x') ?>Remove selected</button>
        <?php endif; ?>
      </div>
    </div>
    <?php if (!$grid): ?>
      <div class="empty"><?= icon('users') ?><div class="title">No candidates</div><div><?= $tab === 'candidates' ? 'Assign candidates above.' : 'Nobody matches these filters.' ?></div></div>
    <?php else: ?>
    <div class="table-responsive"><table class="table table-hover">
      <thead><tr>
        <?php if ($tab === 'candidates' && $canManage): ?><th style="width:32px"><input class="form-check-input" type="checkbox" data-check-all=".pick" aria-label="Select all"></th><?php endif; ?>
        <?php if ($tab === 'results'): ?><th class="text-end">#</th><?php endif; ?>
        <th>Candidate</th><th>Programme</th>
        <?php foreach ($papers as $i => $p): ?><th class="text-center" title="<?= e($p['title']) ?>">P<?= $i + 1 ?></th><?php endforeach; ?>
        <?php if ($tab === 'results'): ?><th class="text-end">Average</th><th class="text-center">Grade</th><th>Result</th><?php else: ?><th class="text-end">Written</th><?php endif; ?>
      </tr></thead>
      <tbody>
      <?php $rank = 0; foreach ($grid as $cid => $g): ?>
        <tr>
          <?php if ($tab === 'candidates' && $canManage): ?><td><input class="form-check-input pick" type="checkbox" name="cands[]" value="<?= (int)$cid ?>" aria-label="Select"></td><?php endif; ?>
          <?php if ($tab === 'results'): ?><td class="text-end tabular text-muted"><?= $g['result'] === 'incomplete' ? '—' : ++$rank ?></td><?php endif; ?>
          <td><a class="row-link" href="<?= e(url('admin/candidate.php', ['id' => $cid])) ?>"><?= e($g['name']) ?></a><span class="sub"><?= e($g['reg_no']) ?></span></td>
          <td class="small"><?= e($g['program']) ?><span class="sub"><?= e($g['level']) ?></span></td>
          <?php foreach ($paperIds as $eid): $a = $g['papers'][$eid] ?? null; ?>
            <td class="text-center tabular">
              <?php if (!$a): ?><span class="text-muted">–</span>
              <?php elseif ($a['status'] === 'submitted' && !$seeResults): ?><span class="chip chip-ok chip-plain">done</span>
              <?php elseif ($a['status'] === 'submitted'): $ok = (float)$a['score_percent'] >= ($passMarks[$eid] ?? 50); ?>
                <a href="<?= e(url('admin/attempt.php', ['id' => $a['attempt_id']])) ?>" class="fw-semibold text-decoration-none" style="color:<?= $ok ? 'var(--ok)' : 'var(--red-700)' ?>"><?= e(number_format((float)$a['score_percent'], 1)) ?>%</a>
              <?php elseif ($a['status'] === 'in_progress'): ?><span class="chip chip-warn chip-plain">writing</span>
              <?php else: ?><span class="chip chip-plain">not yet</span><?php endif; ?>
            </td>
          <?php endforeach; ?>
          <?php if ($tab === 'results'): ?>
            <td class="text-end tabular fw-bold"><?= $g['average'] !== null ? e(number_format($g['average'], 1)) . '%' : '—' ?></td>
            <td class="text-center"><?= grade_chip($g['average']) ?></td>
            <td><?= ['pass' => '<span class="chip chip-ok">Pass</span>', 'fail' => '<span class="chip chip-danger">Fail</span>', 'incomplete' => '<span class="chip">Incomplete</span>'][$g['result']] ?></td>
          <?php else: ?>
            <td class="text-end tabular"><?= $g['done'] ?> / <?= $g['assigned'] ?></td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="card-footer small text-muted"><?php foreach ($papers as $i => $p): ?><span class="me-3"><strong>P<?= $i + 1 ?></strong> <?= e($p['title']) ?></span><?php endforeach; ?><?= $tab === 'results' ? '<span class="d-block mt-1">Pass means every paper is at or above its pass mark.</span>' : '' ?></div>
    <?php endif; ?>
  </form>
<?php endif; ?>
<?php admin_end(); ?>
