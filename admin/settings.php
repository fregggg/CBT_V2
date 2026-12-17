<?php
/** Institution name, logo and candidate-facing text. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('settings');

if (is_post()) {
    verify_csrf();
    foreach (['institution_name', 'motto', 'portal_title', 'support_note'] as $k) {
        save_setting($k, mb_substr((string)input($k), 0, 300));
    }
    $scaleText = trim((string)input('grade_scale'));
    if ($scaleText !== '') {
        $bands = parse_grade_scale($scaleText);
        if (!$bands) {
            flash('error', 'The grading scale was not saved: write one grade per line as "70 A Excellent", and include a line that starts at 0.');
            redirect('admin/settings.php');
        }
        save_setting('grade_scale', implode("\n", array_map(function ($b) { return rtrim(rtrim(number_format($b['min'], 2, '.', ''), '0'), '.') . ' ' . $b['letter'] . ' ' . $b['remark']; }, $bands)));
    }
    if (!empty($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
        $info = @getimagesize($_FILES['logo']['tmp_name']);
        $types = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'];
        if (!$info || !isset($types[$info[2]]) || $_FILES['logo']['size'] > 2 * 1024 * 1024) {
            flash('error', 'The logo must be a PNG, JPG or WebP image under 2 MB.');
            redirect('admin/settings.php');
        }
        $name = 'logo-' . date('YmdHis') . '.' . $types[$info[2]];
        move_uploaded_file($_FILES['logo']['tmp_name'], APP_ROOT . '/assets/uploads/' . $name);
        save_setting('logo_file', $name);
    }
    audit('settings_updated');
    flash('success', 'Settings saved.');
    redirect('admin/settings.php');
}

admin_start('Settings', 'settings');
page_head('Settings', 'Shown on the sign-in pages, exam screens and printouts.', '', 'Administration');
?>
<form method="post" enctype="multipart/form-data" class="card" style="max-width:720px"><div class="card-body">
  <?= csrf_field() ?>
  <div class="mb-3"><label class="form-label" for="in">Institution name</label><input class="form-control" id="in" name="institution_name" value="<?= e(setting('institution_name')) ?>" required></div>
  <div class="mb-3"><label class="form-label" for="mo">Motto</label><input class="form-control" id="mo" name="motto" value="<?= e(setting('motto', 'Learning and Caring for Humanity')) ?>"></div>
  <div class="mb-3"><label class="form-label" for="pt">Portal title</label><input class="form-control" id="pt" name="portal_title" value="<?= e(setting('portal_title')) ?>"></div>
  <div class="mb-3"><label class="form-label" for="sn">Note under the candidate sign-in form</label><input class="form-control" id="sn" name="support_note" value="<?= e(setting('support_note')) ?>"></div>
  <div class="mb-4">
    <label class="form-label" for="gs">Grading scale</label>
    <div class="row g-3">
      <div class="col-sm-6"><textarea class="form-control font-monospace" id="gs" name="grade_scale" rows="7"><?= e(setting('grade_scale', DEFAULT_GRADE_SCALE)) ?></textarea></div>
      <div class="col-sm-6"><table class="table table-sm small mb-0"><thead><tr><th>Score</th><th>Grade</th><th>Remark</th></tr></thead><tbody>
        <?php $prev = null; foreach (grade_scale() as $b): ?><tr><td class="tabular"><?= e(rtrim(rtrim(number_format($b['min'], 2), '0'), '.')) ?><?= $prev === null ? '–100' : '–' . e(rtrim(rtrim(number_format($prev - 0.01, 2), '0'), '.')) ?>%</td><td><?= grade_chip($b['min']) ?></td><td><?= e($b['remark']) ?></td></tr><?php $prev = $b['min']; endforeach; ?>
      </tbody></table></div>
    </div>
    <div class="form-text">One grade per line: the lowest score for the grade, the letter, then the remark, e.g. <code>70 A Excellent</code>. The last line must start at 0. Grades appear on results, result slips, Excel downloads, result sheets and report cards. Pass or fail still follows each paper's pass mark.</div>
  </div>
  <div class="mb-4">
    <label class="form-label" for="logo">Logo</label>
    <div class="d-flex align-items-center gap-3">
      <?php if ($logo = logo_url()): ?><img src="<?= e($logo) ?>" alt="Current logo" style="width:64px;height:64px;object-fit:contain;border:1px solid var(--line);border-radius:8px;padding:4px"><?php endif; ?>
      <input class="form-control" type="file" id="logo" name="logo" accept="image/png,image/jpeg,image/webp">
    </div>
    <div class="form-text">PNG, JPG or WebP, under 2 MB. A square image works best.</div>
  </div>
  <button class="btn btn-primary">Save settings</button>
</div></form>
<?php admin_end(); ?>
