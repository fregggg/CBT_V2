<?php
/** Edit one question. Changing the answer key prompts for a re-score. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('manage');

$s = db()->prepare('SELECT * FROM questions WHERE id = ?');
$s->execute([input_int('id')]);
$q = $s->fetch();
if (!$q) {
    flash('error', 'Question not found.');
    redirect('admin/exams.php');
}
$exam = ExamService::exam((int)$q['exam_id']);
$errors = [];

if (is_post()) {
    verify_csrf();
    $new = ['body' => (string)input('body'), 'correct' => strtoupper((string)input('correct'))];
    foreach (ExamService::LETTERS as $l) {
        $v = (string)input('option_' . strtolower($l));
        $new['option_' . strtolower($l)] = $v === '' ? null : $v;
    }
    if ($new['body'] === '') {
        $errors[] = 'Enter the question text.';
    }
    if ($new['option_a'] === null || $new['option_b'] === null) {
        $errors[] = 'Options A and B are required.';
    }
    if ($new['correct'] !== 'BONUS' && ($new['option_' . strtolower($new['correct'])] ?? null) === null) {
        $errors[] = 'The correct answer must be one of the options you filled in, or BONUS.';
    }
    // An option removed after candidates started would orphan their answers.
    $started = (int)db()->query("SELECT COUNT(*) FROM attempts WHERE exam_id = " . (int)$q['exam_id'] . " AND status <> 'assigned'")->fetchColumn();
    if ($started) {
        foreach (ExamService::LETTERS as $l) {
            $k = 'option_' . strtolower($l);
            if ($q[$k] !== null && $q[$k] !== '' && $new[$k] === null) {
                $errors[] = "Candidates have started this exam, so option $l cannot be removed.";
            }
        }
    }
    if (!empty($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK && !$errors) {
        try {
            store_question_image((int)$q['id'], $_FILES['image']['tmp_name'], (int)$_FILES['image']['size']);
        } catch (RuntimeException $e) {
            $errors[] = 'Picture: ' . $e->getMessage() . '.';
        }
    }
    if (input('remove_image') && !$errors) {
        db()->prepare('UPDATE questions SET image = NULL, image_ref = NULL WHERE id = ?')->execute([$q['id']]);
    }
    if (!$errors) {
        db()->prepare('UPDATE questions SET body = ?, option_a = ?, option_b = ?, option_c = ?, option_d = ?, option_e = ?, correct = ? WHERE id = ?')
            ->execute([$new['body'], $new['option_a'], $new['option_b'], $new['option_c'], $new['option_d'], $new['option_e'], $new['correct'], $q['id']]);
        audit('question_updated', 'Question #' . $q['id'] . ($q['correct'] !== $new['correct'] ? " answer {$q['correct']} → {$new['correct']}" : ''));
        if ($q['correct'] !== $new['correct'] && $started) {
            $n = ExamService::regradeExam((int)$q['exam_id']);
            flash('success', "Question saved. The answer changed, so $n submitted score(s) were recalculated.");
        } else {
            flash('success', 'Question saved.');
        }
        redirect('admin/exam.php', ['id' => $q['exam_id'], 'tab' => 'questions']);
    }
    $q = array_merge($q, $new);
}

admin_start('Edit question', 'exams', ['Papers' => url('admin/exams.php'), $exam['title'] => url('admin/exam.php', ['id' => $exam['id'], 'tab' => 'questions'])]);
page_head('Edit question', '<a href="' . e(url('admin/exam.php', ['id' => $exam['id'], 'tab' => 'questions'])) . '">' . e($exam['title']) . '</a>');
?>
<?php if ($errors): ?><div class="alert alert-danger"><?= implode('<br>', array_map('e', $errors)) ?></div><?php endif; ?>
<form method="post" enctype="multipart/form-data" class="card" style="max-width:860px"><div class="card-body">
  <?= csrf_field() ?>
  <div class="mb-3"><label class="form-label" for="body">Question</label><textarea class="form-control" id="body" name="body" rows="3" required><?= e($q['body']) ?></textarea></div>
  <div class="mb-4 p-3 rounded border bg-light">
    <label class="form-label" for="image">Picture <span class="text-muted fw-normal">(optional: a diagram, chart or photograph shown under the question)</span></label>
    <?php if ($src = question_image_url($q)): ?>
      <div class="d-flex align-items-start gap-3 mb-2"><img src="<?= e($src) ?>" alt="Question picture" class="q-thumb-lg">
        <div class="form-check"><input class="form-check-input" type="checkbox" id="ri" name="remove_image" value="1"><label class="form-check-label" for="ri">Remove this picture</label></div></div>
    <?php elseif ($q['image_ref']): ?>
      <div class="small text-warning-emphasis mb-2"><?= icon('alert') ?>The question file names a picture <code><?= e($q['image_ref']) ?></code> that has not been uploaded yet.</div>
    <?php endif; ?>
    <input class="form-control" type="file" id="image" name="image" accept="image/jpeg,image/png,image/webp,image/gif">
    <div class="form-text">JPG, PNG, GIF or WebP under 3 MB. A new picture replaces the current one.</div>
  </div>
  <?php foreach (ExamService::LETTERS as $l): $k = 'option_' . strtolower($l); ?>
    <div class="input-group mb-2">
      <span class="input-group-text fw-semibold" style="width:44px;justify-content:center"><?= $l ?></span>
      <input class="form-control" name="<?= $k ?>" value="<?= e($q[$k]) ?>" placeholder="<?= $l === 'E' || $l === 'D' || $l === 'C' ? 'Optional' : '' ?>" aria-label="Option <?= $l ?>">
    </div>
  <?php endforeach; ?>
  <div class="mt-3 mb-4" style="max-width:280px">
    <label class="form-label" for="correct">Correct answer</label>
    <select class="form-select" id="correct" name="correct">
      <?php foreach (array_merge(ExamService::LETTERS, ['BONUS']) as $l): ?><option value="<?= $l ?>"<?= $q['correct'] === $l ? ' selected' : '' ?>><?= $l === 'BONUS' ? 'BONUS – everyone gets the mark' : $l ?></option><?php endforeach; ?>
    </select>
  </div>
  <button class="btn btn-primary">Save question</button>
  <a class="btn btn-light" href="<?= e(url('admin/exam.php', ['id' => $exam['id'], 'tab' => 'questions'])) ?>">Cancel</a>
</div></form>
<?php admin_end(); ?>
