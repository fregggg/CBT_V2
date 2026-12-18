<?php
/**
 * One semester result: the broadsheet, uploading grades, courses and units, settings, and
 * publishing to the result portal (ICT only, like every other release of results).
 */
require dirname(__DIR__) . '/app/bootstrap.php';
$admin = require_admin('results');
$pdo = db();

$id = input_int('id');
$batch = FinalResults::batch($id);
if (!$batch) {
    flash('error', 'Result not found.');
    redirect('admin/final_results.php');
}
$tabs = ['broadsheet' => 'Broadsheet', 'upload' => 'Upload grades', 'courses' => 'Courses & units', 'settings' => 'Settings'];
$tab = array_key_exists(input('tab'), $tabs) ? (string)input('tab') : 'broadsheet';
$back = function (string $t) use ($id) { redirect('admin/final_result.php', ['id' => $id, 'tab' => $t]); };

// ---------------------------------------------------------------- downloads
if (input('download') === 'template') {
    $courses = FinalResults::courses($id);
    $header = array_merge(['Matric No', 'Name'], array_map(function ($c) use ($batch) {
        return $c['code'] . ($batch['scheme'] === 'gpa4' && (float)$c['units'] > 0 ? ' (' . rtrim(rtrim(number_format((float)$c['units'], 1), '0'), '.') . ')' : '');
    }, $courses ?: [['code' => 'COURSE1', 'units' => 0], ['code' => 'COURSE2', 'units' => 0]]));
    $where = [];
    $args = [];
    foreach (['program', 'level'] as $f) {
        if ($batch[$f]) {
            $where[] = "$f = ?";
            $args[] = $batch[$f];
        }
    }
    $s = $pdo->prepare('SELECT reg_no, full_name FROM candidates' . ($where ? ' WHERE ' . implode(' AND ', $where) : ' WHERE 0') . ' ORDER BY reg_no');
    $s->execute($args);
    $rows = array_map(function ($c) { return [$c['reg_no'], $c['full_name']]; }, $s->fetchAll());
    send_csv('broadsheet-template-' . preg_replace('/[^A-Za-z0-9]+/', '-', $batch['title']) . '.csv', $header, $rows);
}
if (input('download') === 'xlsx') {
    $courses = FinalResults::courses($id);
    $sheet = FinalResults::broadsheet($batch);
    $gpa = $batch['scheme'] === 'gpa4';
    $header = ['S/N', 'Matric No', 'Name'];
    foreach ($courses as $c) {
        $header[] = $c['code'] . ' score';
        $header[] = $c['code'] . ' grade';
    }
    $header = array_merge($header, $gpa ? ['Units', 'Credit points', 'GPA', 'CGPA', 'Class', 'Carry-over'] : ['Passed', 'Failed', 'Carry-over']);
    $rows = [];
    $n = 0;
    foreach ($sheet as $reg => $st) {
        $r = [++$n, $reg, $st['name']];
        foreach ($courses as $c) {
            $g = $st['grades'][(int)$c['id']] ?? null;
            $r[] = $g && $g['score'] !== null ? (float)$g['score'] : '';
            $r[] = $g ? $g['letter'] : '';
        }
        $sum = $st['summary'];
        if ($gpa) {
            $stmt = FinalResults::statement($batch, $reg);
            $cum = $stmt['cumulative'];
            array_push($r, (float)$sum['units'], (float)$sum['credit'], $sum['gpa'] !== null ? (float)$sum['gpa'] : '', $cum['cgpa'] !== null ? (float)$cum['cgpa'] : '', $cum['class'], implode(', ', $sum['failed']));
        } else {
            array_push($r, (int)$sum['passed'], count($sum['failed']), implode(', ', $sum['failed']));
        }
        $rows[] = $r;
    }
    audit('final_result_downloaded', "Result #$id");
    send_xlsx('broadsheet-' . preg_replace('/[^A-Za-z0-9]+/', '-', $batch['title']) . '.xlsx', 'Broadsheet', $header, $rows,
        [setting('institution_name'), 'Broadsheet · ' . $batch['title'], FinalResults::subtitle($batch)]);
}

// ---------------------------------------------------------------- actions
if (is_post()) {
    verify_csrf();
    $action = (string)input('action');
    if (in_array($action, ['publish', 'unpublish'], true)) {
        require_admin('release');
    }
    try {
        switch ($action) {
            case 'publish':
            case 'unpublish':
                $on = $action === 'publish';
                if ($on && !(int)$pdo->query("SELECT COUNT(*) FROM result_scores WHERE batch_id = $id")->fetchColumn()) {
                    throw new RuntimeException('Upload the grades before publishing this result.');
                }
                $pdo->prepare('UPDATE result_batches SET published = ?, published_at = ' . ($on ? 'COALESCE(published_at, NOW())' : 'published_at') . ', published_by = ? WHERE id = ?')
                    ->execute([$on ? 1 : 0, $admin['id'], $id]);
                audit($on ? 'final_result_published' : 'final_result_hidden', "Result #$id: " . $batch['title']);
                flash('success', $on ? 'Published. Students can now check this result on the result portal.' : 'Hidden. Students can no longer check this result.');
                $back('broadsheet');
                break;

            case 'settings':
                $title = trim((string)input('title'));
                if ($title === '') {
                    throw new RuntimeException('The title cannot be empty.');
                }
                $scheme = array_key_exists(input('scheme'), FinalResults::SCHEMES) ? (string)input('scheme') : $batch['scheme'];
                $access = array_key_exists(input('access'), FinalResults::ACCESS) ? (string)input('access') : $batch['access'];
                $pdo->prepare('UPDATE result_batches SET title = ?, session = ?, semester = ?, program = ?, level = ?, scheme = ?, access = ?, note = ? WHERE id = ?')
                    ->execute([mb_substr($title, 0, 200), trim((string)input('session')) ?: null, trim((string)input('semester')) ?: null,
                               trim((string)input('program')) ?: null, trim((string)input('level')) ?: null, $scheme, $access, trim((string)input('note')) ?: null, $id]);
                audit('final_result_updated', "Result #$id: $scheme, $access");
                flash('success', 'Settings saved.' . ($scheme !== $batch['scheme'] ? ' Grades are now worked out on the new scale.' : ''));
                $back('settings');
                break;

            case 'upload':
                $text = (string)($_POST['pasted'] ?? '');
                if (trim($text) === '' && !empty($_FILES['sheet']) && $_FILES['sheet']['error'] === UPLOAD_ERR_OK) {
                    if ($_FILES['sheet']['size'] > 5 * 1024 * 1024) {
                        throw new RuntimeException('The file is larger than 5 MB.');
                    }
                    if (!preg_match('/\.(csv|txt|tsv)$/i', (string)$_FILES['sheet']['name'])) {
                        throw new RuntimeException('Upload a CSV file. In Excel use File › Save As › "CSV (Comma delimited)", or copy the cells and paste them in the box instead.');
                    }
                    $text = (string)file_get_contents($_FILES['sheet']['tmp_name']);
                }
                if (trim($text) === '') {
                    throw new RuntimeException('Paste the broadsheet from Excel, or choose a CSV file.');
                }
                $parsed = FinalResults::parseSheet($text, $batch['scheme']);
                if ($parsed['errors']) {
                    $_SESSION['fr_upload'] = ['errors' => $parsed['errors'], 'text' => mb_substr($text, 0, 200000)];
                    flash('error', 'Nothing was saved: ' . count($parsed['errors']) . ' problem(s) in the sheet. Correct them and upload again.');
                    $back('upload');
                }
                $r = FinalResults::import($id, $parsed);
                audit('final_result_uploaded', "Result #$id: {$r['grades']} grade(s), {$r['students']} student(s)");
                $unknown = 0;
                $regs = array_unique(array_column($parsed['entries'], 'reg'));
                if ($regs) {
                    $in = implode(',', array_fill(0, count($regs), '?'));
                    $s = $pdo->prepare("SELECT COUNT(*) FROM candidates WHERE reg_no IN ($in)");
                    $s->execute(array_values($regs));
                    $unknown = count($regs) - (int)$s->fetchColumn();
                }
                $msg = "Saved {$r['grades']} grade(s) for {$r['students']} student(s)" . ($r['new_courses'] ? ", with {$r['new_courses']} new course(s)" : '') . '.';
                if ($parsed['warnings']) {
                    $msg .= ' ' . implode(' ', $parsed['warnings']);
                }
                if ($unknown) {
                    $msg .= " $unknown matric number(s) are not on the candidate list: their statements show the name from the sheet and no passport.";
                }
                flash('success', $msg);
                $zero = (int)$pdo->query("SELECT COUNT(*) FROM result_courses WHERE batch_id = $id AND units <= 0")->fetchColumn();
                if ($batch['scheme'] === 'gpa4' && $zero) {
                    flash('warning', "$zero course(s) have no units yet. Set the units so the GPA can be worked out.");
                    $back('courses');
                }
                $back('broadsheet');
                break;

            case 'courses':
                $u = $pdo->prepare('UPDATE result_courses SET title = ?, units = ?, position = ? WHERE id = ? AND batch_id = ?');
                foreach ((array)($_POST['course'] ?? []) as $cid => $c) {
                    $units = is_numeric($c['units'] ?? '') ? max(0, min(30, (float)$c['units'])) : 0;
                    $u->execute([mb_substr(trim((string)($c['title'] ?? '')), 0, 200) ?: null, $units, max(0, (int)($c['position'] ?? 0)), (int)$cid, $id]);
                }
                $code = FinalResults::normCode((string)input('new_code'));
                if ($code !== '') {
                    $pdo->prepare('INSERT IGNORE INTO result_courses (batch_id, code, title, units, position) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$id, $code, trim((string)input('new_title')) ?: null, is_numeric(input('new_units')) ? (float)input('new_units') : 0,
                                   1 + (int)$pdo->query("SELECT COALESCE(MAX(position), 0) FROM result_courses WHERE batch_id = $id")->fetchColumn()]);
                }
                audit('final_result_courses', "Result #$id");
                flash('success', 'Courses saved.');
                $back('courses');
                break;

            case 'delete_course':
                $pdo->prepare('DELETE FROM result_courses WHERE id = ? AND batch_id = ?')->execute([input_int('course'), $id]);
                audit('final_result_course_deleted', "Result #$id, course #" . input_int('course'));
                flash('success', 'Course and its grades removed.');
                $back('courses');
                break;

            case 'remove_student':
                $reg = FinalResults::normReg((string)input('reg'));
                $pdo->prepare('DELETE FROM result_scores WHERE batch_id = ? AND reg_no = ?')->execute([$id, $reg]);
                audit('final_result_student_removed', "Result #$id: $reg");
                flash('success', "$reg removed from this result.");
                $back('broadsheet');
                break;

            case 'clear':
                if ((int)$batch['published']) {
                    throw new RuntimeException('Hide the result before clearing its grades.');
                }
                $pdo->prepare('DELETE FROM result_scores WHERE batch_id = ?')->execute([$id]);
                audit('final_result_cleared', "Result #$id");
                flash('success', 'Every grade in this result was cleared. Courses and units were kept.');
                $back('upload');
                break;

            case 'delete':
                if ((int)$batch['published']) {
                    throw new RuntimeException('A published result cannot be deleted. ICT must hide it first.');
                }
                $pdo->prepare('DELETE FROM result_batches WHERE id = ?')->execute([$id]);
                audit('final_result_deleted', "Result #$id: " . $batch['title']);
                flash('success', 'Result deleted.');
                redirect('admin/final_results.php');
        }
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    $back($tab);
}

$courses = FinalResults::courses($id);
$sheet = FinalResults::broadsheet($batch);
$gpa = $batch['scheme'] === 'gpa4';
$clean = count(array_filter($sheet, function ($s) { return !$s['summary']['failed']; }));
$gpas = array_filter(array_map(function ($s) { return $s['summary']['gpa']; }, $sheet), function ($v) { return $v !== null; });
$checks = $pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE action = 'result_checked' AND details LIKE ?");
$checks->execute(["%· result #$id%"]);
$checks = (int)$checks->fetchColumn();
$upload = $_SESSION['fr_upload'] ?? null;
unset($_SESSION['fr_upload']);
$u1 = function ($v) { return rtrim(rtrim(number_format((float)$v, 1), '0'), '.'); };

$actions = '<a class="btn btn-light" href="' . e(url('admin/final_statement.php', ['id' => $id])) . '" target="_blank">' . icon('printer') . 'Print statements</a>'
    . '<a class="btn btn-light" href="' . e(url('admin/final_result.php', ['id' => $id, 'download' => 'xlsx'])) . '">' . icon('download') . 'Excel</a>';
admin_start($batch['title'], 'final', ['Semester results' => url('admin/final_results.php')]);
page_head($batch['title'], e(FinalResults::subtitle($batch) ?: 'No programme or session set')
    . ' <span class="text-muted">·</span> ' . ($gpa ? 'CGPA 4.00 scale' : 'Letter grades only')
    . ' <span class="text-muted">·</span> ' . ($batch['access'] === 'open' ? 'open: matric number and surname' : 'checked with a scratch card'), $actions, 'Semester result');
?>
<div class="card mb-4 release-card <?= (int)$batch['published'] ? 'is-released' : '' ?>"><div class="card-body">
  <div class="d-flex align-items-start gap-3 flex-wrap">
    <span class="ic-round"><?= icon((int)$batch['published'] ? 'award' : 'lock') ?></span>
    <div class="flex-grow-1">
      <div class="fw-semibold"><?= (int)$batch['published'] ? 'Published on the result portal' : 'Not published: students cannot check this result' ?></div>
      <div class="small text-muted"><?= (int)$batch['published']
          ? 'Since ' . e(format_datetime($batch['published_at'])) . '. Students check it ' . ($batch['access'] === 'open' ? 'with their matric number and surname.' : 'with a scratch card.') . ' Checked ' . $checks . ' time(s).'
          : 'Upload and check the grades, then ICT publishes the result.' ?></div>
    </div>
    <?php if (admin_can('release')): ?>
      <form method="post"><?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= (int)$batch['published'] ? 'unpublish' : 'publish' ?>">
        <?= (int)$batch['published']
            ? '<button class="btn btn-light btn-sm" data-confirm="Hide this result? Students will no longer be able to check it.">' . icon('lock') . 'Hide from students</button>'
            : '<button class="btn btn-primary btn-sm" data-confirm="Publish this result? Every student in it will be able to check it on the result portal.">' . icon('award') . 'Publish to students</button>' ?>
      </form>
    <?php else: ?>
      <div class="small text-muted align-self-center">Only ICT can publish or hide results.</div>
    <?php endif; ?>
  </div>
</div></div>

<div class="row g-3 mb-4">
  <div class="col-6 col-lg-3"><?= stat_tile('Students', (string)count($sheet), 'users') ?></div>
  <div class="col-6 col-lg-3"><?= stat_tile('Courses', (string)count($courses), 'exam', '', $gpa ? $u1(array_sum(array_column($courses, 'units'))) . ' units' : '') ?></div>
  <div class="col-6 col-lg-3"><?= stat_tile('Passed all', (string)$clean, 'check', 'green', count($sheet) ? round($clean * 100 / count($sheet)) . '% of students' : '') ?></div>
  <div class="col-6 col-lg-3"><?= $gpa
      ? stat_tile('Average GPA', $gpas ? number_format(array_sum($gpas) / count($gpas), 2) : '—', 'results', '', $gpas ? 'highest ' . number_format(max($gpas), 2) : '')
      : stat_tile('Carry-over', (string)(count($sheet) - $clean), 'alert', 'red', 'students with a failed course') ?></div>
</div>

<ul class="nav nav-tabs mb-4">
  <?php foreach ($tabs as $k => $label): ?>
    <li class="nav-item"><a class="nav-link<?= $tab === $k ? ' active' : '' ?>" href="<?= e(url('admin/final_result.php', ['id' => $id, 'tab' => $k])) ?>"><?= e($label) ?></a></li>
  <?php endforeach; ?>
</ul>

<?php if ($tab === 'broadsheet'): ?>
<div class="card">
  <?php if (!$sheet): ?>
    <div class="empty"><?= icon('upload') ?><div class="title">No grades yet</div><div><a href="<?= e(url('admin/final_result.php', ['id' => $id, 'tab' => 'upload'])) ?>">Upload the broadsheet</a> from Excel.</div></div>
  <?php else: ?>
  <div class="table-responsive"><table class="table table-hover table-sm mb-0 broadsheet">
    <thead><tr>
      <th class="text-end">#</th><th>Student</th>
      <?php foreach ($courses as $c): ?><th class="text-center" title="<?= e(($c['title'] ?: $c['code']) . ($gpa ? ' · ' . $u1($c['units']) . ' unit(s)' : '')) ?>"><?= e($c['code']) ?><?php if ($gpa): ?><span class="sub"><?= e($u1($c['units'])) ?> u</span><?php endif; ?></th><?php endforeach; ?>
      <?php if ($gpa): ?><th class="text-end">Units</th><th class="text-end">GPA</th><?php endif; ?>
      <th>Remark</th><th></th>
    </tr></thead>
    <tbody>
    <?php $n = 0; foreach ($sheet as $reg => $st): $sum = $st['summary']; ?>
      <tr>
        <td class="text-end tabular text-muted"><?= ++$n ?></td>
        <td class="nowrap"><a class="row-link" href="<?= e(url('admin/final_statement.php', ['id' => $id, 'reg' => $reg])) ?>" target="_blank"><?= e($st['name'] ?: '—') ?></a><span class="sub"><?= e($reg) ?></span></td>
        <?php foreach ($courses as $c): $g = $st['grades'][(int)$c['id']] ?? null; ?>
          <td class="text-center"><?php if ($g): ?><?= FinalResults::chip($batch['scheme'], $g) ?><?php if ($g['score'] !== null): ?><span class="sub tabular"><?= e($u1($g['score'])) ?></span><?php endif; ?><?php else: ?><span class="text-muted">–</span><?php endif; ?></td>
        <?php endforeach; ?>
        <?php if ($gpa): ?><td class="text-end tabular"><?= e($u1($sum['units'])) ?></td><td class="text-end tabular fw-bold"><?= $sum['gpa'] !== null ? number_format($sum['gpa'], 2) : '—' ?></td><?php endif; ?>
        <td class="small"><?= $sum['failed'] ? '<span class="chip chip-danger">Carry-over</span><span class="sub">' . e(implode(', ', $sum['failed'])) . '</span>' : '<span class="chip chip-ok">Passed</span>' ?></td>
        <td class="text-end">
          <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="remove_student"><input type="hidden" name="reg" value="<?= e($reg) ?>">
            <button class="btn btn-link btn-sm text-danger p-0" title="Remove from this result" aria-label="Remove <?= e($reg) ?>" data-confirm="Remove <?= e($reg) ?> and all their grades from this result?"><?= icon('trash') ?></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="card-footer small text-muted">Click a name to open that student's statement of result exactly as the student will see it. Grades follow the <?= $gpa ? '4.00 grade-point scale' : 'letter scale' ?><?= admin_can('settings') ? ' in <a href="' . e(url('admin/final_grading.php')) . '">Grading scales</a>' : '' ?>.</div>
  <?php endif; ?>
</div>

<?php elseif ($tab === 'upload'): ?>
<div class="row g-4">
  <div class="col-lg-7">
    <?php if ($upload): ?>
      <div class="alert alert-danger"><div class="fw-semibold mb-1">Nothing was saved. Correct these and upload again:</div>
        <ul class="mb-0 small"><?php foreach ($upload['errors'] as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="card"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="upload">
      <label class="form-label" for="pasted">Paste the broadsheet from Excel</label>
      <textarea class="form-control font-monospace small" id="pasted" name="pasted" rows="12" placeholder="Select the whole table in Excel, including the heading row, copy it (Ctrl+C) and paste it here (Ctrl+V)."><?= e($upload['text'] ?? '') ?></textarea>
      <div class="d-flex align-items-center gap-2 my-3 text-muted small"><hr class="flex-grow-1 my-0">or upload a CSV file<hr class="flex-grow-1 my-0"></div>
      <input class="form-control" type="file" name="sheet" accept=".csv,.txt,.tsv,text/csv">
      <button class="btn btn-primary mt-3"><?= icon('upload') ?>Save grades</button>
      <div class="form-text">Uploading again adds new students and courses, and replaces the grade of a student for a course that is already there. If any line has a problem, nothing is saved.</div>
    </div></form>
    <?php if ($sheet && !(int)$batch['published']): ?>
      <form method="post" class="mt-3"><?= csrf_field() ?><input type="hidden" name="action" value="clear">
        <button class="btn btn-light btn-sm text-danger" data-confirm="Clear every grade in this result? Courses and units are kept."><?= icon('trash') ?>Clear all grades and start again</button></form>
    <?php endif; ?>
  </div>
  <div class="col-lg-5">
    <div class="card"><div class="card-body small">
      <div class="fw-semibold mb-2">How the sheet should look</div>
      <p class="mb-2">One row per student. First <b>Matric No</b>, then <b>Name</b>, then one column per course headed by its code.<?= $gpa ? ' Put the units in brackets after the code, or set them on the Courses tab.' : '' ?></p>
      <div class="table-responsive"><table class="table table-sm table-bordered mb-2 tabular">
        <thead class="table-light"><tr><th>Matric No</th><th>Name</th><th><?= $gpa ? 'NUR111 (3)' : 'FON221TC' ?></th><th><?= $gpa ? 'NUR112 (2)' : 'MID222' ?></th></tr></thead>
        <tbody><tr><td>ND/24/001</td><td>Ada Musa</td><td>68</td><td>B</td></tr><tr><td>ND/24/002</td><td>Ibrahim Bello</td><td>45</td><td>ABS</td></tr></tbody>
      </table></div>
      <ul class="mb-2 ps-3">
        <li>A cell can hold a <b>score</b> (0–100), which is graded for you, or a <b>grade</b>: <?= e(implode(', ', FinalResults::letters($batch['scheme']))) ?>.</li>
        <li>Leave a cell empty, or write <b>ABS</b> or <b>-</b>, when the student did not take the course.</li>
        <li>Columns such as S/N, Sex, Total, GPA and Remark are ignored.</li>
        <li>A list also works: <b>Matric No | Course | Score</b> (or Grade), one row per student per course.</li>
      </ul>
      <a class="btn btn-light btn-sm" href="<?= e(url('admin/final_result.php', ['id' => $id, 'download' => 'template'])) ?>"><?= icon('download') ?>Download a template<?= $batch['program'] || $batch['level'] ? ' with this class' : '' ?></a>
    </div></div>
  </div>
</div>

<?php elseif ($tab === 'courses'): ?>
<form method="post" class="card">
  <?= csrf_field() ?><input type="hidden" name="action" value="courses">
  <div class="table-responsive"><table class="table mb-0 align-middle">
    <thead><tr><th style="width:80px">Order</th><th style="width:160px">Code</th><th>Title</th><th style="width:120px"><?= $gpa ? 'Units' : 'Units <span class="text-muted fw-normal">(not used)</span>' ?></th><th class="text-end">Students</th><th></th></tr></thead>
    <tbody>
    <?php $count = $pdo->prepare('SELECT COUNT(*) FROM result_scores WHERE course_id = ?');
    foreach ($courses as $c): $count->execute([(int)$c['id']]); ?>
      <tr<?= $gpa && (float)$c['units'] <= 0 ? ' class="table-warning"' : '' ?>>
        <td><input class="form-control form-control-sm" type="number" min="0" name="course[<?= (int)$c['id'] ?>][position]" value="<?= (int)$c['position'] ?>" aria-label="Order"></td>
        <td class="fw-semibold"><?= e($c['code']) ?></td>
        <td><input class="form-control form-control-sm" name="course[<?= (int)$c['id'] ?>][title]" value="<?= e((string)$c['title']) ?>" maxlength="200" placeholder="Course title" aria-label="Title of <?= e($c['code']) ?>"></td>
        <td><input class="form-control form-control-sm" type="number" step="0.5" min="0" max="30" name="course[<?= (int)$c['id'] ?>][units]" value="<?= e($u1($c['units'])) ?>" aria-label="Units of <?= e($c['code']) ?>"></td>
        <td class="text-end tabular"><?= (int)$count->fetchColumn() ?></td>
        <td class="text-end"><button class="btn btn-link btn-sm text-danger p-0" form="del-<?= (int)$c['id'] ?>" title="Delete course" aria-label="Delete <?= e($c['code']) ?>" data-confirm="Delete <?= e($c['code']) ?> and every grade for it in this result?"><?= icon('trash') ?></button></td>
      </tr>
    <?php endforeach; ?>
      <tr class="table-light">
        <td class="small text-muted">New</td>
        <td><input class="form-control form-control-sm" name="new_code" placeholder="Code" maxlength="30" aria-label="New course code"></td>
        <td><input class="form-control form-control-sm" name="new_title" placeholder="Title" maxlength="200" aria-label="New course title"></td>
        <td><input class="form-control form-control-sm" type="number" step="0.5" min="0" max="30" name="new_units" placeholder="Units" aria-label="New course units"></td>
        <td colspan="2"></td>
      </tr>
    </tbody>
  </table></div>
  <div class="card-footer d-flex justify-content-between align-items-center gap-3 flex-wrap">
    <span class="small text-muted"><?= $gpa ? 'Units count in the GPA: grade points × units. A course with 0 units is left out of the GPA.' : 'This result uses letter grades only, so units are not used.' ?> Titles appear on the statements.</span>
    <button class="btn btn-primary btn-sm"><?= icon('check') ?>Save courses</button>
  </div>
</form>
<?php foreach ($courses as $c): ?>
  <form method="post" id="del-<?= (int)$c['id'] ?>" class="d-none"><?= csrf_field() ?><input type="hidden" name="action" value="delete_course"><input type="hidden" name="course" value="<?= (int)$c['id'] ?>"></form>
<?php endforeach; ?>

<?php else: ?>
<div class="row g-4">
  <div class="col-lg-8">
    <form method="post" class="card"><div class="card-body">
      <?= csrf_field() ?><input type="hidden" name="action" value="settings">
      <div class="row g-3">
        <div class="col-12"><label class="form-label" for="s-t">Title</label><input class="form-control" id="s-t" name="title" value="<?= e($batch['title']) ?>" required maxlength="200"></div>
        <div class="col-md-6"><label class="form-label" for="s-p">Programme</label><input class="form-control" id="s-p" name="program" value="<?= e((string)$batch['program']) ?>"></div>
        <div class="col-md-6"><label class="form-label" for="s-l">Level</label><input class="form-control" id="s-l" name="level" value="<?= e((string)$batch['level']) ?>"></div>
        <div class="col-md-6"><label class="form-label" for="s-s">Session</label><input class="form-control" id="s-s" name="session" value="<?= e((string)$batch['session']) ?>" placeholder="2025/2026"></div>
        <div class="col-md-6"><label class="form-label" for="s-m">Semester</label><input class="form-control" id="s-m" name="semester" value="<?= e((string)$batch['semester']) ?>"></div>
        <div class="col-12">
          <label class="form-label">Grading</label>
          <div class="choice-grid">
            <?php foreach (FinalResults::SCHEMES as $k => $label): ?>
              <label class="choice"><input type="radio" name="scheme" value="<?= $k ?>"<?= $batch['scheme'] === $k ? ' checked' : '' ?>><span><b><?= e($label) ?></b></span></label>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="col-12">
          <label class="form-label">Students check this result with</label>
          <div class="choice-grid">
            <?php foreach (FinalResults::ACCESS as $k => $label): ?>
              <label class="choice"><input type="radio" name="access" value="<?= $k ?>"<?= $batch['access'] === $k ? ' checked' : '' ?>><span><b><?= e($label) ?></b></span></label>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="col-12"><label class="form-label" for="s-n">Note on every statement</label><input class="form-control" id="s-n" name="note" value="<?= e((string)$batch['note']) ?>" maxlength="500"></div>
      </div>
      <button class="btn btn-primary mt-3">Save settings</button>
    </div></form>
  </div>
  <div class="col-lg-4">
    <div class="card"><div class="card-body">
      <div class="fw-semibold mb-1">Delete this result</div>
      <p class="small text-muted"><?= (int)$batch['published'] ? 'A published result cannot be deleted. ICT must hide it first.' : 'Removes the result, its courses and every grade. Scratch cards made for it will work for any result.' ?></p>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="delete">
        <button class="btn btn-light btn-sm text-danger"<?= (int)$batch['published'] ? ' disabled' : '' ?> data-confirm="Delete this result and all its grades? This cannot be undone."><?= icon('trash') ?>Delete result</button></form>
    </div></div>
  </div>
</div>
<?php endif; ?>
<?php admin_end(); ?>
