<?php
/** Grading scales for semester results: letter grades, the 4.00 grade-point scale, and the class of diploma. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('settings');

if (is_post()) {
    verify_csrf();
    if (input('action') === 'reset') {
        db()->exec("DELETE FROM settings WHERE name IN ('fr_letter_scale', 'fr_gpa_scale', 'fr_class_scale')");
        audit('final_grading_reset');
        flash('success', 'The standard scales are back in use.');
        redirect('admin/final_grading.php');
    }
    $letter = parse_grade_scale((string)input('letter'));
    $gpa = FinalResults::parseGpaScale((string)input('gpa'));
    $class = FinalResults::parseClassScale((string)input('class'));
    $bad = [];
    if (!$letter) {
        $bad[] = 'letter grades (write "70 A Excellent" per line, ending with a line that starts at 0)';
    }
    if (!$gpa) {
        $bad[] = '4.00 scale (write "75 A 4.00 Excellent" per line, ending with a line that starts at 0)';
    }
    if (!$class) {
        $bad[] = 'class of diploma (write "3.50 Distinction" per line, ending with "0 Fail")';
    }
    if ($bad) {
        flash('error', 'Nothing was saved. Check the ' . implode('; the ', $bad) . '.');
        redirect('admin/final_grading.php');
    }
    save_setting('fr_letter_scale', FinalResults::scaleText($letter, 'letter'));
    save_setting('fr_gpa_scale', FinalResults::scaleText($gpa, 'gpa4'));
    save_setting('fr_class_scale', FinalResults::scaleText($class, 'class'));
    audit('final_grading_updated');
    flash('success', 'Grading scales saved. Every semester result now uses them, including published ones.');
    redirect('admin/final_grading.php');
}

$range = function (array $bands, int $i, float $top = 100.0, int $dp = 0): string {
    $hi = $i === 0 ? $top : $bands[$i - 1]['min'] - ($dp ? 0.01 : 1);
    $f = function ($v) use ($dp) { return number_format($v, $dp); };
    return $f($bands[$i]['min']) . '–' . $f($hi);
};
admin_start('Grading scales', 'final', ['Semester results' => url('admin/final_results.php')]);
page_head('Grading scales', 'How scores become grades on semester results. A result uses either letter grades only, or grade points with GPA and CGPA.', '', 'Final results');
?>
<form method="post" class="row g-4">
  <?= csrf_field() ?>
  <div class="col-lg-4">
    <div class="card h-100"><div class="card-body">
      <h2 class="h3">Letter grades</h2>
      <p class="small text-muted">For results without CGPA, such as Basic Nursing courses. The lowest grade is a fail.</p>
      <textarea class="form-control font-monospace mb-3" name="letter" rows="7" aria-label="Letter grades"><?= e(FinalResults::scaleText(FinalResults::letterScale(), 'letter')) ?></textarea>
      <table class="table table-sm small mb-0"><thead><tr><th>Score</th><th>Grade</th><th>Remark</th></tr></thead><tbody>
        <?php $b = FinalResults::letterScale(); foreach ($b as $i => $x): ?><tr><td class="tabular"><?= e($range($b, $i)) ?></td><td><?= FinalResults::chip('letter', FinalResults::grade('letter', $x['min'])) ?></td><td><?= e($x['remark']) ?></td></tr><?php endforeach; ?>
      </tbody></table>
    </div></div>
  </div>
  <div class="col-lg-4">
    <div class="card h-100"><div class="card-body">
      <h2 class="h3">4.00 grade points</h2>
      <p class="small text-muted">For ND results with GPA and CGPA. Score, letter, grade points, remark. A course with 0 points is a fail.</p>
      <textarea class="form-control font-monospace mb-3" name="gpa" rows="10" aria-label="Grade points"><?= e(FinalResults::scaleText(FinalResults::gpaScale(), 'gpa4')) ?></textarea>
      <table class="table table-sm small mb-0"><thead><tr><th>Score</th><th>Grade</th><th class="text-end">Points</th><th>Remark</th></tr></thead><tbody>
        <?php $b = FinalResults::gpaScale(); foreach ($b as $i => $x): ?><tr><td class="tabular"><?= e($range($b, $i)) ?></td><td><?= FinalResults::chip('gpa4', FinalResults::grade('gpa4', $x['min'])) ?></td><td class="text-end tabular"><?= number_format($x['points'], 2) ?></td><td><?= e($x['remark']) ?></td></tr><?php endforeach; ?>
      </tbody></table>
    </div></div>
  </div>
  <div class="col-lg-4">
    <div class="card h-100"><div class="card-body">
      <h2 class="h3">Class of diploma</h2>
      <p class="small text-muted">Printed beside the CGPA. Lowest CGPA for each class.</p>
      <textarea class="form-control font-monospace mb-3" name="class" rows="6" aria-label="Class of diploma"><?= e(FinalResults::scaleText(FinalResults::classScale(), 'class')) ?></textarea>
      <table class="table table-sm small mb-0"><thead><tr><th>CGPA</th><th>Class</th></tr></thead><tbody>
        <?php $b = FinalResults::classScale(); foreach ($b as $i => $x): ?><tr><td class="tabular"><?= e($range($b, $i, 4.0, 2)) ?></td><td><?= e($x['name']) ?></td></tr><?php endforeach; ?>
      </tbody></table>
    </div></div>
  </div>
  <div class="col-12 d-flex gap-2">
    <button class="btn btn-primary">Save scales</button>
    <button class="btn btn-light" name="action" value="reset" data-confirm="Go back to the standard scales (NBTE 4.00 scale)?">Use the standard scales</button>
  </div>
</form>
<?php admin_end(); ?>
