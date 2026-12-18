<?php
/**
 * The result portal: students check a published semester result with their matric number and
 * either a scratch card (serial number and PIN) or, when the Exam Office leaves the result open,
 * their surname. Showing the statement again within 30 minutes does not use another check.
 */
require __DIR__ . '/app/bootstrap.php';

const RESULT_VIEW_SECONDS = 1800;
$pdo = db();
$published = $pdo->query("SELECT * FROM result_batches WHERE published = 1 ORDER BY published_at DESC, id DESC")->fetchAll();
$byId = array_column($published, null, 'id');

if (is_post() && input('action') === 'leave') {
    verify_csrf();
    unset($_SESSION['result_view']);
    redirect('result.php');
}

// ---------------------------------------------------------------- a statement already opened
$view = $_SESSION['result_view'] ?? null;
if ($view && ($view['until'] ?? 0) > time() && isset($byId[$view['batch']]) && !is_post()) {
    $st = FinalResults::statement($byId[$view['batch']], $view['reg']);
    if ($st) {
        $card = null;
        if (!empty($view['card'])) {
            $s = $pdo->prepare('SELECT serial, uses, max_uses FROM scratch_cards WHERE id = ?');
            $s->execute([(int)$view['card']]);
            $card = $s->fetch() ?: null;
        }
        html_head('Statement of result', 'slip-page');
        ?>
<div class="slips-bar no-print result-bar">
  <div class="d-flex align-items-center gap-2"><?= logo_badge() ?><div class="lh-sm"><strong><?= e(setting('institution_name')) ?></strong><div class="small" style="opacity:.75">Result portal<?= $card ? ' · Card ' . e($card['serial']) . ': ' . max(0, (int)$card['max_uses'] - (int)$card['uses']) . ' of ' . (int)$card['max_uses'] . ' checks left' : '' ?></div></div></div>
  <div class="d-flex gap-2">
    <button class="btn btn-primary" onclick="window.print()"><?= icon('printer') ?>Print</button>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="leave"><button class="btn btn-light"><?= icon('logout') ?>Done</button></form>
  </div>
</div>
<?= FinalResults::renderStatement($st, ['printed' => 'Checked online']) ?>
<p class="text-center small text-muted no-print mb-4">This page closes by itself after 30 minutes. Opening it again within that time does not use another check of your card.</p>
</body></html>
<?php
        exit;
    }
}
if ($view && !is_post()) {
    unset($_SESSION['result_view']);
}

// ---------------------------------------------------------------- checking a result
$error = '';
$reg = '';
$batchId = (int)(count($published) === 1 ? $published[0]['id'] : 0);
if (is_post()) {
    verify_csrf();
    $reg = FinalResults::normReg((string)input('reg_no'));
    $batchId = input_int('batch');
    $batch = $byId[$batchId] ?? null;
    try {
        if (too_many_attempts('result_check', 60)) {
            throw new RuntimeException('Too many unsuccessful checks from this network. Please wait 15 minutes and try again.');
        }
        if ($reg !== '' && too_many_attempts('result_check', 8, 15, $reg)) {
            throw new RuntimeException('Too many unsuccessful checks for this matric number. Wait 15 minutes, then try again carefully.');
        }
        if (!$batch) {
            throw new RuntimeException('Choose the result you want to check.');
        }
        if ($reg === '') {
            throw new RuntimeException('Enter your matric number.');
        }
        $s = $pdo->prepare('SELECT COUNT(*) AS n, MAX(full_name) AS name FROM result_scores WHERE batch_id = ? AND reg_no = ?');
        $s->execute([$batchId, $reg]);
        $found = $s->fetch();
        $sheetName = (string)$found['name'];
        if (!(int)$found['n']) {
            throw new RuntimeException("No result was found for $reg in \"{$batch['title']}\". Check your matric number and the result you chose. If they are right, see the Exam Office.");
        }
        $cardId = null;
        $serial = '';
        if ($batch['access'] === 'open') {
            $c = $pdo->prepare('SELECT full_name FROM candidates WHERE reg_no = ?');
            $c->execute([$reg]);
            $names = trim((string)$c->fetchColumn() . ' ' . (string)$sheetName);
            if (!FinalResults::nameMatches($names, (string)input('surname'))) {
                throw new RuntimeException('The surname does not match the matric number. Write your surname as it appears in the college records.');
            }
        } else {
            if (trim((string)input('serial')) === '' || trim((string)input('pin')) === '') {
                throw new RuntimeException('Enter the serial number and PIN printed on your scratch card.');
            }
            $card = FinalResults::useCard((string)input('serial'), (string)input('pin'), $reg, $batchId);
            $cardId = (int)$card['id'];
            $serial = $card['serial'];
        }
        session_regenerate_id(true);
        $_SESSION['result_view'] = ['reg' => $reg, 'batch' => $batchId, 'card' => $cardId, 'until' => time() + RESULT_VIEW_SECONDS];
        audit('result_checked', "$reg · result #$batchId" . ($serial ? " · card $serial" : ' · open'), 'system');
        redirect('result.php');
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
        audit('result_check_failed', $reg !== '' ? $reg : 'no matric', 'system');
    }
}

auth_start('Result checker', 'Check your semester result',
    'See your grades for every course, and your GPA and CGPA where your programme uses them. Print your statement of result.', [
        ['card', 'Use the scratch card from the Exam Office, or your surname where a result is open'],
        ['award', 'Grades, carry-over courses, GPA and CGPA'],
        ['printer', 'Print or save your statement of result'],
    ]);
?>
<div class="eyebrow">Result portal</div>
<h2>Check your result</h2>
<?php if (!$published): ?>
  <p class="lead-sm">No result has been published yet. The Exam Office will announce when results are ready.</p>
<?php else: ?>
<p class="lead-sm">Choose the result, then enter your matric number<span class="need-card"> and the details on your scratch card</span><span class="need-open d-none"> and your surname</span>.</p>
<?php render_flashes(); ?>
<?php if ($error): ?><div class="alert alert-danger d-flex gap-2"><?= icon('alert', 'mt-1') ?><div><?= e($error) ?></div></div><?php endif; ?>
<form method="post" autocomplete="off" novalidate id="checkForm">
  <?= csrf_field() ?>
  <label class="form-label" for="batch">Result</label>
  <select class="form-select form-select-lg mb-3" id="batch" name="batch" required>
    <?php if (count($published) > 1): ?><option value="">Choose…</option><?php endif; ?>
    <?php foreach ($published as $b): ?>
      <option value="<?= (int)$b['id'] ?>" data-access="<?= e($b['access']) ?>"<?= $batchId === (int)$b['id'] ? ' selected' : '' ?>><?= e($b['title']) ?></option>
    <?php endforeach; ?>
  </select>
  <label class="form-label" for="reg_no">Matric number</label>
  <input class="form-control form-control-lg mb-3" id="reg_no" name="reg_no" value="<?= e($reg) ?>" placeholder="e.g. BM/24/001" required spellcheck="false" autocapitalize="characters">
  <div class="need-card">
    <label class="form-label" for="serial">Card serial number</label>
    <input class="form-control form-control-lg mb-3 font-monospace" id="serial" name="serial" value="<?= e((string)input('serial')) ?>" placeholder="RC26-0000-0000" spellcheck="false" autocapitalize="characters">
    <label class="form-label" for="pin">Card PIN</label>
    <input class="form-control form-control-lg mb-3 pin-input" id="pin" name="pin" type="password" inputmode="numeric" maxlength="20" placeholder="12 digits">
  </div>
  <div class="need-open d-none">
    <label class="form-label" for="surname">Surname</label>
    <input class="form-control form-control-lg mb-3" id="surname" name="surname" value="<?= e((string)input('surname')) ?>" placeholder="As in the college records">
  </div>
  <button class="btn btn-primary btn-lg w-100" type="submit">Check result<?= icon('right') ?></button>
</form>
<p class="small text-muted mt-3 mb-0 need-card">A scratch card works for one student only. Each time you open your result uses one check on the card.</p>
<script>
(function () {
  var sel = document.getElementById('batch');
  function sync() {
    var o = sel.options[sel.selectedIndex], open = o && o.getAttribute('data-access') === 'open';
    document.querySelectorAll('.need-card').forEach(function (el) { el.classList.toggle('d-none', open); });
    document.querySelectorAll('.need-open').forEach(function (el) { el.classList.toggle('d-none', !open); });
  }
  sel.addEventListener('change', sync); sync();
})();
</script>
<?php endif; ?>

<a class="portal-switch" href="<?= e(url('index.php')) ?>">
  <span class="ic"><?= icon('exam') ?></span>
  <span><span class="t d-block">Computer Based Test</span><span class="d">Sign in to write an examination</span></span>
  <span class="go"><?= icon('right') ?></span>
</a>
<?php auth_end(); ?>
