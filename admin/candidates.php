<?php
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('view');
$pdo = db();
$FIELDS = ['reg_no', 'full_name', 'email', 'phone', 'program', 'department', 'level', 'semester'];

if (input('download') === 'template') {
    send_csv('candidate_template.csv', $FIELDS, [['PCN/E/24/001', 'Jane Doe', 'jane@example.com', '08012345678', 'Post Basic Nursing', 'Nursing', '300 Level', 'First Semester']]);
}

/** Assign candidates to "s:<sitting id>" (every paper) or "e:<paper id>". Returns a sentence. */
function assign_target(string $target, array $ids): string
{
    if (preg_match('/^s:(\d+)$/', $target, $m)) {
        $n = ExamService::assignSitting((int)$m[1], $ids);
        $sit = ExamService::sitting((int)$m[1]);
        audit('sitting_assigned', "Sitting #{$m[1]}: $n");
        return "$n candidate(s) assigned every paper of " . ($sit['title'] ?? 'the sitting') . '.';
    }
    if (preg_match('/^e:(\d+)$/', $target, $m)) {
        $n = ExamService::assign((int)$m[1], $ids);
        audit('candidates_assigned', "Exam #{$m[1]}: $n");
        return "$n candidate(s) assigned the paper." . (count($ids) > $n ? ' ' . (count($ids) - $n) . ' already had it.' : '');
    }
    return '';
}

// ---------------------------------------------------------------- filters
$where = [];
$args = [];
if (input('q') !== '') {
    $where[] = '(c.full_name LIKE ? OR c.reg_no LIKE ? OR c.email LIKE ? OR c.phone LIKE ?)';
    $q = '%' . input('q') . '%';
    array_push($args, $q, $q, $q, $q);
}
foreach (['program', 'department', 'level', 'semester'] as $f) {
    if (input($f) !== '') {
        $where[] = "c.$f = ?";
        $args[] = input($f);
    }
}
// Exam filter: "s:<id>" sitting or "e:<id>" paper, combined with a state.
$target = (string)input('in');
$state = (string)input('state');
if (preg_match('/^(s|e):(\d+)$/', $target, $m)) {
    $scope = $m[1] === 's' ? 'e.sitting_id = ?' : 'e.id = ?';
    $sub = "SELECT a.candidate_id FROM attempts a JOIN exams e ON e.id = a.exam_id WHERE $scope";
    switch ($state) {
        case 'not_assigned':
            $where[] = "c.id NOT IN ($sub)";
            break;
        case 'not_started':
            $where[] = "c.id IN ($sub) AND c.id NOT IN ($sub AND a.status <> 'assigned')";
            $args[] = (int)$m[2];
            break;
        case 'writing':
            $where[] = "c.id IN ($sub AND a.status = 'in_progress')";
            break;
        case 'submitted':
            $where[] = "c.id IN ($sub AND a.status = 'submitted')";
            break;
        default:
            $where[] = "c.id IN ($sub)";
    }
    $args[] = (int)$m[2];
} elseif ($state === 'none') {
    $where[] = 'NOT EXISTS (SELECT 1 FROM attempts a WHERE a.candidate_id = c.id)';
}
$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

if (input('download') === 'list') {
    $s = $pdo->prepare('SELECT ' . implode(', ', array_map(function ($f) { return "c.$f"; }, $FIELDS)) . " FROM candidates c $whereSql ORDER BY c.full_name");
    $s->execute($args);
    send_csv('candidates.csv', $FIELDS, $s->fetchAll(PDO::FETCH_NUM));
}

// ---------------------------------------------------------------- actions
if (is_post()) {
    verify_csrf();
    require_admin('manage');
    $action = (string)input('action');
    try {
        if ($action === 'add') {
            $row = [];
            foreach ($FIELDS as $f) {
                $row[$f] = (string)input($f);
            }
            $row['reg_no'] = preg_replace('/\s+/', '', strtoupper($row['reg_no']));
            if ($row['reg_no'] === '' || $row['full_name'] === '') {
                throw new RuntimeException('Registration number and full name are required.');
            }
            $s = $pdo->prepare('SELECT COUNT(*) FROM candidates WHERE reg_no = ?');
            $s->execute([$row['reg_no']]);
            if ($s->fetchColumn()) {
                throw new RuntimeException('A candidate with registration number ' . $row['reg_no'] . ' already exists.');
            }
            $pdo->prepare('INSERT INTO candidates (' . implode(', ', $FIELDS) . ') VALUES (' . implode(', ', array_fill(0, count($FIELDS), '?')) . ')')
                ->execute(array_map(function ($v) { return $v === '' ? null : $v; }, array_values($row)));
            $newId = (int)$pdo->lastInsertId();
            audit('candidate_added', $row['reg_no']);
            $msg = assign_target((string)input('target'), [$newId]);
            flash('success', $row['full_name'] . ' added.' . ($msg ? ' ' . $msg : ''));
        } elseif ($action === 'import') {
            $rows = read_csv_upload('file');
            $aliases = ['candidates_registration_no' => 'reg_no', 'registration_no' => 'reg_no', 'regno' => 'reg_no', 'reg._no' => 'reg_no', 'registration_number' => 'reg_no',
                        'candidates_fullname' => 'full_name', 'fullname' => 'full_name', 'name' => 'full_name',
                        'candidates_email' => 'email', 'candidates_phone_no' => 'phone', 'phone_no' => 'phone', 'programme' => 'program'];
            $added = 0;
            $updated = 0;
            $skipped = [];
            $upd = input('update_existing') === '1';
            $ids = [];
            $pdo->beginTransaction();
            $find = $pdo->prepare('SELECT id FROM candidates WHERE reg_no = ?');
            $ins = $pdo->prepare('INSERT INTO candidates (' . implode(', ', $FIELDS) . ') VALUES (' . implode(', ', array_fill(0, count($FIELDS), '?')) . ')');
            $set = implode(', ', array_map(function ($f) { return "$f = COALESCE(?, $f)"; }, array_slice($FIELDS, 1)));
            $up = $pdo->prepare("UPDATE candidates SET $set WHERE id = ?");
            $setPin = $pdo->prepare('UPDATE candidates SET pin_hash = ?, pin_issued_at = ? WHERE id = ?');
            $pinsSet = 0;
            foreach ($rows as $n => $r) {
                foreach ($aliases as $from => $to) {
                    if (isset($r[$from]) && !isset($r[$to])) {
                        $r[$to] = $r[$from];
                    }
                }
                $reg = preg_replace('/\s+/', '', strtoupper((string)($r['reg_no'] ?? '')));
                if ($reg === '' || trim((string)($r['full_name'] ?? '')) === '') {
                    $skipped[] = 'row ' . ($n + 2);
                    continue;
                }
                $vals = [];
                foreach ($FIELDS as $f) {
                    $v = $f === 'reg_no' ? $reg : trim((string)($r[$f] ?? ''));
                    $vals[$f] = $v === '' ? null : mb_substr($v, 0, 190);
                }
                // An optional "pin" column sets PINs the college has already given out (4 to 12 characters).
                $pin = preg_replace('/\s+/', '', (string)($r['pin'] ?? ''));
                $find->execute([$reg]);
                $existing = $find->fetchColumn();
                if ($existing) {
                    if ($upd) {
                        $up->execute(array_merge(array_values(array_slice($vals, 1)), [$existing]));
                        $updated++;
                    }
                    $cid = (int)$existing;
                } else {
                    $ins->execute(array_values($vals));
                    $cid = (int)$pdo->lastInsertId();
                    $added++;
                }
                $ids[] = $cid;
                if ($pin !== '' && strlen($pin) >= 4 && strlen($pin) <= 12 && ($upd || !$existing)) {
                    $setPin->execute([password_hash($pin, PASSWORD_BCRYPT, ['cost' => 8]), date('Y-m-d H:i:s'), $cid]);
                    $pinsSet++;
                }
            }
            $pdo->commit();
            audit('candidates_imported', "$added added, $updated updated, " . count($skipped) . ' skipped');
            $msg = assign_target((string)input('target'), $ids);
            flash('success', "$added candidate(s) added" . ($upd ? ", $updated updated" : '') . '.' . ($pinsSet ? " $pinsSet PIN(s) set from the file." : '') . ($msg ? ' ' . $msg : ''));
            if ($skipped) {
                flash('warning', count($skipped) . ' row(s) skipped because the registration number or name was empty: ' . implode(', ', array_slice($skipped, 0, 15)));
            }
        } elseif ($action === 'photos') {
            // Passports named after registration numbers, e.g. BM-23-008.jpg for BM/23/008.
            $files = $_FILES['photos'] ?? null;
            if (!$files || !is_array($files['name']) || !array_filter($files['name'])) {
                throw new RuntimeException('Choose the passport photos to upload.');
            }
            $key = function (string $s): string { return preg_replace('/[^A-Z0-9]/', '', strtoupper($s)); };
            $byKey = [];
            foreach ($pdo->query('SELECT id, reg_no FROM candidates')->fetchAll() as $row) {
                $byKey[$key($row['reg_no'])] = (int)$row['id'];
            }
            $saved = 0;
            $unmatched = [];
            $bad = [];
            foreach ($files['name'] as $i => $name) {
                if ($files['error'][$i] !== UPLOAD_ERR_OK) {
                    $bad[] = $name;
                    continue;
                }
                $cid = $byKey[$key(pathinfo((string)$name, PATHINFO_FILENAME))] ?? null;
                if (!$cid) {
                    $unmatched[] = $name;
                    continue;
                }
                try {
                    store_candidate_photo($cid, $files['tmp_name'][$i], (int)$files['size'][$i]);
                    $saved++;
                } catch (RuntimeException $e) {
                    $bad[] = $name;
                }
            }
            audit('photos_uploaded', "$saved passport(s)");
            flash($saved ? 'success' : 'warning', "$saved passport photo(s) saved.");
            if ($unmatched) {
                flash('warning', count($unmatched) . ' file(s) did not match a registration number: ' . implode(', ', array_slice($unmatched, 0, 12)));
            }
            if ($bad) {
                flash('error', count($bad) . ' file(s) were not JPG/PNG/WebP images under 2 MB: ' . implode(', ', array_slice($bad, 0, 12)));
            }
        } elseif ($action === 'bulk') {
            $sel = array_map('intval', (array)($_POST['ids'] ?? []));
            if (input('scope') === 'all') {
                $s = $pdo->prepare("SELECT c.id FROM candidates c $whereSql");
                $s->execute($args);
                $sel = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
            }
            if (!$sel) {
                throw new RuntimeException('Select at least one candidate.');
            }
            if (input('bulk') === 'pins' || input('bulk') === 'repin') {
                // PINs are shown once, on a printable sheet, and never stored in plain text.
                $pins = issue_pins($sel, input('bulk') === 'pins');
                if (!$pins) {
                    throw new RuntimeException('Every selected candidate already has a PIN. Use "Issue new PINs" to replace them.');
                }
                render_pin_slips($pins);
                exit;
            }
            if (input('bulk') === 'assign') {
                $msg = assign_target((string)input('target'), $sel);
                if ($msg === '') {
                    throw new RuntimeException('Choose a sitting or paper to assign.');
                }
                flash('success', $msg);
            } elseif (input('bulk') === 'delete') {
                $in = implode(',', array_fill(0, count($sel), '?'));
                $s = $pdo->prepare("DELETE FROM candidates WHERE id IN ($in) AND id NOT IN (SELECT candidate_id FROM attempts WHERE status <> 'assigned')");
                $s->execute($sel);
                $n = $s->rowCount();
                audit('candidates_deleted', (string)$n);
                flash('success', "$n candidate(s) deleted." . (count($sel) > $n ? ' Candidates who have started or written a paper were kept, to protect their results.' : ''));
            }
        }
    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('error', $e->getMessage());
    }
    header('Location: ' . url('admin/candidates.php') . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : ''));
    exit;
}

// ---------------------------------------------------------------- data
$s = $pdo->prepare("SELECT COUNT(*) FROM candidates c $whereSql");
$s->execute($args);
$p = paginate((int)$s->fetchColumn(), 50);
$s = $pdo->prepare("SELECT c.*, (SELECT COUNT(*) FROM attempts a WHERE a.candidate_id = c.id) AS exams,
                           (SELECT COUNT(*) FROM attempts a WHERE a.candidate_id = c.id AND a.status = 'submitted') AS done
                    FROM candidates c $whereSql ORDER BY c.full_name LIMIT {$p['per_page']} OFFSET {$p['offset']}");
$s->execute($args);
$rows = $s->fetchAll();
$distinct = function (string $f) use ($pdo): array {
    $v = $pdo->query("SELECT DISTINCT $f FROM candidates WHERE $f IS NOT NULL AND $f <> '' ORDER BY $f")->fetchAll(PDO::FETCH_COLUMN);
    return array_combine($v, $v) ?: [];
};
$sittingOpts = [];
foreach ($pdo->query('SELECT id, title FROM sittings ORDER BY id DESC') as $r) {
    $sittingOpts['s:' . $r['id']] = $r['title'] . ' (all papers)';
}
$paperOpts = [];
foreach ($pdo->query("SELECT id, title, status FROM exams ORDER BY status = 'closed', created_at DESC") as $r) {
    $paperOpts['e:' . $r['id']] = $r['title'] . ($r['status'] === 'draft' ? ' (draft)' : ($r['status'] === 'closed' ? ' (closed)' : ''));
}
$targets = array_filter(['Sittings' => $sittingOpts, 'Papers' => $paperOpts]);
$targetSelect = function (string $name, string $placeholder) use ($targets): string {
    $h = '<select class="form-select form-select-sm" name="' . $name . '"><option value="">' . e($placeholder) . '</option>';
    foreach ($targets as $group => $opts) {
        $h .= '<optgroup label="' . e($group) . '">';
        foreach ($opts as $v => $l) {
            $h .= '<option value="' . e($v) . '">' . e($l) . '</option>';
        }
        $h .= '</optgroup>';
    }
    return $h . '</select>';
};
$canManage = admin_can('manage');

admin_start('Candidates', 'candidates');
page_head('Candidates', 'Register candidates, then assign them a sitting or individual papers.',
    '<a class="btn btn-light" href="?' . e(http_build_query(array_merge($_GET, ['download' => 'list']))) . '">' . icon('download') . 'Export</a>'
    . ($canManage ? '<button class="btn btn-light" data-bs-toggle="modal" data-bs-target="#photoModal">' . icon('user') . 'Upload passports</button><button class="btn btn-light" data-bs-toggle="modal" data-bs-target="#importModal">' . icon('upload') . 'Import CSV</button>'
        . '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addModal">' . icon('plus') . 'Add candidate</button>' : ''), 'Examinations');
render_filters([
    'q'          => ['label' => 'Search', 'type' => 'search', 'placeholder' => 'Name, reg. no., email or phone', 'col' => 'col-12 col-lg-4'],
    'program'    => ['label' => 'Programme', 'options' => $distinct('program'), 'col' => 'col-6 col-lg-2'],
    'department' => ['label' => 'Department', 'options' => $distinct('department'), 'col' => 'col-6 col-lg-2'],
    'level'      => ['label' => 'Level', 'options' => $distinct('level'), 'col' => 'col-6 col-lg-2'],
    'semester'   => ['label' => 'Semester', 'options' => $distinct('semester'), 'col' => 'col-6 col-lg-2'],
    'in'         => ['label' => 'Sitting or paper', 'options' => $targets, 'all' => 'Any', 'col' => 'col-12 col-md-6 col-lg-4'],
    'state'      => ['label' => 'Exam status', 'options' => ['not_assigned' => 'Not assigned (choose a sitting/paper)', 'not_started' => 'Assigned, not started', 'writing' => 'Writing now', 'submitted' => 'Submitted', 'none' => 'Has no exams at all'], 'all' => 'Any', 'col' => 'col-12 col-md-6 col-lg-3'],
]);
?>
<form method="post" class="card" id="listForm">
  <?= csrf_field() ?><input type="hidden" name="action" value="bulk">
  <div class="card-header d-flex justify-content-between align-items-center">
    <span class="result-count"><strong class="text-body"><?= number_format($p['total']) ?></strong> candidate(s)<?= $where ? ' match the filters' : '' ?></span>
    <span class="small text-muted">Page <?= $p['page'] ?> of <?= $p['pages'] ?></span>
  </div>
  <?php if ($canManage && $rows): ?>
  <div class="bulk-bar">
    <span class="small fw-semibold me-1">With</span>
    <select class="form-select form-select-sm" name="scope" style="width:auto"><option value="selected">selected candidates</option><option value="all">all <?= number_format($p['total']) ?> matching</option></select>
    <?= $targetSelect('target', 'Assign to sitting or paper…') ?>
    <button class="btn btn-light btn-sm" name="bulk" value="assign"><?= icon('plus') ?>Assign</button>
    <span class="vr mx-1"></span>
    <button class="btn btn-light btn-sm" name="bulk" value="pins" formtarget="_blank" title="Give a PIN to candidates who do not have one, and print their slips"><?= icon('lock') ?>PIN slips for those without</button>
    <button class="btn btn-light btn-sm" name="bulk" value="repin" formtarget="_blank" data-confirm="Issue new PINs? Their old PIN slips stop working."><?= icon('refresh') ?>Issue new PINs</button>
    <button class="btn btn-sm btn-danger ms-auto" name="bulk" value="delete" data-confirm="Delete these candidates? Candidates who have written a paper are kept."><?= icon('trash') ?>Delete</button>
  </div>
  <?php endif; ?>
  <?php if (!$rows): ?>
    <div class="empty"><?= icon('users') ?><div class="title">No candidates found</div><div>Change the filters, add candidates one by one or import a CSV list.</div></div>
  <?php else: ?>
  <div class="table-responsive"><table class="table table-hover">
    <thead><tr><?php if ($canManage): ?><th style="width:32px"><input class="form-check-input" type="checkbox" data-check-all=".pick" aria-label="Select all on this page"></th><?php endif; ?><th>Name</th><th>Reg. no.</th><th>Programme</th><th>Level</th><th>PIN</th><th class="text-end">Papers written</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <?php if ($canManage): ?><td><input class="form-check-input pick" type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" aria-label="Select <?= e($r['full_name']) ?>"></td><?php endif; ?>
        <td><div class="mon-cand"><?= passport($r, 'passport-xs') ?><div><a class="row-link" href="<?= e(url('admin/candidate.php', ['id' => $r['id']])) ?>"><?= e($r['full_name']) ?></a><?php if ($r['email'] || $r['phone']): ?><span class="sub"><?= e($r['email'] ?: $r['phone']) ?></span><?php endif; ?></div></div></td>
        <td class="tabular"><?= e($r['reg_no']) ?></td>
        <td class="small"><?= e($r['program']) ?><span class="sub"><?= e($r['department']) ?></span></td>
        <td class="small"><?= e($r['level']) ?><span class="sub"><?= e($r['semester']) ?></span></td>
        <td class="small"><?= $r['pin_issued_at'] ? '<span class="chip chip-ok chip-plain">Issued</span><span class="sub">' . e(format_datetime($r['pin_issued_at'], 'j M Y')) . '</span>' : '<span class="chip chip-warn chip-plain">No PIN</span>' ?></td>
        <td class="text-end tabular"><?= (int)$r['exams'] ? (int)$r['done'] . ' / ' . (int)$r['exams'] : '<span class="text-muted">none assigned</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="card-footer d-flex justify-content-between align-items-center"><span class="small text-muted">Showing <?= $p['offset'] + 1 ?>–<?= $p['offset'] + count($rows) ?> of <?= number_format($p['total']) ?></span><?= pagination_links($p) ?></div>
  <?php endif; ?>
</form>

<?php if ($canManage): ?>
<div class="modal fade" id="addModal" tabindex="-1" aria-labelledby="addTitle" aria-hidden="true"><div class="modal-dialog modal-lg"><form method="post" class="modal-content">
  <?= csrf_field() ?><input type="hidden" name="action" value="add">
  <div class="modal-header"><h2 class="modal-title h3" id="addTitle">Add candidate</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><div class="row g-3">
    <div class="col-md-6"><label class="form-label" for="a-reg">Registration number</label><input class="form-control" id="a-reg" name="reg_no" required></div>
    <div class="col-md-6"><label class="form-label" for="a-name">Full name</label><input class="form-control" id="a-name" name="full_name" required></div>
    <div class="col-md-6"><label class="form-label" for="a-email">Email</label><input class="form-control" type="email" id="a-email" name="email"></div>
    <div class="col-md-6"><label class="form-label" for="a-phone">Phone</label><input class="form-control" id="a-phone" name="phone"></div>
    <div class="col-md-6"><label class="form-label" for="a-prog">Programme</label><input class="form-control" id="a-prog" name="program" list="progList"></div>
    <div class="col-md-6"><label class="form-label" for="a-dept">Department</label><input class="form-control" id="a-dept" name="department" list="deptList"></div>
    <div class="col-md-6"><label class="form-label" for="a-level">Level</label><input class="form-control" id="a-level" name="level" list="levelList"></div>
    <div class="col-md-6"><label class="form-label" for="a-sem">Semester</label><input class="form-control" id="a-sem" name="semester" list="semList"></div>
    <div class="col-12"><label class="form-label">Assign to <span class="text-muted fw-normal">(optional)</span></label><?= $targetSelect('target', 'Nothing yet') ?></div>
  </div></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Add candidate</button></div>
</form></div></div>
<?php foreach (['progList' => 'program', 'deptList' => 'department', 'levelList' => 'level', 'semList' => 'semester'] as $lid => $f): ?>
<datalist id="<?= $lid ?>"><?php foreach ($distinct($f) as $v): ?><option value="<?= e($v) ?>"><?php endforeach; ?></datalist>
<?php endforeach; ?>

<div class="modal fade" id="importModal" tabindex="-1" aria-labelledby="importTitle" aria-hidden="true"><div class="modal-dialog"><form method="post" enctype="multipart/form-data" class="modal-content">
  <?= csrf_field() ?><input type="hidden" name="action" value="import">
  <div class="modal-header"><h2 class="modal-title h3" id="importTitle">Import candidates</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body">
    <p class="small">A CSV with a header row. Required: <code>reg_no</code>, <code>full_name</code>. Optional: <code>email, phone, program, department, level, semester, pin</code>. Leave <code>pin</code> out to print PIN slips from the system instead. Lists from the old system also work. <a href="?download=template">Download a template</a>.</p>
    <div class="mb-3"><label class="form-label" for="i-file">CSV file</label><input class="form-control" type="file" id="i-file" name="file" accept=".csv" required></div>
    <div class="mb-3"><label class="form-label">Assign everyone in the file to <span class="text-muted fw-normal">(optional)</span></label><?= $targetSelect('target', 'Nothing yet') ?></div>
    <div class="form-check"><input class="form-check-input" type="checkbox" id="i-upd" name="update_existing" value="1"><label class="form-check-label" for="i-upd">Update details of candidates who already exist</label></div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary"><?= icon('upload') ?>Import</button></div>
</form></div></div>

<div class="modal fade" id="photoModal" tabindex="-1" aria-labelledby="photoTitle" aria-hidden="true"><div class="modal-dialog"><form method="post" enctype="multipart/form-data" class="modal-content">
  <?= csrf_field() ?><input type="hidden" name="action" value="photos">
  <div class="modal-header"><h2 class="modal-title h3" id="photoTitle">Upload passport photos</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body">
    <p class="small">Select many photos at once. Name each file after the candidate's registration number: <code>BM-23-008.jpg</code> or <code>BM23008.jpg</code> for <strong>BM/23/008</strong>. JPG, PNG or WebP, under 2 MB each. A new photo replaces the old one.</p>
    <input class="form-control" type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required>
    <div class="form-text">The server accepts up to <?= (int)ini_get('max_file_uploads') ?> files per upload (<?= e((string)ini_get('post_max_size')) ?> in total). Upload larger sets in batches.</div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary"><?= icon('upload') ?>Upload</button></div>
</form></div></div>
<?php endif; ?>
<?php admin_end(); ?>
