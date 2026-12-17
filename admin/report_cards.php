<?php
/**
 * Student report cards: one printable page per student with every paper written (in a sitting,
 * or in total), the score, grade and result of each, the average and an overall remark.
 * Choose a sitting and a class, then print them all at once (each card starts a new page).
 */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('results');
$pdo = db();

$sittings = $pdo->query('SELECT id, title FROM sittings ORDER BY COALESCE(scheduled_for, created_at) DESC, id DESC')->fetchAll();
$sittingId = input_int('sitting');
$sitting = $sittingId ? ExamService::sitting($sittingId) : null;
$examId = $sitting ? 0 : input_int('exam');
$candidateId = input_int('candidate');

// Which papers count.
if ($sitting) {
    $s = $pdo->prepare('SELECT id FROM exams WHERE sitting_id = ? ORDER BY sitting_position, id');
    $s->execute([$sittingId]);
    $paperIds = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
} else {
    $paperIds = null; // every paper the student has written
}

// Which students: those with at least one submitted paper in scope, narrowed by the filters.
$where = ["EXISTS (SELECT 1 FROM attempts a WHERE a.candidate_id = c.id AND a.status = 'submitted'"
    . ($paperIds !== null ? ' AND a.exam_id IN (' . (implode(',', $paperIds) ?: '0') . ')' : '')
    . ($examId ? ' AND a.exam_id = ' . $examId : '') . ')'];
$args = [];
foreach (['program', 'level', 'department'] as $f) {
    if (input($f) !== '') {
        $where[] = "c.$f = ?";
        $args[] = input($f);
    }
}
if ($candidateId) {
    $where[] = 'c.id = ?';
    $args[] = $candidateId;
}
if (input('q') !== '') {
    $where[] = '(c.full_name LIKE ? OR c.reg_no LIKE ?)';
    array_push($args, '%' . input('q') . '%', '%' . input('q') . '%');
}
$s = $pdo->prepare('SELECT c.* FROM candidates c WHERE ' . implode(' AND ', $where) . ' ORDER BY c.reg_no LIMIT 500');
$s->execute($args);
$students = $s->fetchAll();

// Their papers.
$papers = [];
if ($students) {
    $ids = implode(',', array_map(function ($c) { return (int)$c['id']; }, $students));
    $sql = "SELECT a.candidate_id, a.status, a.correct_count, a.total_count, a.score_percent, a.submitted_at,
                   e.id AS exam_id, e.title, e.code, e.pass_mark, e.show_result, e.sitting_position
            FROM attempts a JOIN exams e ON e.id = a.exam_id
            WHERE a.candidate_id IN ($ids)"
        . ($paperIds !== null ? ' AND a.exam_id IN (' . (implode(',', $paperIds) ?: '0') . ')' : " AND a.status = 'submitted'")
        . ' ORDER BY e.sitting_position, a.submitted_at, e.title';
    foreach ($pdo->query($sql) as $row) {
        $papers[(int)$row['candidate_id']][] = $row;
    }
}

$distinct = function (string $f) use ($pdo): array {
    $v = $pdo->query("SELECT DISTINCT $f FROM candidates WHERE $f IS NOT NULL AND $f <> '' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    return array_combine($v, $v) ?: [];
};
$fmt = function ($p) { return rtrim(rtrim(number_format((float)$p, 1), '0'), '.'); };
$scopeTitle = $sitting ? $sitting['title'] : ($examId && ($x = ExamService::exam($examId)) ? 'Students who wrote ' . $x['title'] : 'All papers written');

if ($students) {
    audit('report_cards_printed', count($students) . ' student(s): ' . $scopeTitle);
}
html_head('Report cards', 'slip-page');
?>
<div class="slips-bar no-print">
  <div><strong>Report cards</strong> · <?= e($scopeTitle) ?> · <?= count($students) ?> student(s)</div>
  <div class="d-flex gap-2">
    <?php if ($students): ?><button class="btn btn-primary" onclick="window.print()"><?= icon('printer') ?>Print all</button><?php endif; ?>
    <a class="btn btn-light" href="<?= e(url($sitting ? 'admin/sitting.php' : 'admin/results.php', $sitting ? ['id' => $sittingId, 'tab' => 'results'] : ($examId ? ['exam' => $examId] : []))) ?>">Back</a>
  </div>
</div>

<form class="rc-filters no-print" method="get">
  <div><label class="form-label" for="f-s">Papers</label>
    <select class="form-select form-select-sm" id="f-s" name="sitting">
      <option value="">All papers written</option>
      <?php foreach ($sittings as $si): ?><option value="<?= (int)$si['id'] ?>"<?= $sittingId === (int)$si['id'] ? ' selected' : '' ?>>Sitting: <?= e($si['title']) ?></option><?php endforeach; ?>
    </select></div>
  <div><label class="form-label" for="f-p">Programme</label><select class="form-select form-select-sm" id="f-p" name="program"><option value="">All</option><?php foreach ($distinct('program') as $v): ?><option<?= input('program') === $v ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label" for="f-l">Level</label><select class="form-select form-select-sm" id="f-l" name="level"><option value="">All</option><?php foreach ($distinct('level') as $v): ?><option<?= input('level') === $v ? ' selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></div>
  <div><label class="form-label" for="f-q">Student</label><input class="form-control form-control-sm" id="f-q" name="q" value="<?= e(input('q')) ?>" placeholder="Name or matric no."></div>
  <?php if ($examId): ?><input type="hidden" name="exam" value="<?= $examId ?>"><?php endif; ?>
  <div class="align-self-end"><button class="btn btn-primary btn-sm">Show</button></div>
</form>

<?php if (!$students): ?>
  <main class="doc-sheet text-center text-muted py-5">No student matches: nobody in this group has a submitted paper<?= $sitting ? ' in this sitting' : '' ?>.</main>
<?php endif; ?>

<?php foreach ($students as $c):
    $rows = $papers[(int)$c['id']] ?? [];
    $done = array_values(array_filter($rows, function ($r) { return $r['status'] === 'submitted'; }));
    $avg = $done ? array_sum(array_map(function ($r) { return (float)$r['score_percent']; }, $done)) / count($done) : null;
    $failed = array_filter($done, function ($r) { return (float)$r['score_percent'] < (float)$r['pass_mark']; });
    $missing = count($rows) - count($done);
    $provisional = (bool)array_filter($done, function ($r) { return (int)$r['show_result'] !== 1; });
    $overall = grade_for($avg);
    if ($missing) {
        $verdict = ['bad', 'Incomplete: ' . $missing . ' paper(s) not written'];
    } elseif ($failed) {
        $verdict = ['bad', 'Did not pass ' . count($failed) . ' of ' . count($done) . ' paper(s)'];
    } else {
        $verdict = ['ok', 'Passed ' . (count($done) === 1 ? 'the paper' : 'all ' . count($done) . ' papers')];
    }
    ?>
<main class="doc-sheet report-card">
  <header class="rs-head">
    <?= logo_badge() ?>
    <div class="flex-grow-1">
      <div class="inst"><?= e(setting('institution_name')) ?></div>
      <div class="motto"><?= e(setting('motto', 'Learning and Caring for Humanity')) ?></div>
      <div class="doc">Student Report Card<?= $sitting ? ' · ' . e($sitting['title']) : '' ?></div>
    </div>
    <?= passport($c, 'passport-md') ?>
  </header>

  <section class="ds-info">
    <div class="wide"><span>Student</span><b class="text-uppercase"><?= e($c['full_name']) ?></b></div>
    <div><span>Matric No.</span><b><?= e($c['reg_no']) ?></b></div>
    <div><span>Programme</span><b><?= e($c['program'] ?: '—') ?></b></div>
    <div><span>Department</span><b><?= e($c['department'] ?: '—') ?></b></div>
    <div><span>Level · Semester</span><b><?= e(trim(($c['level'] ?: '—') . ($c['semester'] ? ' · ' . $c['semester'] : ''))) ?></b></div>
  </section>

  <table class="ds-table">
    <thead><tr><th class="num">S/N</th><th>Paper</th><th>Date written</th><th class="num">Correct</th><th class="num">Score</th><th class="mid">Grade</th><th>Remark</th><th>Result</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $i => $r): $isDone = $r['status'] === 'submitted'; $g = grade_for($isDone ? $r['score_percent'] : null); $ok = $isDone && (float)$r['score_percent'] >= (float)$r['pass_mark']; ?>
      <tr>
        <td class="num"><?= $i + 1 ?></td>
        <td><?= e($r['title']) ?><?= $r['code'] ? ' <span class="text-muted">(' . e($r['code']) . ')</span>' : '' ?></td>
        <td class="nowrap"><?= $isDone ? e(format_datetime($r['submitted_at'], 'j M Y')) : '—' ?></td>
        <?php if ($isDone): ?>
          <td class="num"><?= (int)$r['correct_count'] ?>/<?= (int)$r['total_count'] ?></td>
          <td class="num fw-semibold"><?= e($fmt($r['score_percent'])) ?>%</td>
          <td class="mid"><?= grade_chip($r['score_percent']) ?></td>
          <td class="nowrap"><?= e($g['remark']) ?></td>
          <td class="<?= $ok ? 'ok' : 'bad' ?>"><?= $ok ? 'Pass' : 'Fail' ?></td>
        <?php else: ?>
          <td colspan="5" class="text-muted fst-italic">Not written</td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr>
      <td></td><td colspan="3"><b>Average of <?= count($done) ?> paper(s)</b></td>
      <td class="num"><b><?= $avg !== null ? e($fmt($avg)) . '%' : '—' ?></b></td>
      <td class="mid"><?= grade_chip($avg) ?></td>
      <td><?= e($overall['remark']) ?></td><td></td>
    </tr></tfoot>
  </table>

  <section class="rc-verdict <?= $verdict[0] ?>">
    <b><?= e($verdict[1]) ?></b>
    <?php if ($provisional): ?><span class="ds-status">Provisional<small>some results are not yet published to students</small></span><?php endif; ?>
  </section>

  <section class="ds-sign two">
    <?php foreach (['Exam Officer', 'Head of Exam Office'] as $role): ?>
      <div><div class="line"></div><b><?= e($role) ?></b><div class="sub">Name, signature and date</div></div>
    <?php endforeach; ?>
  </section>

  <footer class="rs-foot">
    <div>Printed <?= e(date('j M Y, g:i a')) ?></div>
    <div class="text-end">Grades: <?= e(implode(', ', array_map(function ($b) use ($fmt) { return $b['letter'] . ' ' . $fmt($b['min']) . '+'; }, grade_scale()))) ?></div>
  </footer>
</main>
<?php endforeach; ?>
</body></html>
