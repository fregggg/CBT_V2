<?php
declare(strict_types=1);

function html_head(string $title, string $bodyClass = ''): void
{
    $inst = setting('institution_name', 'CBT');
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#0f1b4d">
<title><?= e($title) ?> · <?= e($inst) ?></title>
<?php if ($logo = logo_url()): ?><link rel="icon" href="<?= e($logo) ?>"><?php endif; ?>
<link rel="stylesheet" href="<?= e(asset('vendor/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body class="<?= e($bodyClass) ?>">
<?php
}

function render_flashes(): void
{
    foreach (take_flashes() as $f) {
        $cls = ['success' => 'success', 'error' => 'danger', 'warning' => 'warning', 'info' => 'primary'][$f['type']] ?? 'secondary';
        $ic = ['success' => 'check', 'error' => 'alert', 'warning' => 'alert', 'info' => 'log'][$f['type']] ?? 'log';
        echo '<div class="alert alert-' . $cls . ' alert-dismissible fade show d-flex gap-2 align-items-start" role="alert">' . icon($ic, 'mt-1')
            . '<div>' . e($f['message']) . '</div><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
    }
}

function logo_badge(string $class = ''): string
{
    $logo = logo_url();
    return $logo ? '<span class="logo-badge ' . e($class) . '"><img src="' . e($logo) . '" alt=""></span>' : '';
}

// ---------------------------------------------------------------- staff (Exam Office)

/**
 * @param array $crumbs  [label => url|null] shown before the page title in the top bar
 */
function admin_start(string $title, string $active = '', array $crumbs = []): void
{
    $admin = current_admin();
    html_head($title);
    $writing = (int)db()->query("SELECT COUNT(*) FROM attempts WHERE status = 'in_progress'")->fetchColumn();
    $sections = [
        '' => [
            ['dashboard', 'dashboard.php', 'Dashboard', 'view', 'dashboard'],
        ],
        'Examinations' => [
            ['sittings', 'sittings.php', 'Sittings', 'view', 'layers'],
            ['exams', 'exams.php', 'Papers', 'view', 'exam'],
            ['candidates', 'candidates.php', 'Candidates', 'view', 'users'],
        ],
        'Exam day' => [
            ['monitor', 'monitor.php', 'Live monitor', 'monitor', 'monitor'],
            ['results', 'results.php', 'Results', 'results', 'results'],
        ],
        'Final results' => [
            ['final', 'final_results.php', 'Semester results', 'results', 'scroll'],
            ['cards', 'scratch_cards.php', 'Scratch cards', 'cards', 'card'],
        ],
        'Administration' => [
            ['admins', 'admins.php', 'Staff accounts', 'admins', 'shield'],
            ['settings', 'settings.php', 'Settings', 'settings', 'settings'],
            ['system', 'system.php', 'System & backups', 'settings', 'database'],
            ['audit', 'audit.php', 'Activity log', 'manage', 'log'],
        ],
    ];
    ?>
<div class="admin-shell">
  <aside class="sidebar" id="sidebar" aria-label="Main menu">
    <div class="sidebar-brand">
      <?= logo_badge() ?>
      <div><div class="name"><?= e(setting('institution_name')) ?></div><div class="sub">Exam Office · CBT</div></div>
    </div>
    <nav>
      <?php foreach ($sections as $label => $items):
          $items = array_filter($items, function ($i) { return admin_can($i[3]); });
          if (!$items) continue; ?>
        <?php if ($label !== ''): ?><div class="nav-label"><?= e($label) ?></div><?php endif; ?>
        <?php foreach ($items as [$key, $href, $text, $ability, $ic]): ?>
          <a class="nav-item<?= $active === $key ? ' active' : '' ?>" href="<?= e(url('admin/' . $href)) ?>"<?= $active === $key ? ' aria-current="page"' : '' ?>>
            <?= icon($ic) ?><?= e($text) ?>
            <?php if ($key === 'monitor' && $writing > 0): ?><span class="count" title="Candidates writing now"><?= $writing ?></span><?php endif; ?>
          </a>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </nav>
    <div class="sidebar-foot">CBT v<?= e(APP_VERSION) ?> · <?= e(date('Y')) ?></div>
  </aside>
  <div class="sidebar-backdrop" onclick="document.getElementById('sidebar').classList.remove('open')"></div>
  <div class="admin-main">
    <div class="brand-stripe"></div>
    <header class="topbar">
      <button class="btn btn-light btn-sm d-lg-none" type="button" onclick="document.getElementById('sidebar').classList.add('open')" aria-label="Open menu"><?= icon('menu') ?></button>
      <nav class="crumbs" aria-label="Breadcrumb">
        <a href="<?= e(url('admin/dashboard.php')) ?>">Exam Office</a>
        <?php foreach ($crumbs as $label => $href): ?>
          <span class="sep">/</span><?= $href ? '<a href="' . e($href) . '">' . e($label) . '</a>' : '<span>' . e($label) . '</span>' ?>
        <?php endforeach; ?>
        <span class="sep">/</span><span class="here"><?= e($title) ?></span>
      </nav>
      <div class="ms-auto dropdown">
        <button class="user-btn" data-bs-toggle="dropdown" type="button" aria-expanded="false">
          <span class="avatar"><?= e(mb_strtoupper(mb_substr($admin['name'], 0, 1))) ?></span>
          <span class="who d-none d-sm-block"><strong><?= e($admin['name']) ?></strong><small><?= e(ROLE_LABELS[$admin['role']] ?? $admin['role']) ?></small></span>
        </button>
        <ul class="dropdown-menu dropdown-menu-end">
          <li><span class="dropdown-item-text small text-muted"><?= e($admin['email']) ?></span></li>
          <li><a class="dropdown-item" href="<?= e(url('admin/account.php')) ?>"><?= icon('user') ?> My account</a></li>
          <li><hr class="dropdown-divider"></li>
          <li><form method="post" action="<?= e(url('admin/logout.php')) ?>"><?= csrf_field() ?><button class="dropdown-item text-danger"><?= icon('logout') ?> Sign out</button></form></li>
        </ul>
      </div>
    </header>
    <main class="content">
      <?php render_flashes(); ?>
<?php
}

function admin_end(string $extraScript = ''): void
{
    ?>
    </main>
    <footer class="app-footer no-print">© <?= e(date('Y')) ?> <?= e(setting('institution_name')) ?> · Exam Office</footer>
  </div>
</div>
<script src="<?= e(asset('vendor/bootstrap.bundle.min.js')) ?>"></script>
<script>
// Ask before running buttons/forms marked data-confirm.
document.addEventListener('submit', function (ev) {
  var f = ev.target, b = ev.submitter, msg = (b && b.getAttribute('data-confirm')) || f.getAttribute('data-confirm');
  if (msg && !confirm(msg)) ev.preventDefault();
});
// "Select all" checkboxes: data-check-all=".selector"
document.addEventListener('change', function (ev) {
  var sel = ev.target.getAttribute && ev.target.getAttribute('data-check-all');
  if (sel) document.querySelectorAll(sel).forEach(function (c) { c.checked = ev.target.checked; });
});
</script>
<?= $extraScript ?>
</body>
</html>
<?php
}

function page_head(string $title, string $subtitle = '', string $actions = '', string $eyebrow = ''): void
{
    echo '<div class="page-head"><div>' . ($eyebrow !== '' ? '<div class="eyebrow mb-1">' . e($eyebrow) . '</div>' : '') . '<h1>' . e($title) . '</h1>'
        . ($subtitle !== '' ? '<div class="lead-sm">' . $subtitle . '</div>' : '')
        . '</div>' . ($actions !== '' ? '<div class="toolbar">' . $actions . '</div>' : '') . '</div>';
}

/** Letterhead shown only when printing. */
function print_head(string $title, string $sub = ''): void
{
    echo '<div class="print-only"><div class="print-head">' . (logo_url() ? '<img src="' . e(logo_url()) . '" alt="">' : '')
        . '<div><div style="font-size:14pt;font-weight:700">' . e(setting('institution_name')) . '</div><div style="font-weight:600">Exam Office · ' . e($title) . '</div>'
        . '<div style="font-size:9pt;color:#555">' . $sub . ' Printed ' . e(date('j M Y, g:i a')) . '</div></div></div></div>';
}

/**
 * A filter panel. $fields: name => ['label' => ..., 'type' => search|select|date|number, 'options' => [value => label], 'col' => 'col-md-3'].
 * Values come from the query string. $keep lists query keys carried along unchanged (e.g. a selected exam).
 */
function render_filters(array $fields, array $keep = [], string $submitLabel = 'Apply'): void
{
    $active = [];
    echo '<form class="filters no-print" method="get" role="search"><div class="row align-items-end">';
    foreach ($keep as $k) {
        if (isset($_GET[$k]) && $_GET[$k] !== '') {
            echo '<input type="hidden" name="' . e($k) . '" value="' . e((string)$_GET[$k]) . '">';
        }
    }
    foreach ($fields as $name => $f) {
        $val = isset($_GET[$name]) && is_string($_GET[$name]) ? trim($_GET[$name]) : '';
        $type = $f['type'] ?? 'select';
        $col = $f['col'] ?? ($type === 'search' ? 'col-12 col-md-4' : 'col-6 col-md-2');
        $id = 'f-' . $name;
        echo '<div class="' . e($col) . '"><label class="form-label" for="' . $id . '">' . e($f['label']) . '</label>';
        if ($type === 'search') {
            echo '<div class="search">' . icon('search') . '<input class="form-control form-control-sm" type="search" id="' . $id . '" name="' . e($name) . '" value="' . e($val) . '" placeholder="' . e($f['placeholder'] ?? 'Search') . '"></div>';
        } elseif ($type === 'date' || $type === 'number') {
            echo '<input class="form-control form-control-sm" type="' . $type . '" id="' . $id . '" name="' . e($name) . '" value="' . e($val) . '"' . (isset($f['min']) ? ' min="' . e((string)$f['min']) . '"' : '') . (isset($f['max']) ? ' max="' . e((string)$f['max']) . '"' : '') . '>';
        } else {
            echo '<select class="form-select form-select-sm" id="' . $id . '" name="' . e($name) . '" onchange="this.form.submit()">';
            echo '<option value="">' . e($f['all'] ?? 'All') . '</option>';
            foreach ($f['options'] ?? [] as $ov => $ol) {
                if (is_array($ol)) { // optgroup
                    echo '<optgroup label="' . e((string)$ov) . '">';
                    foreach ($ol as $gv => $gl) {
                        echo '<option value="' . e((string)$gv) . '"' . ((string)$gv === $val ? ' selected' : '') . '>' . e((string)$gl) . '</option>';
                    }
                    echo '</optgroup>';
                    continue;
                }
                echo '<option value="' . e((string)$ov) . '"' . ((string)$ov === $val ? ' selected' : '') . '>' . e((string)$ol) . '</option>';
            }
            echo '</select>';
        }
        echo '</div>';
        if ($val !== '') {
            $shown = $val;
            if (isset($f['options'])) {
                foreach ($f['options'] as $ov => $ol) {
                    if (is_array($ol) && isset($ol[$val])) {
                        $shown = $ol[$val];
                    } elseif (!is_array($ol) && (string)$ov === $val) {
                        $shown = $ol;
                    }
                }
            }
            $q = $_GET;
            unset($q[$name], $q['page']);
            $active[] = '<a class="filter-tag" href="?' . e(http_build_query($q)) . '" title="Remove this filter">' . e($f['label']) . ': ' . e((string)$shown) . '<span class="x" aria-hidden="true">✕</span></a>';
        }
    }
    echo '<div class="col-auto d-flex gap-2"><button class="btn btn-primary btn-sm">' . icon('search') . e($submitLabel) . '</button></div>';
    echo '</div>';
    if ($active) {
        $q = array_intersect_key($_GET, array_flip($keep));
        echo '<div class="active-filters"><span class="text-muted me-1">Filtered by</span>' . implode('', $active)
            . '<a class="ms-1 small" href="?' . e(http_build_query($q)) . '">Clear all</a></div>';
    }
    echo '</form>';
}

function attempt_chip(array $a): string
{
    switch ($a['status']) {
        case 'submitted':
            return '<span class="chip chip-ok">Submitted</span>';
        case 'in_progress':
            return '<span class="chip chip-warn">Writing</span>';
        default:
            return '<span class="chip">Not started</span>';
    }
}

function exam_chip(string $status): string
{
    $map = ['active' => ['chip-ok', 'Available'], 'draft' => ['', 'Not available'], 'closed' => ['chip-danger', 'Closed']];
    [$cls, $label] = $map[$status] ?? ['', $status];
    return '<span class="chip ' . $cls . '">' . e($label) . '</span>';
}

function stat_tile(string $label, string $value, string $iconName, string $tone = '', string $hint = '', string $href = ''): string
{
    $tag = $href !== '' ? 'a' : 'div';
    return '<' . $tag . ' class="card stat h-100 text-decoration-none text-body"' . ($href !== '' ? ' href="' . e($href) . '"' : '') . '>'
        . '<span class="ic ' . e($tone) . '">' . icon($iconName) . '</span>'
        . '<div><div class="label">' . e($label) . '</div><div class="value">' . e($value) . '</div>' . ($hint !== '' ? '<div class="hint">' . e($hint) . '</div>' : '') . '</div>'
        . '</' . $tag . '>';
}

// ---------------------------------------------------------------- sign-in screens

function auth_start(string $title, string $headline, string $text, array $points): void
{
    html_head($title);
    ?>
<div class="auth">
  <aside class="auth-side">
    <div class="crest">
      <?= logo_badge() ?>
      <div><div class="inst"><?= e(setting('institution_name')) ?></div><div class="motto"><?= e(setting('motto', 'Learning and Caring for Humanity')) ?></div></div>
    </div>
    <div class="headline">
      <h1><?= e($headline) ?></h1>
      <p><?= e($text) ?></p>
      <ul class="points">
        <?php foreach ($points as [$ic, $t]): ?><li><?= icon($ic) ?><?= e($t) ?></li><?php endforeach; ?>
      </ul>
    </div>
    <div class="foot">© <?= e(date('Y')) ?> <?= e(setting('institution_name')) ?></div>
  </aside>
  <main class="auth-main">
    <div class="auth-form">
      <div class="auth-mobile-brand"><?php if ($l = logo_url()): ?><img src="<?= e($l) ?>" alt=""><?php endif; ?><div class="fw-bold lh-sm"><?= e(setting('institution_name')) ?></div></div>
<?php
}

function auth_end(): void
{
    ?>
    </div>
  </main>
</div>
<script src="<?= e(asset('vendor/bootstrap.bundle.min.js')) ?>"></script>
</body>
</html>
<?php
}

// ---------------------------------------------------------------- candidate

function candidate_start(string $title, bool $withTopbar = true): void
{
    html_head($title);
    if ($withTopbar) {
        $c = current_candidate();
        ?>
<header class="cand-top">
  <div class="inner">
    <?= logo_badge() ?>
    <div class="inst"><?= e(setting('institution_name')) ?><small><?= e(setting('portal_title', 'Computer Based Test')) ?></small></div>
    <?php if ($c): ?>
      <div class="ms-auto d-flex align-items-center gap-3">
        <div class="text-end small lh-sm d-none d-sm-block"><div class="fw-semibold"><?= e($c['full_name']) ?></div><div style="opacity:.75"><?= e($c['reg_no']) ?></div></div>
        <?= passport($c, 'passport-xs d-none d-sm-inline-block') ?>
        <form method="post" action="<?= e(url('logout.php')) ?>"><?= csrf_field() ?><button class="btn btn-light btn-sm"><?= icon('logout') ?>Sign out</button></form>
      </div>
    <?php endif; ?>
  </div>
</header>
<?php
    }
}

function candidate_end(): void
{
    ?>
<script src="<?= e(asset('vendor/bootstrap.bundle.min.js')) ?>"></script>
</body>
</html>
<?php
}
/** One line describing a paper's proctoring rules. */
function proctoring_summary(array $exam): string
{
    if ((int)$exam['proctoring'] !== 1) {
        return 'Off: leaving the exam screen is only recorded';
    }
    $max = (int)$exam['max_violations'];
    $rule = $max === 0 ? 'violations recorded' : ['warn' => "warning after $max violations", 'lock' => "locked after every $max violations until an invigilator unlocks", 'submit' => "submitted automatically after $max violations"][$exam['violation_action']];
    return 'Full screen, ' . $rule . ((int)$exam['webcam'] ? ', camera snapshots' : '');
}

/** The card that shows whether a paper's results are released, with the release button for those allowed. */
function release_card(array $exam, string $back): string
{
    $released = (int)$exam['show_result'] === 1;
    $by = '';
    if ($released && $exam['results_released_by']) {
        $s = db()->prepare('SELECT name FROM admins WHERE id = ?');
        $s->execute([(int)$exam['results_released_by']]);
        $by = (string)$s->fetchColumn();
    }
    ob_start(); ?>
<div class="card mb-4 release-card <?= $released ? 'is-released' : '' ?>"><div class="card-body">
  <div class="d-flex align-items-start gap-3">
    <span class="ic-round"><?= icon($released ? 'award' : 'lock') ?></span>
    <div class="flex-grow-1">
      <div class="fw-semibold"><?= $released ? 'Results are visible to students' : 'Results are hidden from students' ?></div>
      <div class="small text-muted"><?= $released
          ? 'Since ' . e(format_datetime($exam['results_released_at'])) . ($by ? ' by ' . e($by) : '') . '. Students see their score and can print their result slip.'
          : 'Students only see that their paper was submitted. ICT shows the results when they have been checked and approved.' ?></div>
    </div>
  </div>
  <?php if (admin_can('release')): ?>
    <form method="post" class="mt-3"><?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= $released ? 'withhold' : 'release' ?>">
      <?= $released
          ? '<button class="btn btn-light btn-sm" data-confirm="Hide the results? Students will no longer see their scores.">' . icon('lock') . 'Hide results from students</button>'
          : '<button class="btn btn-primary btn-sm" data-confirm="Show the results of this paper to every student who wrote it?">' . icon('award') . 'Show results to students</button>' ?>
    </form>
  <?php else: ?>
    <div class="small text-muted mt-2">Only ICT can show these results to students or hide them.</div>
  <?php endif; ?>
</div></div>
<?php
    return (string)ob_get_clean();
}

/**
 * A printable sheet of PIN slips (8 per A4 page). PINs exist only in this response:
 * they are stored hashed, so a lost slip means issuing a new PIN.
 */
function render_pin_slips(array $pins): void
{
    $ids = array_keys($pins);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $s = db()->prepare("SELECT * FROM candidates WHERE id IN ($in) ORDER BY reg_no");
    $s->execute($ids);
    $cands = $s->fetchAll();
    $papers = db()->prepare("SELECT e.title, si.title AS sitting FROM attempts a JOIN exams e ON e.id = a.exam_id LEFT JOIN sittings si ON si.id = e.sitting_id
                             WHERE a.candidate_id = ? AND a.status <> 'submitted' ORDER BY si.id, e.sitting_position, e.id");
    $site = rtrim((string)(config('base_url') ?: ((is_https() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '') . url(''))), '/');
    html_head('PIN slips', 'slips-body');
    ?>
<div class="slips-bar no-print">
  <div><strong><?= count($cands) ?> PIN slip(s)</strong> · These PINs are shown only now. Print them before leaving this page.</div>
  <div class="d-flex gap-2"><button class="btn btn-primary" onclick="window.print()"><?= icon('printer') ?>Print slips</button><a class="btn btn-light" href="<?= e(url('admin/candidates.php')) ?>">Back to candidates</a></div>
</div>
<div class="slips">
  <?php foreach ($cands as $c):
      $papers->execute([(int)$c['id']]);
      $list = $papers->fetchAll();
      $level = trim((string)$c['level']); ?>
    <div class="slip">
      <div class="slip-head"><?= logo_badge() ?><div><div class="inst"><?= e(setting('institution_name')) ?></div><div class="t">Computer Based Test · Examination slip</div></div></div>
      <div class="slip-body">
        <?= passport($c, 'passport-slip') ?>
        <div class="slip-info">
          <div class="nm"><?= e($c['full_name']) ?></div>
          <div class="kv"><span>Matric No.</span><b><?= e($c['reg_no']) ?></b></div>
          <?php if ($level !== ''): ?><div class="kv"><span>Level</span><b><?= e($level) ?></b></div><?php endif; ?>
          <?php if ($c['program']): ?><div class="kv"><span>Programme</span><b><?= e($c['program']) ?></b></div><?php endif; ?>
          <div class="pin"><span>PIN</span><code><?= e(implode(' ', str_split($pins[(int)$c['id']], 3))) ?></code></div>
        </div>
      </div>
      <?php if ($list): ?><div class="slip-papers"><b>Papers:</b> <?= e(implode(' · ', array_map(function ($p) { return $p['title']; }, array_slice($list, 0, 4)))) ?><?= count($list) > 4 ? ' …' : '' ?></div><?php endif; ?>
      <div class="slip-foot">Sign in at <b><?= e($site) ?></b> with your matric number and this PIN. Keep it secret: anyone with it can write your paper.</div>
    </div>
  <?php endforeach; ?>
</div>
</body></html>
<?php
}
