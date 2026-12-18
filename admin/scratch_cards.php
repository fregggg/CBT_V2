<?php
/**
 * Scratch cards for the result portal: make them in print runs, print them (10 per A4 page),
 * see who used each card, and withdraw lost or stolen ones.
 * A card belongs to the first student who uses it, and works a set number of times.
 */
require dirname(__DIR__) . '/app/bootstrap.php';
$admin = require_admin('cards');
$pdo = db();

$batches = $pdo->query('SELECT id, title FROM result_batches ORDER BY created_at DESC, id DESC')->fetchAll();
$batchTitles = array_column($batches, 'title', 'id');

/** Cards chosen by the filters (or ticked), for printing and downloading. */
$select = function (bool $all = false) use ($pdo): array {
    $where = [];
    $args = [];
    $ids = array_filter(array_map('intval', (array)($_REQUEST['ids'] ?? [])));
    if ($ids && !$all) {
        $where[] = 'id IN (' . implode(',', $ids) . ')';
    }
    if (input('run') !== '') {
        $where[] = 'print_run = ?';
        $args[] = input('run');
    }
    $status = (string)input('status');
    if ($status === 'unused') {
        $where[] = 'uses = 0 AND disabled = 0';
    } elseif ($status === 'active') {
        $where[] = 'uses > 0 AND uses < max_uses AND disabled = 0';
    } elseif ($status === 'spent') {
        $where[] = 'uses >= max_uses AND disabled = 0';
    } elseif ($status === 'withdrawn') {
        $where[] = 'disabled = 1';
    }
    if (input('q') !== '') {
        $where[] = '(serial LIKE ? OR reg_no LIKE ?)';
        array_push($args, '%' . strtoupper(trim((string)input('q'))) . '%', '%' . strtoupper(trim((string)input('q'))) . '%');
    }
    return [$where ? ' WHERE ' . implode(' AND ', $where) : '', $args];
};

// ---------------------------------------------------------------- print and download
if (input('print') !== '' || input('download') !== '') {
    [$w, $args] = $select();
    $s = $pdo->prepare("SELECT * FROM scratch_cards$w ORDER BY id LIMIT 2000");
    $s->execute($args);
    $cards = $s->fetchAll();
    audit(input('print') !== '' ? 'cards_printed' : 'cards_downloaded', count($cards) . ' card(s)' . (input('run') !== '' ? ' of ' . input('run') : ''));
    if (input('download') !== '') {
        send_csv('scratch-cards-' . date('Ymd-His') . '.csv', ['Serial', 'PIN', 'Print run', 'Result', 'Uses allowed', 'Used', 'Student', 'Withdrawn'],
            array_map(function ($c) use ($batchTitles) {
                return [$c['serial'], $c['pin'], $c['print_run'], $c['batch_id'] ? ($batchTitles[(int)$c['batch_id']] ?? '') : 'Any result', $c['max_uses'], $c['uses'], $c['reg_no'], (int)$c['disabled'] ? 'Yes' : ''];
            }, $cards));
    }
    $site = rtrim((string)(config('base_url') ?: ((is_https() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '') . url(''))), '/') . '/result.php';
    html_head('Scratch cards', 'slips-body');
    ?>
<div class="slips-bar no-print">
  <div><strong><?= count($cards) ?> scratch card(s)</strong> · 10 per A4 page. Cut along the dashed lines.</div>
  <div class="d-flex gap-2"><?php if ($cards): ?><button class="btn btn-primary" onclick="window.print()"><?= icon('printer') ?>Print cards</button><?php endif; ?><a class="btn btn-light" href="<?= e(url('admin/scratch_cards.php')) ?>">Back to scratch cards</a></div>
</div>
<div class="scards">
  <?php foreach ($cards as $c): ?>
    <div class="scard">
      <div class="scard-head"><?= logo_badge() ?><div><div class="inst"><?= e(setting('institution_name')) ?></div><div class="t">Result checker scratch card</div></div></div>
      <div class="scard-row"><span>Serial No.</span><b><?= e($c['serial']) ?></b></div>
      <div class="scard-pin"><span>PIN</span><code><?= e(FinalResults::formatPin($c['pin'])) ?></code></div>
      <div class="scard-foot">
        <div>Check at <b><?= e($site) ?></b></div>
        <div>For <?= e($c['batch_id'] ? ($batchTitles[(int)$c['batch_id']] ?? 'one result') : 'any published result') ?> · <?= (int)$c['max_uses'] ?> checks · one student only</div>
      </div>
    </div>
  <?php endforeach; ?>
</div>
</body></html>
<?php
    exit;
}

// ---------------------------------------------------------------- actions
if (is_post()) {
    verify_csrf();
    $action = (string)input('action');
    $ids = array_filter(array_map('intval', (array)($_POST['ids'] ?? [])));
    try {
        if ($action === 'make') {
            $count = input_int('count');
            $uses = input_int('max_uses', 5);
            $batchId = input_int('batch') ?: null;
            $run = trim((string)input('run_name')) ?: 'Run ' . date('j M Y H:i');
            if ($count < 1 || $count > 2000) {
                throw new RuntimeException('Make between 1 and 2,000 cards at a time.');
            }
            if ($uses < 1 || $uses > 50) {
                throw new RuntimeException('A card can allow between 1 and 50 checks.');
            }
            if ($batchId && !isset($batchTitles[$batchId])) {
                throw new RuntimeException('Choose a result from the list.');
            }
            $made = FinalResults::makeCards($count, $uses, $batchId, mb_substr($run, 0, 60), (int)$admin['id']);
            audit('cards_made', "$made card(s), $uses check(s) each, run \"$run\"" . ($batchId ? ", result #$batchId" : ''));
            flash('success', "$made scratch card(s) made in \"$run\". Print them now, or later from this page.");
            redirect('admin/scratch_cards.php', ['run' => $run]);
        }
        if (in_array($action, ['withdraw', 'restore'], true)) {
            if (!$ids) {
                throw new RuntimeException('Tick the cards first.');
            }
            $pdo->exec('UPDATE scratch_cards SET disabled = ' . ($action === 'withdraw' ? 1 : 0) . ' WHERE id IN (' . implode(',', $ids) . ')');
            audit($action === 'withdraw' ? 'cards_withdrawn' : 'cards_restored', count($ids) . ' card(s)');
            flash('success', count($ids) . ' card(s) ' . ($action === 'withdraw' ? 'withdrawn: they no longer work.' : 'restored.'));
        }
        if ($action === 'release_student') {
            if (count($ids) !== 1) {
                throw new RuntimeException('Tick exactly one card to free from its student.');
            }
            $pdo->exec('UPDATE scratch_cards SET reg_no = NULL WHERE id = ' . (int)reset($ids));
            audit('card_freed', 'Card #' . (int)reset($ids));
            flash('success', 'The card can now be used by another student. Its remaining checks are kept.');
        }
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('admin/scratch_cards.php', array_filter(['run' => input('run'), 'status' => input('status'), 'q' => input('q')]));
}

// ---------------------------------------------------------------- list
[$w, $args] = $select(true);
$s = $pdo->prepare("SELECT COUNT(*) FROM scratch_cards$w");
$s->execute($args);
$p = paginate((int)$s->fetchColumn(), 100);
$s = $pdo->prepare("SELECT * FROM scratch_cards$w ORDER BY id DESC LIMIT {$p['per_page']} OFFSET {$p['offset']}");
$s->execute($args);
$cards = $s->fetchAll();
$t = $pdo->query('SELECT COUNT(*) AS n, COALESCE(SUM(uses = 0 AND disabled = 0), 0) AS unused, COALESCE(SUM(uses > 0), 0) AS used, COALESCE(SUM(uses), 0) AS checks, COALESCE(SUM(disabled), 0) AS withdrawn FROM scratch_cards')->fetch();
$runs = $pdo->query('SELECT print_run, COUNT(*) AS n FROM scratch_cards WHERE print_run IS NOT NULL GROUP BY print_run ORDER BY MAX(id) DESC')->fetchAll();
$runOptions = [];
foreach ($runs as $r) {
    $runOptions[$r['print_run']] = $r['print_run'] . ' (' . $r['n'] . ')';
}
$filterQuery = array_filter(['run' => input('run'), 'status' => input('status'), 'q' => input('q')]);

admin_start('Scratch cards', 'cards');
page_head('Scratch cards', 'Students use a card to check a semester result on the result portal. A card belongs to the first student who uses it.',
    '<button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#makeCards">' . icon('plus') . 'Make cards</button>', 'Final results');
?>
<div class="row g-3 mb-4">
  <div class="col-6 col-lg-3"><?= stat_tile('Cards', number_format((int)$t['n']), 'card') ?></div>
  <div class="col-6 col-lg-3"><?= stat_tile('Not used yet', number_format((int)$t['unused']), 'card', 'green') ?></div>
  <div class="col-6 col-lg-3"><?= stat_tile('Used', number_format((int)$t['used']), 'users', '', number_format((int)$t['checks']) . ' check(s) in all') ?></div>
  <div class="col-6 col-lg-3"><?= stat_tile('Withdrawn', number_format((int)$t['withdrawn']), 'lock', 'red') ?></div>
</div>
<?php
render_filters([
    'q'      => ['label' => 'Search', 'type' => 'search', 'placeholder' => 'Serial or matric number'],
    'run'    => ['label' => 'Print run', 'options' => $runOptions, 'col' => 'col-6 col-md-3'],
    'status' => ['label' => 'Status', 'options' => ['unused' => 'Not used yet', 'active' => 'In use', 'spent' => 'Used up', 'withdrawn' => 'Withdrawn'], 'col' => 'col-6 col-md-2'],
]);
?>
<form method="post" class="card">
  <?= csrf_field() ?>
  <?php foreach ($filterQuery as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e((string)$v) ?>"><?php endforeach; ?>
  <div class="card-header d-flex flex-wrap gap-2 align-items-center">
    <span class="me-auto"><?= number_format($p['total']) ?> card(s)<?= $filterQuery ? ' match' : '' ?></span>
    <?php if ($p['total']): ?>
      <a class="btn btn-light btn-sm" target="_blank" href="<?= e(url('admin/scratch_cards.php', $filterQuery + ['print' => 1])) ?>"><?= icon('printer') ?>Print <?= $filterQuery ? 'these' : 'all' ?><?= $p['total'] > 2000 ? ' (first 2,000)' : '' ?></a>
      <a class="btn btn-light btn-sm" href="<?= e(url('admin/scratch_cards.php', $filterQuery + ['download' => 1])) ?>"><?= icon('download') ?>CSV</a>
      <button class="btn btn-light btn-sm" formaction="<?= e(url('admin/scratch_cards.php')) ?>" formmethod="get" formtarget="_blank" name="print" value="1"><?= icon('printer') ?>Print ticked</button>
      <button class="btn btn-light btn-sm" name="action" value="release_student" data-confirm="Free the ticked card from its student, so another student can use its remaining checks?"><?= icon('refresh') ?>Free from student</button>
      <button class="btn btn-light btn-sm" name="action" value="restore"><?= icon('check') ?>Restore</button>
      <button class="btn btn-light btn-sm text-danger" name="action" value="withdraw" data-confirm="Withdraw the ticked cards? They will stop working at once."><?= icon('lock') ?>Withdraw</button>
    <?php endif; ?>
  </div>
  <?php if (!$cards): ?>
    <div class="empty"><?= icon('card') ?><div class="title">No scratch cards<?= $filterQuery ? ' match these filters' : ' yet' ?></div><div>Make a print run of cards, print them, and give or sell them to students.</div></div>
  <?php else: ?>
  <div class="table-responsive"><table class="table table-hover mb-0 align-middle">
    <thead><tr>
      <th style="width:32px"><input class="form-check-input" type="checkbox" data-check-all=".pick" aria-label="Select all"></th>
      <th>Serial</th><th>PIN</th><th>Print run</th><th>For</th><th class="text-end">Checks</th><th>Student</th><th>Last used</th><th>Status</th>
    </tr></thead>
    <tbody>
    <?php foreach ($cards as $c):
        $spent = (int)$c['uses'] >= (int)$c['max_uses'];
        $chip = (int)$c['disabled'] ? '<span class="chip chip-danger">Withdrawn</span>' : ($spent ? '<span class="chip">Used up</span>' : ((int)$c['uses'] ? '<span class="chip chip-warn">In use</span>' : '<span class="chip chip-ok">Not used</span>')); ?>
      <tr>
        <td><input class="form-check-input pick" type="checkbox" name="ids[]" value="<?= (int)$c['id'] ?>" aria-label="Select <?= e($c['serial']) ?>"></td>
        <td class="font-monospace fw-semibold nowrap"><?= e($c['serial']) ?></td>
        <td class="font-monospace nowrap"><span class="pin-mask" tabindex="0" title="Click to show"><span class="m">•••• •••• <?= e(substr($c['pin'], -4)) ?></span><span class="v"><?= e(FinalResults::formatPin($c['pin'])) ?></span></span></td>
        <td class="small"><?= e((string)$c['print_run']) ?><span class="sub"><?= e(format_datetime($c['created_at'], 'j M Y')) ?></span></td>
        <td class="small"><?= $c['batch_id'] ? e($batchTitles[(int)$c['batch_id']] ?? 'One result') : 'Any result' ?></td>
        <td class="text-end tabular"><?= (int)$c['uses'] ?> / <?= (int)$c['max_uses'] ?></td>
        <td class="small"><?= $c['reg_no'] ? '<a href="' . e(url('admin/scratch_cards.php', ['q' => $c['reg_no']])) . '">' . e($c['reg_no']) . '</a>' : '<span class="text-muted">—</span>' ?></td>
        <td class="small nowrap"><?= $c['last_used_at'] ? e(format_datetime($c['last_used_at'])) : '<span class="text-muted">—</span>' ?></td>
        <td><?= $chip ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="card-footer"><?= pagination_links($p) ?></div>
  <?php endif; ?>
</form>

<div class="modal fade" id="makeCards" tabindex="-1" aria-labelledby="mcTitle" aria-hidden="true"><div class="modal-dialog"><form method="post" class="modal-content">
  <?= csrf_field() ?><input type="hidden" name="action" value="make">
  <div class="modal-header"><h2 class="modal-title h3" id="mcTitle">Make scratch cards</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body">
    <div class="row g-3">
      <div class="col-6"><label class="form-label" for="mc-n">How many cards</label><input class="form-control" type="number" id="mc-n" name="count" min="1" max="2000" value="100" required></div>
      <div class="col-6"><label class="form-label" for="mc-u">Checks per card</label><input class="form-control" type="number" id="mc-u" name="max_uses" min="1" max="50" value="5" required></div>
      <div class="col-12"><label class="form-label" for="mc-b">Works for</label>
        <select class="form-select" id="mc-b" name="batch">
          <option value="">Any published result</option>
          <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>"><?= e($b['title']) ?></option><?php endforeach; ?>
        </select></div>
      <div class="col-12"><label class="form-label" for="mc-r">Print run name</label><input class="form-control" id="mc-r" name="run_name" maxlength="60" placeholder="e.g. First Semester 2025/2026, batch 1"></div>
    </div>
    <p class="small text-muted mt-3 mb-0">Each card gets a serial number and a 12-digit PIN. The first student who uses a card owns it; nobody else can use it.</p>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Make cards</button></div>
</form></div></div>
<?php admin_end('<script>document.addEventListener("click",function(e){var m=e.target.closest(".pin-mask");if(m)m.classList.toggle("on");var b=e.target.closest("button[name=print],button[name=action]");if(b&&b.value!=="make"&&!document.querySelector(".pick:checked")){e.preventDefault();alert("Tick the cards first.");}});</script>'); ?>
