<?php
/**
 * Statements of result for one semester result, exactly as students see them on the result
 * portal: one student (reg=...) or the whole class, one page each, ready to print.
 */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('results');

$batch = FinalResults::batch(input_int('id'));
if (!$batch) {
    flash('error', 'Result not found.');
    redirect('admin/final_results.php');
}
$reg = FinalResults::normReg((string)input('reg'));
if ($reg !== '') {
    $regs = [$reg];
} else {
    $s = db()->prepare('SELECT DISTINCT reg_no FROM result_scores WHERE batch_id = ?');
    $s->execute([(int)$batch['id']]);
    $regs = $s->fetchAll(PDO::FETCH_COLUMN);
    natcasesort($regs);
}
$statements = [];
foreach ($regs as $r) {
    if ($st = FinalResults::statement($batch, $r)) {
        $statements[] = $st;
    }
}
audit('final_statements_printed', 'Result #' . $batch['id'] . ': ' . ($reg !== '' ? $reg : count($statements) . ' student(s)'));

html_head('Statements of result', 'slip-page');
?>
<div class="slips-bar no-print">
  <div><strong>Statement<?= count($statements) === 1 ? '' : 's' ?> of result</strong> · <?= e($batch['title']) ?> · <?= count($statements) ?> student(s)</div>
  <div class="d-flex gap-2">
    <?php if ($statements): ?><button class="btn btn-primary" onclick="window.print()"><?= icon('printer') ?>Print<?= count($statements) > 1 ? ' all' : '' ?></button><?php endif; ?>
    <a class="btn btn-light" href="<?= e(url('admin/final_result.php', ['id' => $batch['id']])) ?>">Back</a>
  </div>
</div>
<?php if (!$statements): ?>
  <main class="doc-sheet text-center text-muted py-5">No grades<?= $reg !== '' ? ' for ' . e($reg) : '' ?> in this result yet.</main>
<?php endif; ?>
<?php foreach ($statements as $st) {
    echo FinalResults::renderStatement($st);
} ?>
</body></html>
