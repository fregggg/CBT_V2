<?php
/**
 * Final (semester) results: the results the Exam Office uploads for students to check on the
 * result portal. Each result has its own grading (letter grades only, or the 4.00 CGPA scale)
 * and its own way in (scratch card, or open with matric number and surname).
 */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('results');
$pdo = db();

if (is_post()) {
    verify_csrf();
    $title = trim((string)input('title'));
    $scheme = array_key_exists(input('scheme'), FinalResults::SCHEMES) ? (string)input('scheme') : 'letter';
    $access = array_key_exists(input('access'), FinalResults::ACCESS) ? (string)input('access') : 'card';
    if ($title === '') {
        flash('error', 'Give the result a title, e.g. "Basic Nursing Year 2, First Semester 2025/2026".');
        redirect('admin/final_results.php');
    }
    $pdo->prepare('INSERT INTO result_batches (title, session, semester, program, level, scheme, access, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([mb_substr($title, 0, 200), trim((string)input('session')) ?: null, trim((string)input('semester')) ?: null,
                   trim((string)input('program')) ?: null, trim((string)input('level')) ?: null, $scheme, $access,
                   trim((string)input('note')) ?: null, current_admin()['id']]);
    $id = (int)$pdo->lastInsertId();
    audit('final_result_created', "Result #$id: $title ($scheme, $access)");
    flash('success', 'Result created. Now upload the grades.');
    redirect('admin/final_result.php', ['id' => $id, 'tab' => 'upload']);
}

$where = [];
$args = [];
if (input('q') !== '') {
    $where[] = '(b.title LIKE ? OR b.program LIKE ? OR b.session LIKE ?)';
    array_push($args, '%' . input('q') . '%', '%' . input('q') . '%', '%' . input('q') . '%');
}
foreach (['program', 'session', 'scheme'] as $f) {
    if (input($f) !== '') {
        $where[] = "b.$f = ?";
        $args[] = input($f);
    }
}
if (input('status') === 'published') {
    $where[] = 'b.published = 1';
} elseif (input('status') === 'hidden') {
    $where[] = 'b.published = 0';
}
$s = $pdo->prepare('SELECT b.*,
        (SELECT COUNT(*) FROM result_courses c WHERE c.batch_id = b.id) AS courses,
        (SELECT COUNT(DISTINCT s.reg_no) FROM result_scores s WHERE s.batch_id = b.id) AS students
    FROM result_batches b' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY b.created_at DESC, b.id DESC');
$s->execute($args);
$batches = $s->fetchAll();

$distinct = function (string $sql): array {
    $v = db()->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    return array_combine($v, $v) ?: [];
};
$programs = $distinct("SELECT DISTINCT program FROM candidates WHERE program IS NOT NULL AND program <> '' UNION SELECT DISTINCT program FROM result_batches WHERE program IS NOT NULL AND program <> '' ORDER BY 1");
$levels = $distinct("SELECT DISTINCT level FROM candidates WHERE level IS NOT NULL AND level <> '' UNION SELECT DISTINCT level FROM result_batches WHERE level IS NOT NULL AND level <> '' ORDER BY 1");
$sessions = $distinct("SELECT DISTINCT session FROM result_batches WHERE session IS NOT NULL AND session <> '' ORDER BY 1 DESC");
$totals = $pdo->query('SELECT COUNT(*) AS n, COALESCE(SUM(published), 0) AS pub FROM result_batches')->fetch();
$checks = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'result_checked' AND created_at > (NOW() - INTERVAL 30 DAY)")->fetchColumn();
$cards = admin_can('cards') ? $pdo->query('SELECT COUNT(*) AS n, COALESCE(SUM(uses > 0), 0) AS used FROM scratch_cards WHERE disabled = 0')->fetch() : null;
$y = (int)date('Y');
$thisSession = (int)date('n') >= 9 ? $y . '/' . ($y + 1) : ($y - 1) . '/' . $y;

$portal = rtrim((string)(config('base_url') ?: ((is_https() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '') . url(''))), '/') . '/result.php';
admin_start('Semester results', 'final');
page_head('Semester results',
    'Final results uploaded by the Exam Office. Students check them on the result portal at <a href="' . e(url('result.php')) . '" target="_blank" rel="noopener">' . e($portal) . '</a>.',
    (admin_can('settings') ? '<a class="btn btn-light" href="' . e(url('admin/final_grading.php')) . '">' . icon('settings') . 'Grading scales</a>' : '')
    . '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newBatch">' . icon('plus') . 'New result</button>', 'Final results');
?>
<div class="row g-3 mb-4">
  <div class="col-6 col-lg-3"><?= stat_tile('Results', (string)$totals['n'], 'scroll', '', 'uploaded') ?></div>
  <div class="col-6 col-lg-3"><?= stat_tile('Published', (string)$totals['pub'], 'award', 'green', 'students can check them') ?></div>
  <div class="col-6 col-lg-3"><?= stat_tile('Checks', (string)$checks, 'eye', '', 'in the last 30 days') ?></div>
  <div class="col-6 col-lg-3"><?= $cards ? stat_tile('Scratch cards', (string)$cards['n'], 'card', '', $cards['used'] . ' used', url('admin/scratch_cards.php')) : stat_tile('Portal', 'result.php', 'card', '', 'student result checker') ?></div>
</div>
<?php
render_filters([
    'q'       => ['label' => 'Search', 'type' => 'search', 'placeholder' => 'Title, programme or session'],
    'program' => ['label' => 'Programme', 'options' => $programs, 'col' => 'col-6 col-md-2'],
    'session' => ['label' => 'Session', 'options' => $sessions, 'col' => 'col-6 col-md-2'],
    'scheme'  => ['label' => 'Grading', 'options' => ['letter' => 'Letter grades', 'gpa4' => 'CGPA 4.00'], 'col' => 'col-6 col-md-2'],
    'status'  => ['label' => 'Status', 'options' => ['published' => 'Published', 'hidden' => 'Not published'], 'col' => 'col-6 col-md-2'],
]);
?>
<div class="card">
  <?php if (!$batches): ?>
    <div class="empty"><?= icon('scroll') ?><div class="title">No semester results yet</div><div>Create a result for a class and semester, then upload its broadsheet from Excel.</div></div>
  <?php else: ?>
  <div class="table-responsive"><table class="table table-hover mb-0">
    <thead><tr><th>Result</th><th>Programme · Level</th><th>Grading</th><th>Students check with</th><th class="text-end">Courses</th><th class="text-end">Students</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($batches as $b): ?>
      <tr>
        <td><a class="row-link" href="<?= e(url('admin/final_result.php', ['id' => $b['id']])) ?>"><?= e($b['title']) ?></a><span class="sub"><?= e(trim(($b['semester'] ?: '') . ($b['session'] ? ' · ' . $b['session'] : ''), ' ·')) ?: '&nbsp;' ?></span></td>
        <td class="small"><?= e($b['program'] ?: '—') ?><span class="sub"><?= e($b['level'] ?: '') ?></span></td>
        <td><?= $b['scheme'] === 'gpa4' ? '<span class="chip chip-info chip-plain">CGPA 4.00</span>' : '<span class="chip chip-plain">Letter grades</span>' ?></td>
        <td class="small"><?= $b['access'] === 'open' ? icon('users') . ' Matric no. + surname' : icon('card') . ' Scratch card' ?></td>
        <td class="text-end tabular"><?= (int)$b['courses'] ?></td>
        <td class="text-end tabular"><?= (int)$b['students'] ?></td>
        <td><?= (int)$b['published'] ? '<span class="chip chip-ok">Published</span>' : '<span class="chip">Not published</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<div class="modal fade" id="newBatch" tabindex="-1" aria-labelledby="nbTitle" aria-hidden="true"><div class="modal-dialog modal-lg"><form method="post" class="modal-content">
  <?= csrf_field() ?>
  <div class="modal-header"><h2 class="modal-title h3" id="nbTitle">New semester result</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body">
    <div class="row g-3">
      <div class="col-12"><label class="form-label" for="nb-t">Title</label><input class="form-control" id="nb-t" name="title" required maxlength="200" placeholder="e.g. ND II Nursing, First Semester 2025/2026"></div>
      <div class="col-md-6"><label class="form-label" for="nb-p">Programme</label><input class="form-control" id="nb-p" name="program" list="dl-prog" placeholder="e.g. Basic Nursing"></div>
      <div class="col-md-6"><label class="form-label" for="nb-l">Level</label><input class="form-control" id="nb-l" name="level" list="dl-level" placeholder="e.g. Year 2 or ND II"></div>
      <div class="col-md-6"><label class="form-label" for="nb-s">Session</label><input class="form-control" id="nb-s" name="session" value="<?= e($thisSession) ?>" placeholder="2025/2026"></div>
      <div class="col-md-6"><label class="form-label" for="nb-m">Semester</label><input class="form-control" id="nb-m" name="semester" list="dl-sem" value="First Semester"></div>
      <div class="col-12">
        <label class="form-label">Grading</label>
        <div class="choice-grid">
          <label class="choice"><input type="radio" name="scheme" value="letter" checked><span><b>Letter grades only</b><small>A, B, C, D … per course. No grade points and no CGPA. For example Basic Nursing courses such as FON221TC.</small></span></label>
          <label class="choice"><input type="radio" name="scheme" value="gpa4"><span><b>CGPA on a 4.00 scale</b><small>Grade points × course units, GPA for the semester and a cumulative CGPA with the class of diploma. For ND programmes.</small></span></label>
        </div>
      </div>
      <div class="col-12">
        <label class="form-label">Students check this result with</label>
        <div class="choice-grid">
          <label class="choice"><input type="radio" name="access" value="card" checked><span><b>A scratch card</b><small>Card serial number and PIN. Each card works for one student only.</small></span></label>
          <label class="choice"><input type="radio" name="access" value="open"><span><b>Open</b><small>Free: matric number and surname. No card needed.</small></span></label>
        </div>
      </div>
      <div class="col-12"><label class="form-label" for="nb-n">Note on every statement <span class="text-muted fw-normal">(optional)</span></label><input class="form-control" id="nb-n" name="note" maxlength="500" placeholder="e.g. Students with carry-over courses should register them at the start of next semester."></div>
    </div>
    <div class="small text-muted mt-3">Students cannot see the result until ICT publishes it.</div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Create and upload grades</button></div>
</form></div></div>
<datalist id="dl-prog"><?php foreach ($programs as $p): ?><option value="<?= e($p) ?>"><?php endforeach; ?></datalist>
<datalist id="dl-level"><?php foreach ($levels as $l): ?><option value="<?= e($l) ?>"><?php endforeach; ?></datalist>
<datalist id="dl-sem"><option value="First Semester"><option value="Second Semester"><option value="Third Semester"></datalist>
<?php admin_end(); ?>
