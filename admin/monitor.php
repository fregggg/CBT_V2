<?php
/** Live view of the examination hall: one paper or a whole sitting. */
require dirname(__DIR__) . '/app/bootstrap.php';
require_admin('monitor');
$pdo = db();

$papers = $pdo->query(
    "SELECT e.id, e.title, e.sitting_id, SUM(a.status = 'in_progress') AS writing
     FROM exams e LEFT JOIN attempts a ON a.exam_id = e.id
     WHERE e.status = 'active' OR a.status = 'in_progress'
     GROUP BY e.id ORDER BY writing DESC, e.title"
)->fetchAll();
$sittings = $pdo->query(
    "SELECT s.id, s.title, SUM(a.status = 'in_progress') AS writing
     FROM sittings s JOIN exams e ON e.sitting_id = s.id LEFT JOIN attempts a ON a.exam_id = e.id
     WHERE e.status = 'active' OR a.status = 'in_progress'
     GROUP BY s.id ORDER BY writing DESC, s.title"
)->fetchAll();

// What to watch: ?sitting= or ?exam=; default to the busiest sitting, else the busiest paper.
$sittingId = input_int('sitting');
$examId = $sittingId ? 0 : input_int('exam');
if (!$sittingId && !$examId) {
    if ($sittings && (!$papers || (int)$sittings[0]['writing'] >= (int)$papers[0]['writing'])) {
        $sittingId = (int)$sittings[0]['id'];
    } elseif ($papers) {
        $examId = (int)$papers[0]['id'];
    }
}
$watch = $sittingId ? ExamService::sitting($sittingId) : ($examId ? ExamService::exam($examId) : null);
$sel = $sittingId ? 's' . $sittingId : ($examId ? 'e' . $examId : '');

admin_start('Live monitor', 'monitor');
page_head('Live monitor', $watch ? e($watch['title']) . ' <span class="text-muted">·</span> <span id="updated" class="tabular text-muted"></span>' : '', $watch ? '<button class="btn btn-light" data-bs-toggle="modal" data-bs-target="#announceModal">' . icon('megaphone') . 'Announcement</button><button class="btn btn-light" id="allTime">' . icon('clock') . 'Add time for all writing</button>' : '', 'Exam day');
?>
<?php if (!$watch): ?>
  <div class="card"><div class="empty"><?= icon('monitor') ?><div class="title">Nothing is open or being written</div><div>Open a paper or a sitting to watch it here.</div></div></div>
<?php else: ?>
<div class="filters no-print">
  <div class="row align-items-end">
    <div class="col-12 col-lg-5">
      <label class="form-label" for="watch">Watching</label>
      <select class="form-select form-select-sm" id="watch" onchange="location.search = this.value.charAt(0) === 's' ? '?sitting=' + this.value.slice(1) : '?exam=' + this.value.slice(1)">
        <?php if ($sittings): ?><optgroup label="Sittings (all papers)"><?php foreach ($sittings as $x): ?><option value="s<?= (int)$x['id'] ?>"<?= $sel === 's' . $x['id'] ? ' selected' : '' ?>><?= e($x['title']) ?><?= (int)$x['writing'] ? ' — ' . (int)$x['writing'] . ' writing' : '' ?></option><?php endforeach; ?></optgroup><?php endif; ?>
        <optgroup label="Papers"><?php foreach ($papers as $x): ?><option value="e<?= (int)$x['id'] ?>"<?= $sel === 'e' . $x['id'] ? ' selected' : '' ?>><?= e($x['title']) ?><?= (int)$x['writing'] ? ' — ' . (int)$x['writing'] . ' writing' : '' ?></option><?php endforeach; ?></optgroup>
        <?php if ($examId && !in_array($examId, array_map('intval', array_column($papers, 'id')), true)): ?><option value="e<?= $examId ?>" selected><?= e($watch['title']) ?></option><?php endif; ?>
      </select>
    </div>
    <div class="col-12 col-md-4 col-lg-3"><label class="form-label" for="filter">Search</label><div class="search"><?= icon('search') ?><input class="form-control form-control-sm" id="filter" placeholder="Name or reg. no."></div></div>
    <div class="col-6 col-md-4 col-lg-2"><label class="form-label" for="progFilter">Programme</label><select class="form-select form-select-sm" id="progFilter"><option value="">All</option></select></div>
    <div class="col-6 col-md-4 col-lg-2"><label class="form-label" for="statusFilter">Status</label>
      <select class="form-select form-select-sm" id="statusFilter"><option value="">Everyone</option><option value="in_progress">Writing</option><option value="locked">Locked</option><option value="flagged">Has violations</option><option value="stale">No signal / computer off</option><option value="assigned">Not started</option><option value="submitted">Submitted</option></select></div>
  </div>
</div>

<div class="row g-3 mb-3 mon-stats">
  <div class="col"><div class="card stat"><span class="ic amber"><?= icon('monitor') ?></span><div><div class="label">Writing</div><div class="value" data-sum="writing">–</div></div></div></div>
  <div class="col"><div class="card stat"><span class="ic"><?= icon('users') ?></span><div><div class="label">Not started</div><div class="value" data-sum="assigned">–</div></div></div></div>
  <div class="col"><div class="card stat"><span class="ic green"><?= icon('check') ?></span><div><div class="label">Submitted</div><div class="value" data-sum="submitted">–</div></div></div></div>
  <div class="col"><div class="card stat"><span class="ic red"><?= icon('wifi-off') ?></span><div><div class="label">No signal</div><div class="value" data-sum="stale">–</div></div></div></div>
  <div class="col"><div class="card stat"><span class="ic red"><?= icon('lock') ?></span><div><div class="label">Locked</div><div class="value" data-sum="locked">–</div></div></div></div>
</div>

<div class="mon-grid">
  <div>
    <div class="card">
      <div class="table-responsive"><table class="table table-hover align-middle">
        <thead><tr><th>Candidate</th><?php if ($sittingId): ?><th>Paper</th><?php endif; ?><th>Status</th><th style="width:16%">Progress</th><th class="text-end">Time left<?= admin_can('results') ? ' / score' : '' ?></th><th class="text-end">Last signal</th><th class="text-center" title="Proctoring violations">Violations</th><th class="text-center">Camera</th><th></th></tr></thead>
        <tbody id="rows"><tr><td colspan="9" class="empty">Loading…</td></tr></tbody>
      </table></div>
    </div>
  </div>
  <div>
    <div class="card">
      <div class="card-header d-flex justify-content-between align-items-center"><span><span class="live-dot"></span>Proctoring alerts</span><span class="small text-muted" id="alertCount"></span></div>
      <div class="alert-feed" id="feed"><div class="empty small">No alerts yet.</div></div>
    </div>
  </div>
</div>

<div class="modal fade" id="announceModal" tabindex="-1" aria-labelledby="annTitle" aria-hidden="true"><div class="modal-dialog"><form class="modal-content" id="announceForm">
  <div class="modal-header"><h2 class="modal-title h3" id="annTitle">Send an announcement</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body">
    <label class="form-label" for="ann-msg">Message</label>
    <textarea class="form-control mb-3" id="ann-msg" name="message" rows="3" maxlength="500" required placeholder="e.g. Question 14 option C should read “Fibrous tissue”."></textarea>
    <div class="row g-2">
      <div class="col-sm-7"><label class="form-label" for="ann-to">Send to</label><select class="form-select" id="ann-to" name="to"><option value="<?= e($sel) ?>">Candidates writing <?= $sittingId ? 'this sitting' : 'this paper' ?></option><option value="all">Every candidate writing anything</option></select></div>
      <div class="col-sm-5"><label class="form-label" for="ann-lv">Type</label><select class="form-select" id="ann-lv" name="level"><option value="info">Information</option><option value="warning">Warning</option></select></div>
    </div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary"><?= icon('megaphone') ?>Send</button></div>
</form></div></div>

<div class="modal fade" id="snapModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h2 class="modal-title h3" id="snapTitle">Camera</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body text-center"><img id="snapImg" alt="Camera snapshot" style="max-width:100%;border-radius:8px"><div class="small text-muted mt-2" id="snapWhen"></div></div>
</div></div></div>

<script>
(function () {
  var API = <?= json_encode(url('admin/api.php')) ?>, CSRF = <?= json_encode(csrf_token()) ?>;
  var QUERY = <?= json_encode($sittingId ? 'sitting=' . $sittingId : 'exam=' . $examId) ?>, SITTING = <?= $sittingId ? 'true' : 'false' ?>;
  var ATTEMPT_URL = <?= json_encode(url('admin/attempt.php')) ?>;
  var NURSE = <?= json_encode(nurse_emblem()) ?>;
  var rows = [], lastAlert = 0, firstLoad = true;
  function $(id) { return document.getElementById(id); }
  function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
  function dur(s) { var h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60; return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(x).padStart(2, '0'); }
  function ago(s) { if (s == null) return '—'; if (s < 60) return s + 's ago'; if (s < 3600) return Math.floor(s / 60) + 'm ago'; return Math.floor(s / 3600) + 'h ago'; }
  function stale(r) { return r.status === 'in_progress' && !r.locked && (r.seen_ago == null || r.seen_ago > 60); }
  function off(r) { return stale(r) && r.pausable && r.seen_ago > 90; }
  function photo(r) { return r.photo ? '<img class="passport passport-xs" src="' + esc(r.photo) + '" alt="">' : '<span class="passport passport-xs passport-none">' + NURSE + '</span>'; }

  function post(data) {
    var f = new FormData();
    for (var k in data) { if (Array.isArray(data[k])) data[k].forEach(function (v) { f.append(k + '[]', v); }); else f.append(k, data[k]); }
    f.append('_token', CSRF);
    return fetch(API + '?action=' + data.action, { method: 'POST', body: f, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (res) { if (!res.ok) alert(res.error || 'That action could not be completed. Please try again.'); load(); return res; });
  }

  function chip(r) {
    if (r.status === 'submitted') return '<span class="chip chip-ok">Submitted</span>' + (r.reason === 'proctor' ? '<span class="sub text-danger">by proctoring</span>' : r.reason === 'timeout' ? '<span class="sub">time up</span>' : '');
    if (r.status === 'assigned') return '<span class="chip">Not started</span>';
    if (r.locked) return '<span class="chip chip-danger">' + '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>Locked</span><span class="sub">' + esc(r.lock_reason) + '</span>';
    if (off(r)) return '<span class="chip chip-danger">Computer off</span><span class="sub">clock stopped</span>';
    if (stale(r)) return '<span class="chip chip-danger">No signal</span>';
    return '<span class="chip chip-warn">Writing</span>';
  }

  function render() {
    var q = $('filter').value.toLowerCase(), sf = $('statusFilter').value, pf = $('progFilter').value;
    var sum = { writing: 0, assigned: 0, submitted: 0, stale: 0, locked: 0 };
    rows.forEach(function (r) { if (r.status === 'in_progress') sum.writing++; else sum[r.status]++; if (stale(r)) sum.stale++; if (r.locked) sum.locked++; });
    for (var k in sum) document.querySelector('[data-sum="' + k + '"]').textContent = sum[k];
    var html = rows.filter(function (r) {
      if (q && (r.name + ' ' + r.reg_no).toLowerCase().indexOf(q) < 0) return false;
      if (pf && r.program !== pf) return false;
      if (sf === 'stale') return stale(r);
      if (sf === 'locked') return r.locked;
      if (sf === 'flagged') return r.violations > 0;
      return !sf || r.status === sf;
    }).map(function (r) {
      var pct = r.total ? Math.round(r.answered * 100 / r.total) : 0;
      var prog = r.status === 'assigned' ? '<span class="text-muted">—</span>' : '<div class="progress" style="height:6px"><div class="progress-bar" style="width:' + pct + '%"></div></div><div class="small text-muted tabular">' + r.answered + ' / ' + r.total + (r.status === 'in_progress' ? ' · on Q' + r.question : '') + '</div>';
      var left = r.status === 'in_progress' ? '<span class="tabular' + (r.remaining < 300 ? ' text-danger fw-semibold' : '') + '">' + dur(r.remaining) + '</span>' : (r.score != null ? '<span class="tabular fw-semibold">' + r.score.toFixed(1) + '%</span>' : '—');
      var viol = r.status === 'assigned' ? '' : (r.violations ? '<span class="badge rounded-pill ' + (r.violations >= 3 ? 'text-bg-danger' : 'text-bg-warning') + '">' + r.violations + '</span>' : '<span class="text-muted">0</span>');
      var cam = r.snap ? '<img class="snap-thumb" src="' + esc(r.snap) + '" alt="Camera" data-snap="' + esc(r.snap) + '" data-name="' + esc(r.name) + '" data-ago="' + r.snap_ago + '">' : '<span class="text-muted small">—</span>';
      var actions = r.status === 'assigned' ? '' : '<a class="btn btn-light btn-sm" href="' + ATTEMPT_URL + '?id=' + r.id + '">View</a>';
      if (r.status === 'in_progress') {
        actions = (r.locked ? '<button class="btn btn-primary btn-sm" data-unlock="' + r.id + '">Unlock</button> ' : '<button class="btn btn-light btn-sm" data-lock="' + r.id + '" title="Pause this candidate\'s exam">Lock</button> ')
          + '<button class="btn btn-light btn-sm" data-time="' + r.id + '">+5 min</button> <button class="btn btn-light btn-sm" data-submit="' + r.id + '">Submit</button> ' + actions;
      }
      return '<tr class="' + (r.locked ? 'is-locked' : '') + '"><td><div class="mon-cand">' + photo(r) + '<div><span class="fw-semibold">' + esc(r.name) + '</span><span class="sub">' + esc(r.reg_no) + (r.level ? ' · ' + esc(r.level) : '') + (r.ip ? ' · ' + esc(r.ip) : '') + '</span></div></div></td>'
        + (SITTING ? '<td class="small">' + esc(r.paper) + '</td>' : '')
        + '<td>' + chip(r) + '</td><td>' + prog + '</td><td class="text-end">' + left + '</td>'
        + '<td class="text-end small' + (stale(r) ? ' text-danger fw-semibold' : ' text-muted') + '">' + (r.status === 'in_progress' ? ago(r.seen_ago) : '') + '</td>'
        + '<td class="text-center">' + viol + '</td><td class="text-center">' + cam + '</td><td class="text-end text-nowrap">' + actions + '</td></tr>';
    }).join('');
    $('rows').innerHTML = html || '<tr><td colspan="9" class="empty">Nobody matches.</td></tr>';
  }

  function renderFeed(events) {
    var newest = events.length ? events[0].id : 0;
    if (!firstLoad && newest > lastAlert && events.some(function (e) { return e.id > lastAlert && (e.violation || e.type === 'locked'); })) {
      document.title = '(!) Live monitor';
      setTimeout(function () { document.title = 'Live monitor'; }, 8000);
    }
    lastAlert = Math.max(lastAlert, newest);
    firstLoad = false;
    $('alertCount').textContent = events.filter(function (e) { return e.violation; }).length + ' violations';
    $('feed').innerHTML = events.length ? events.map(function (e) {
      var cls = e.violation ? 'v' : (e.type === 'locked' || e.type === 'unlocked' ? 'l' : '');
      return '<div class="item ' + cls + '"><span class="bullet"></span><div class="flex-grow-1"><div><a href="' + ATTEMPT_URL + '?id=' + e.attempt + '" class="fw-semibold text-decoration-none">' + esc(e.name) + '</a> <span class="text-muted">' + esc(e.reg_no) + '</span></div><div>' + esc(e.label) + (e.detail ? ' <span class="text-muted">— ' + esc(e.detail) + '</span>' : '') + '</div></div><span class="when">' + esc(e.time) + '</span></div>';
    }).join('') : '<div class="empty small">No alerts yet.</div>';
  }

  function fillPrograms() {
    var sel = $('progFilter'), cur = sel.value, seen = {};
    rows.forEach(function (r) { if (r.program) seen[r.program] = 1; });
    var opts = Object.keys(seen).sort();
    if (sel.options.length - 1 === opts.length) return;
    sel.innerHTML = '<option value="">All</option>' + opts.map(function (p) { return '<option' + (p === cur ? ' selected' : '') + '>' + esc(p) + '</option>'; }).join('');
  }

  function load() {
    return fetch(API + '?action=monitor&' + QUERY, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (res) { if (res.ok) { rows = res.rows; fillPrograms(); render(); renderFeed(res.events || []); $('updated').textContent = 'live · updated ' + res.time; } })
      .catch(function () { $('updated').textContent = 'connection problem, retrying…'; });
  }

  $('rows').addEventListener('click', function (e) {
    var t = e.target.closest('[data-time]'), s = e.target.closest('[data-submit]'), u = e.target.closest('[data-unlock]'), l = e.target.closest('[data-lock]'), img = e.target.closest('[data-snap]');
    if (t) post({ action: 'add_time', attempt: t.getAttribute('data-time'), minutes: 5 });
    if (u) post({ action: 'unlock', attempt: u.getAttribute('data-unlock') });
    if (l && confirm('Lock this candidate\'s exam? Their screen is covered and their clock stops until you unlock it.')) post({ action: 'lock', attempt: l.getAttribute('data-lock') });
    if (s && confirm('Submit this candidate\'s paper now with the answers they have chosen?')) post({ action: 'submit', attempt: s.getAttribute('data-submit') });
    if (img) {
      $('snapImg').src = img.getAttribute('data-snap');
      $('snapTitle').textContent = img.getAttribute('data-name');
      $('snapWhen').textContent = 'Taken ' + ago(+img.getAttribute('data-ago'));
      bootstrap.Modal.getOrCreateInstance($('snapModal')).show();
    }
  });
  $('allTime').addEventListener('click', function () {
    var ids = rows.filter(function (r) { return r.status === 'in_progress'; }).map(function (r) { return r.id; });
    if (!ids.length) { alert('Nobody is writing right now.'); return; }
    var m = prompt('How many minutes should be added for all ' + ids.length + ' candidate(s) writing?', '10');
    if (m && +m > 0) post({ action: 'add_time', ids: ids, minutes: m });
  });
  $('announceForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var f = e.target;
    post({ action: 'announce', message: f.message.value, to: f.to.value, level: f.level.value }).then(function (res) {
      if (res.ok) { f.reset(); bootstrap.Modal.getInstance($('announceModal')).hide(); }
    });
  });
  $('filter').addEventListener('input', render);
  $('statusFilter').addEventListener('change', render);
  $('progFilter').addEventListener('change', render);
  load();
  setInterval(load, 5000);
})();
</script>
<?php endif; ?>
<?php admin_end(); ?>
