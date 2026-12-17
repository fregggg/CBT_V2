/* Exam screen. The server owns time, scoring and proctoring rules; this file shows the paper,
   saves answers, keeps the candidate in full screen and reports what happens. */
(function () {
  'use strict';

  var X = window.EXAM;
  var Q = X.questions;
  var P = X.proctor;
  var LETTERS = ['A', 'B', 'C', 'D', 'E'];
  var storeKey = 'cbt-' + X.attempt + '-';
  var $ = function (id) { return document.getElementById(id); };

  // ------------------------------------------------------------ local storage (survives reloads and power cuts)
  function load(name, fallback) {
    try { var v = localStorage.getItem(storeKey + name); return v === null ? fallback : JSON.parse(v); } catch (e) { return fallback; }
  }
  function store(name, value) {
    try { localStorage.setItem(storeKey + name, JSON.stringify(value)); } catch (e) { /* storage full or disabled */ }
  }

  // Changes not yet confirmed by the server: { questionId: {c: 'B'} or {f: true} or both }
  var pending = load('pending', {});
  var events = load('events', []);     // proctoring reports not yet delivered
  var since = load('since', 0);
  var finished = false;
  var locked = !!P.locked;
  var reviewOpen = false;

  // Continue exactly where the candidate was: the server knows the question on screen,
  // and this computer knows it even better if it had changes the server never received.
  var current = X.position;
  if (Object.keys(pending).length && load('current', null) !== null) current = load('current', 0);
  current = Math.max(0, Math.min(current, Q.length - 1));

  // Show unsent changes from before a reload on top of what the server knows.
  Q.forEach(function (q) {
    var p = pending[q.id];
    if (p) {
      if ('c' in p) q.choice = p.c;
      if ('f' in p) q.flagged = p.f;
    }
  });

  // ------------------------------------------------------------ rendering
  var CHECK = '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>';
  var RIGHT = '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18l6-6-6-6"/></svg>';
  var show = 'all';          // navigator filter: all, unanswered, flagged
  var BLOCK = 50;            // long papers are shown 50 questions at a time
  var palBlock = 0;   // which block of 50 the navigator shows (not to be confused with block(), the message screen)

  function render() {
    var q = Q[current];
    $('qNum').textContent = 'Question ' + (current + 1);
    $('qBadge').textContent = current + 1;
    var st = $('qState');
    st.textContent = q.choice ? 'Answered' : 'Not answered';
    st.className = 'q-state' + (q.choice ? ' done' : '');
    $('qFlagged').classList.toggle('d-none', !q.flagged);
    $('qText').textContent = q.body;
    var fig = $('qFigure');
    if (q.image) { $('qImg').src = q.image; fig.classList.remove('d-none'); } else { fig.classList.add('d-none'); $('qImg').removeAttribute('src'); }
    var box = $('qOptions');
    box.innerHTML = '';
    q.options.forEach(function (opt, i) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'opt-btn' + (q.choice === opt.key ? ' selected' : '');
      b.setAttribute('role', 'radio');
      b.setAttribute('aria-checked', q.choice === opt.key ? 'true' : 'false');
      var l = document.createElement('span');
      l.className = 'letter';
      l.textContent = LETTERS[i];
      var t = document.createElement('span');
      t.className = 'txt';
      t.textContent = opt.text;
      var tick = document.createElement('span');
      tick.className = 'tick';
      tick.innerHTML = CHECK;
      b.appendChild(l);
      b.appendChild(t);
      b.appendChild(tick);
      b.addEventListener('click', function () { choose(opt.key); });
      box.appendChild(b);
    });
    $('prevBtn').disabled = current === 0;
    $('mPrev').disabled = current === 0;
    $('mCur').textContent = current + 1;
    var last = current === Q.length - 1;
    $('mNext').innerHTML = last ? '<span>Review</span>' + CHECK : '<span>Next</span>' + RIGHT;
    var nb = $('nextBtn');
    nb.className = 'btn ' + (last ? 'btn-finish' : 'btn-next');
    nb.innerHTML = last ? '<span>Review &amp; submit</span>' + CHECK : '<span>Next</span>' + RIGHT;
    var fb = $('flagBtn');
    fb.classList.toggle('active', !!q.flagged);
    fb.setAttribute('aria-pressed', q.flagged ? 'true' : 'false');
    fb.querySelector('span').textContent = q.flagged ? 'Flagged' : 'Flag';
    $('clearBtn').disabled = !q.choice;
    if (Q.length > BLOCK + 10) palBlock = Math.floor(current / BLOCK);
    renderPalette();
    store('current', current);
  }

  function visible(q) {
    if (show === 'unanswered') return !q.choice;
    if (show === 'flagged') return !!q.flagged;
    if (show === 'answered') return !!q.choice;
    return true;
  }

  function renderPalette() {
    var pal = $('palette');
    var blocked = Q.length > BLOCK + 10 && show === 'all';
    // Block selector (1–50, 51–100, …) for long papers.
    var bl = $('palBlocks');
    bl.classList.toggle('d-none', !blocked);
    if (blocked && !bl.children.length) {
      for (var s = 0; s < Q.length; s += BLOCK) {
        var bb = document.createElement('button');
        bb.type = 'button';
        bb.textContent = (s + 1) + '–' + Math.min(Q.length, s + BLOCK);
        bb.setAttribute('data-b', s / BLOCK);
        bb.addEventListener('click', function () { palBlock = +this.getAttribute('data-b'); renderPalette(); });
        bl.appendChild(bb);
      }
    }
    Array.prototype.forEach.call(bl.children, function (b, i) {
      var from = i * BLOCK, to = Math.min(Q.length, from + BLOCK), done = 0;
      for (var k = from; k < to; k++) if (Q[k].choice) done++;
      b.className = (i === palBlock ? 'on' : '') + (done === to - from ? ' full' : '');
      b.title = done + ' of ' + (to - from) + ' answered';
    });
    if (pal.children.length !== Q.length) {
      pal.innerHTML = '';
      Q.forEach(function (q, i) {
        var b = document.createElement('button');
        b.type = 'button';
        b.textContent = i + 1;
        b.addEventListener('click', function () { go(i); });
        pal.appendChild(b);
      });
    }
    var answered = 0, flagged = 0, shown = 0;
    Q.forEach(function (q, i) {
      var b = pal.children[i];
      if (q.choice) answered++;
      if (q.flagged) flagged++;
      var inBlock = !blocked || Math.floor(i / BLOCK) === palBlock;
      var on = inBlock && visible(q);
      b.style.display = on ? '' : 'none';
      if (on) shown++;
      b.className = (q.choice ? 'answered' : '') + (q.flagged ? ' flagged' : '') + (i === current ? ' current' : '');
      b.setAttribute('aria-label', 'Question ' + (i + 1) + (q.choice ? ', answered' : ', not answered') + (q.flagged ? ', flagged' : ''));
    });
    $('palEmpty').classList.toggle('d-none', shown > 0);
    $('palEmpty').textContent = show === 'flagged' ? 'No question is flagged.' : show === 'unanswered' ? 'Every question is answered.' : 'Nothing here.';
    $('answeredCount').textContent = answered;
    $('cAnswered').textContent = answered;
    $('cLeft').textContent = Q.length - answered;
    $('cFlagged').textContent = flagged;
    var pct = Q.length ? Math.round(answered * 100 / Q.length) : 0;
    $('pct').textContent = pct;
    $('progressBar').style.width = pct + '%';
    $('mAns').textContent = answered;
    $('mBar').style.width = pct + '%';
    var cur = pal.children[current];
    if (cur && cur.style.display !== 'none' && cur.scrollIntoView) cur.scrollIntoView({ block: 'nearest' });
  }

  function setShow(v) {
    show = v;
    document.querySelectorAll('#xSide .pal-tabs button').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-show') === (v === 'answered' ? 'all' : v)); });
    renderPalette();
  }
  document.querySelectorAll('#xSide .pal-tabs button').forEach(function (b) {
    b.addEventListener('click', function () { setShow(b.getAttribute('data-show')); });
  });
  document.querySelectorAll('.counter').forEach(function (b) {
    b.addEventListener('click', function () { var f = b.getAttribute('data-filter'); setShow(show === f ? 'all' : f); });
  });

  // ------------------------------------------------------------ toast, phone action bar, question drawer
  var toastTimer = null;
  function toast(text) {
    var t = $('xToast');
    t.querySelector('span').textContent = text;
    t.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { t.classList.remove('show'); }, 1800);
  }
  function drawer(open) {
    $('xSide').classList.toggle('open', open);
    $('xBackdrop').classList.toggle('show', open);
  }
  $('mQuestions').addEventListener('click', function () { drawer(true); });
  $('drawerClose').addEventListener('click', function () { drawer(false); });
  $('xBackdrop').addEventListener('click', function () { drawer(false); });
  $('palette').addEventListener('click', function () { if (window.matchMedia('(max-width: 991.98px)').matches) drawer(false); });
  $('mPrev').addEventListener('click', function () { go(current - 1); });
  $('mNext').addEventListener('click', function () { if (current === Q.length - 1) openReview(); else go(current + 1); });
  $('mFinish').addEventListener('click', function () { openReview(); });

  // The camera preview can be moved out of the way.
  (function () {
    var box = $('camBox'), head = $('camHead');
    if (!box || !head) return;
    var sx, sy, ox, oy;
    head.addEventListener('mousedown', function (e) {
      if (getComputedStyle(box).position !== 'fixed') return; // docked in the question panel on large screens
      var r = box.getBoundingClientRect(); sx = e.clientX; sy = e.clientY; ox = r.left; oy = r.top;
      function move(ev) { box.style.left = Math.max(0, ox + ev.clientX - sx) + 'px'; box.style.top = Math.max(64, oy + ev.clientY - sy) + 'px'; box.style.right = 'auto'; box.style.bottom = 'auto'; }
      function up() { document.removeEventListener('mousemove', move); document.removeEventListener('mouseup', up); }
      document.addEventListener('mousemove', move); document.addEventListener('mouseup', up);
    });
  })();

  // ------------------------------------------------------------ text size (remembered on this computer)
  var SIZES = [0.9, 1, 1.12, 1.25, 1.4];
  var sizeIdx = Math.max(0, Math.min(SIZES.length - 1, load('size', 1)));
  function applySize() {
    document.documentElement.style.setProperty('--qscale', SIZES[sizeIdx]);
    $('fontDown').disabled = sizeIdx === 0;
    $('fontUp').disabled = sizeIdx === SIZES.length - 1;
    store('size', sizeIdx);
  }
  $('fontDown').addEventListener('click', function () { sizeIdx = Math.max(0, sizeIdx - 1); applySize(); });
  $('fontUp').addEventListener('click', function () { sizeIdx = Math.min(SIZES.length - 1, sizeIdx + 1); applySize(); });
  applySize();

  // ------------------------------------------------------------ review page
  var reviewShow = 'all';
  function openReview() {
    if (locked || finished) return;
    reviewOpen = true;
    $('review').classList.remove('d-none');
    $('reviewSearch').value = '';
    renderReview();
    $('reviewList').scrollTop = 0;
  }
  function closeReview() { reviewOpen = false; $('review').classList.add('d-none'); }
  function renderReview() {
    var a = 0, f = 0, term = $('reviewSearch').value.trim().toLowerCase();
    var html = [];
    Q.forEach(function (q, i) {
      if (q.choice) a++;
      if (q.flagged) f++;
      if (reviewShow === 'unanswered' && q.choice) return;
      if (reviewShow === 'flagged' && !q.flagged) return;
      if (term && q.body.toLowerCase().indexOf(term) < 0 && String(i + 1) !== term) return;
      var idx = -1;
      q.options.forEach(function (o, k) { if (o.key === q.choice) idx = k; });
      var ans = idx >= 0
        ? '<span class="r-ans"><b>' + LETTERS[idx] + '</b>' + esc(q.options[idx].text) + '</span>'
        : '<span class="r-none">Not answered</span>';
      html.push('<button type="button" class="r-item' + (q.choice ? '' : ' empty') + (q.flagged ? ' flag' : '') + '" data-i="' + i + '">'
        + '<span class="r-num">' + (i + 1) + '</span>'
        + '<span class="r-body"><span class="r-q">' + esc(q.body.length > 180 ? q.body.slice(0, 180) + '…' : q.body) + (q.image ? ' <span class="r-pic">picture</span>' : '') + '</span>' + ans + '</span>'
        + (q.flagged ? '<span class="r-flag" title="Flagged"></span>' : '') + '</button>');
    });
    $('rA').textContent = a;
    $('rU').textContent = Q.length - a;
    $('rF').textContent = f;
    $('reviewList').innerHTML = html.join('') || '<div class="pal-empty">No question matches.</div>';
  }
  function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
  $('reviewList').addEventListener('click', function (e) {
    var it = e.target.closest('[data-i]');
    if (it) { closeReview(); go(+it.getAttribute('data-i')); }
  });
  document.querySelectorAll('#reviewTabs button').forEach(function (b) {
    b.addEventListener('click', function () {
      reviewShow = b.getAttribute('data-show');
      document.querySelectorAll('#reviewTabs button').forEach(function (x) { x.classList.toggle('on', x === b); });
      renderReview();
    });
  });
  $('reviewSearch').addEventListener('input', renderReview);
  $('reviewClose').addEventListener('click', closeReview);
  $('reviewBack').addEventListener('click', closeReview);
  $('reviewSubmit').addEventListener('click', function () { closeReview(); openSubmit(); });
  $('reviewBtn').addEventListener('click', openReview);

  // Pictures open full size.
  $('qImg').addEventListener('click', function () { $('lightImg').src = this.src; $('lightbox').classList.remove('d-none'); });
  $('lightbox').addEventListener('click', function () { this.classList.add('d-none'); });

  var posTimer = null;
  function go(i) {
    if (i < 0 || i >= Q.length) return;
    current = i;
    render();
    window.scrollTo({ top: 0 });
    // Tell the server where the candidate is, so a power cut does not lose their place.
    clearTimeout(posTimer);
    posTimer = setTimeout(function () { sync(); }, 1500);
  }

  // ------------------------------------------------------------ answering
  function queue(q, change) {
    var p = pending[q.id] || {};
    for (var k in change) p[k] = change[k];
    pending[q.id] = p;
    store('pending', pending);
    sync();
  }

  function choose(key) {
    if (finished || locked || gateOpen) return;
    var q = Q[current];
    q.choice = key;
    queue(q, { c: key });
    render();
    toast('Answer ' + LETTERS[q.options.map(function (o) { return o.key; }).indexOf(key)] + ' saved for question ' + (current + 1));
  }

  $('clearBtn').addEventListener('click', function () {
    var q = Q[current];
    if (!q.choice || locked) return;
    q.choice = null;
    queue(q, { c: null });
    render();
  });

  $('flagBtn').addEventListener('click', function () {
    var q = Q[current];
    if (locked) return;
    q.flagged = !q.flagged;
    queue(q, { f: q.flagged });
    render();
    toast(q.flagged ? 'Question ' + (current + 1) + ' flagged for review' : 'Flag removed');
  });

  $('prevBtn').addEventListener('click', function () { go(current - 1); });
  $('nextBtn').addEventListener('click', function () {
    if (current === Q.length - 1) openReview(); else go(current + 1);
  });

  // ------------------------------------------------------------ saving
  var inflight = false, again = false, retryTimer = null, failures = 0;

  function setSaveState(kind, text) {
    var el = $('saveState');
    el.className = 'save-state ' + kind;
    el.textContent = text;
    el.title = text;
    $('xOffline').classList.toggle('d-none', kind !== 'offline');
    var conn = $('sConn');
    if (conn) { conn.textContent = kind === 'offline' ? 'Offline' : 'Online'; conn.className = kind === 'offline' ? 'bad' : 'ok'; }
  }

  function sync(submitReason) {
    if (finished && !submitReason) return Promise.resolve();
    if (inflight) {
      if (submitReason) {
        // Wait for the save in progress, then submit.
        return new Promise(function (resolve) { setTimeout(resolve, 300); }).then(function () { return sync(submitReason); });
      }
      again = true;
      return Promise.resolve();
    }
    clearTimeout(retryTimer);
    inflight = true;
    var sent = JSON.parse(JSON.stringify(pending));
    var ops = Object.keys(sent).map(function (id) {
      var o = { q: +id };
      for (var k in sent[id]) o[k] = sent[id][k];
      return o;
    });
    var sentEvents = events.slice(0, 20);
    if (ops.length) setSaveState('saving', 'Saving…');

    return fetch(X.api, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify({ attempt: X.attempt, token: X.token, csrf: X.csrf, ops: ops, pos: current, events: sentEvents, since: since, submit: submitReason || false })
    }).then(function (r) {
      return r.json().catch(function () { throw new Error('bad response'); });
    }).then(function (res) {
      inflight = false;
      failures = 0;
      // Drop the changes and reports the server now has (unless answers changed again meanwhile).
      Object.keys(sent).forEach(function (id) {
        if (JSON.stringify(pending[id]) === JSON.stringify(sent[id])) delete pending[id];
      });
      store('pending', pending);
      if (res.ok || res.status === 'submitted') { events.splice(0, sentEvents.length); store('events', events); }

      if (res.status === 'submitted') { done(res.redirect); return res; }
      if (res.status === 'taken_over') { block('Exam opened elsewhere', res.error); return res; }
      if (!res.ok) {
        if (res.reload) { block('Please sign in again', res.error, true); return res; }
        throw new Error(res.error || 'error');
      }
      if (submitReason === 'timeout') {
        // The server still has time for this candidate (e.g. their clock was stopped while offline).
        finished = false;
        blockModal.hide();
      }
      if (typeof res.remaining === 'number') setClock(res.remaining);
      applyProctorState(res);
      (res.announcements || []).forEach(function (a) {
        notice(a.message, a.level === 'warning' ? 'warning' : 'primary', 'Announcement');
        since = Math.max(since, +a.id);
      });
      store('since', since);
      setSaveState('ok', Object.keys(pending).length ? 'Saving…' : 'All answers saved');
      if (again || Object.keys(pending).length || events.length) { again = false; setTimeout(sync, 150); }
      return res;
    }).catch(function () {
      inflight = false;
      failures++;
      setSaveState('offline', 'Offline: answers kept on this computer');
      if (submitReason) throw new Error('offline'); // trySubmit() retries
      retryTimer = setTimeout(function () { sync(); }, Math.min(15000, 2000 * failures));
    });
  }

  // Heartbeat keeps the clock in step, fetches announcements and, while locked, watches for the unlock.
  setInterval(function () { if (!inflight && !locked) sync(); }, 20000);
  setInterval(function () { if (!inflight && locked) sync(); }, 5000);
  window.addEventListener('online', function () { sync(); });

  // ------------------------------------------------------------ clock
  var endAt = 0, frozen = null, warned = {}, lastLeft = null;
  function setClock(remaining) { endAt = Date.now() + remaining * 1000; if (frozen !== null) frozen = remaining; }
  setClock(X.remaining);
  // A short paper must not look "nearly over" from its first second: the amber and red
  // colours start at 5 and 1 minutes, but never earlier than half / a fifth of the paper.
  var total = Math.max(X.duration || 0, X.remaining || 0);
  var warnAt = Math.min(300, Math.floor(total / 2)), dangerAt = Math.min(60, Math.floor(total / 5));

  function tick() {
    var left = frozen !== null ? Math.max(0, frozen) : Math.max(0, Math.round((endAt - Date.now()) / 1000));
    var h = Math.floor(left / 3600), m = Math.floor(left % 3600 / 60), s = left % 60;
    $('timerText').textContent = (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(s).padStart(2, '0');
    var t = $('timer');
    t.classList.toggle('warn', left <= warnAt && left > dangerAt);
    t.classList.toggle('danger', left <= dangerAt);
    t.classList.toggle('paused', frozen !== null);
    if (frozen !== null) return;
    // "N minutes left" is announced only when the clock actually crosses that mark while the
    // candidate is writing, never on opening (or resuming) the paper.
    if (lastLeft !== null) {
      [10, 5, 1].forEach(function (min) {
        if (lastLeft > min * 60 && left <= min * 60 && !warned[min]) {
          warned[min] = true;
          notice(min + (min === 1 ? ' minute' : ' minutes') + ' left.', 'warning', 'Time');
        }
      });
    }
    lastLeft = left;
    if (left <= 0 && !finished) timeUp();
  }
  setInterval(tick, 1000);

  function timeUp() {
    finished = true;
    block('Time is up', 'Your exam is being submitted with the answers you chose…', false, true);
    trySubmit('timeout');
  }

  function trySubmit(reason) {
    sync(reason).catch(function () {
      $('blockText').textContent = 'No connection to the server. Your answers are kept on this computer. Do not close this page: it will submit as soon as the connection returns.';
      setTimeout(function () { trySubmit(reason); }, 4000);
    });
  }

  // ------------------------------------------------------------ submit
  var submitModal = new bootstrap.Modal($('submitModal'));
  function openSubmit() {
    if (locked) return;
    var unanswered = Q.filter(function (q) { return !q.choice; }).length;
    var flagged = Q.filter(function (q) { return q.flagged; }).length;
    $('sA').textContent = Q.length - unanswered;
    $('sU').textContent = unanswered;
    $('sF').textContent = flagged;
    var warn = [];
    if (unanswered) warn.push(unanswered + (unanswered === 1 ? ' question is' : ' questions are') + ' not answered and will score nothing.');
    if (flagged) warn.push(flagged + (flagged === 1 ? ' question is' : ' questions are') + ' still flagged for review.');
    $('submitWarnText').textContent = warn.join(' ');
    $('submitWarn').classList.toggle('d-none', !warn.length);
    submitModal.show();
  }
  $('submitBtn').addEventListener('click', openReview);
  $('submitTop').addEventListener('click', openReview);
  $('confirmSubmit').addEventListener('click', function () {
    finished = true;
    submitModal.hide();
    block('Submitting', 'Saving your answers and submitting your exam…', false, true);
    trySubmit('candidate');
  });

  function done(redirect) {
    finished = true;
    stopCamera();
    try { ['pending', 'since', 'current', 'events'].forEach(function (k) { localStorage.removeItem(storeKey + k); }); } catch (e) {}
    if (document.fullscreenElement && document.exitFullscreen) document.exitFullscreen().catch(function () {});
    window.location.replace(redirect);
  }

  var blockModal = new bootstrap.Modal($('blockModal'));
  function block(title, text, reload, noAction) {
    finished = true;
    hideGate();
    $('blockTitle').textContent = title;
    $('blockText').textContent = text;
    var a = $('blockAction');
    a.classList.toggle('d-none', !!noAction);
    if (reload) { a.textContent = 'Sign in again'; }
    blockModal.show();
  }

  // ------------------------------------------------------------ notices
  function notice(text, kind, title) {
    var d = document.createElement('div');
    d.className = 'alert alert-' + kind + ' shadow alert-dismissible fade show';
    d.setAttribute('role', 'alert');
    var s = document.createElement('strong');
    s.textContent = title + ': ';
    d.appendChild(s);
    d.appendChild(document.createTextNode(text));
    var c = document.createElement('button');
    c.type = 'button'; c.className = 'btn-close'; c.setAttribute('data-bs-dismiss', 'alert'); c.setAttribute('aria-label', 'Close');
    d.appendChild(c);
    $('notices').appendChild(d);
    setTimeout(function () { if (d.parentNode) d.remove(); }, title === 'Announcement' ? 60000 : 12000);
  }

  // ------------------------------------------------------------ proctoring
  var fsSupported = !!(document.documentElement.requestFullscreen && document.fullscreenEnabled !== false);
  var armed = false;          // the candidate has entered the paper; from now on leaving counts
  var gateOpen = false;
  var away = false;
  // While the screen is switching to full screen and the browser asks for the camera, focus
  // briefly moves to the browser's own prompts. That is not the candidate leaving.
  var settleUntil = 0, camAsking = false;
  function settling() { return camAsking || Date.now() < settleUntil; }
  var violations = P.violations || 0;
  var lastReport = {};

  function report(type, detail) {
    // Throttle repeated minor reports (keys, copy) to one per type every 10 seconds.
    if ((type === 'blocked_key' || type === 'copy_attempt') && lastReport[type] && Date.now() - lastReport[type] < 10000) return;
    lastReport[type] = Date.now();
    events.push({ type: type, detail: detail || '' });
    if (events.length > 100) events = events.slice(-100);
    store('events', events);
  }

  function showViolations() {
    var el = $('sViol');
    if (el) {
      el.textContent = violations + (P.max ? ' of ' + P.max : '');
      el.className = 'tabular' + (violations ? ' bad' : '');
    }
  }

  function gate(kind) {
    var g = $('gate'), btn = $('gateBtn');
    gateOpen = true;
    g.classList.remove('d-none');
    g.setAttribute('data-kind', kind);
    $('gateRules').classList.toggle('d-none', kind !== 'begin' || !P.on);
    $('gateWait').classList.toggle('d-none', kind !== 'locked');
    btn.classList.toggle('d-none', kind === 'locked');
    if (kind === 'begin') {
      $('gateTitle').textContent = X.resumed ? 'Welcome back' : 'Proctored examination';
      $('gateText').textContent = X.resumed
        ? 'Your answers are safe and you will continue on question ' + (current + 1) + '. Confirm that this is you, then continue.'
        : 'Confirm that this is you and read the rules below. The clock is already running.';
      btn.querySelector('span').textContent = fsSupported ? (X.resumed ? 'Continue in full screen' : 'Enter full screen and begin') : (X.resumed ? 'Continue' : 'Begin');
    } else if (kind === 'return') {
      $('gateTitle').textContent = 'You left the exam screen';
      $('gateText').textContent = 'This has been recorded and reported to the invigilator' + (P.max ? ' (violation ' + violations + ' of ' + P.max + ')' : '') + '. Return to full screen to continue. Your clock is still running.';
      btn.querySelector('span').textContent = 'Return to the exam';
    } else if (kind === 'locked') {
      $('gateTitle').textContent = 'Exam locked';
      $('gateText').textContent = (P.reason || 'Too many violations.') + ' Raise your hand and wait for the invigilator. Your answers are safe and your clock is stopped.';
    }
  }
  function hideGate() { gateOpen = false; $('gate').classList.add('d-none'); }

  $('gateBtn').addEventListener('click', function () {
    var start = function () {
      hideGate();
      settleUntil = Date.now() + (armed ? 600 : 3000);
      if (!armed) { armed = true; report('page_opened', X.resumed ? 'Resumed on question ' + (current + 1) : 'Paper opened'); startCamera(); sync(); }
    };
    if (fsSupported && !document.fullscreenElement) {
      document.documentElement.requestFullscreen({ navigationUI: 'hide' }).then(start).catch(function () {
        notice('Full screen could not be started. Please call the invigilator.', 'warning', 'Full screen');
        start();
      });
    } else {
      start();
    }
  });

  function violation(type, detail) {
    if (!P.on || !armed || finished || locked || away || settling()) return;
    away = true;
    violations++;
    report(type, detail);
    showViolations();
    sync();
  }
  function back() {
    if (!away || finished) return;
    away = false;
    if (locked) return;
    if (P.on && fsSupported && !document.fullscreenElement) gate('return');
    else if (!P.on) notice('Leaving the exam page is recorded and reported to the invigilator.', 'warning', 'Warning');
    else notice('Leaving the exam screen was recorded' + (P.max ? ' (' + violations + ' of ' + P.max + ')' : '') + '.', 'warning', 'Proctoring');
  }

  function applyProctorState(res) {
    if (typeof res.violations === 'number') { violations = res.violations; showViolations(); }
    if (res.locked && !locked) {
      locked = true;
      P.reason = res.lock_reason;
      frozen = Math.max(0, res.remaining);
      submitModal.hide();
      closeReview();
      gate('locked');
    } else if (!res.locked && locked) {
      locked = false;
      frozen = null;
      setClock(res.remaining);
      hideGate();
      notice('The invigilator has unlocked your exam. Your clock is running again.', 'success', 'Unlocked');
      if (P.on && fsSupported && !document.fullscreenElement) gate('return');
    }
  }

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      if (P.on) violation('left_page', 'Switched to another tab or window');
      else if (armed && !finished && !away && !settling()) { away = true; report('left_page', 'Switched to another tab or window'); }
    } else back();
  });
  window.addEventListener('blur', function () {
    if (!armed || gateOpen || settling()) return;
    if (P.on) violation('left_page', 'The exam window lost focus');
    else if (!finished && !away) { away = true; report('left_page', 'The exam window lost focus'); }
  });
  window.addEventListener('focus', function () { if (!document.hidden) back(); });
  document.addEventListener('fullscreenchange', function () {
    if (document.fullscreenElement || !P.on || !armed || finished) return;
    if (settling()) { if (!locked) gate('begin'); return; }
    if (!away) violation('fullscreen_exit', 'Left full screen');
    if (!locked && !document.hidden && document.hasFocus()) { away = false; gate('return'); }
  });

  ['contextmenu', 'copy', 'cut', 'paste', 'dragstart', 'selectstart'].forEach(function (ev) {
    document.addEventListener(ev, function (e) {
      if (e.target.closest && e.target.closest('input')) return;
      e.preventDefault();
      if (ev !== 'selectstart' && ev !== 'dragstart') report('copy_attempt', ev);
    });
  });
  window.addEventListener('beforeprint', function () { report('copy_attempt', 'print'); });
  // A page being reloaded or closed must not save over the screen that replaces it.
  window.addEventListener('pagehide', function () { finished = true; stopCamera(); });
  window.addEventListener('beforeunload', function (e) {
    if (finished) return;
    if (P.on || Object.keys(pending).length) { e.preventDefault(); e.returnValue = ''; }
  });

  // ------------------------------------------------------------ keyboard
  document.addEventListener('keydown', function (e) {
    var k = (e.key || '').toUpperCase();
    // Shortcuts that open tools, save, print, reload or copy are blocked and reported.
    var blocked = e.key === 'F12' || e.key === 'F5' || e.key === 'PrintScreen'
      || ((e.ctrlKey || e.metaKey) && ['C', 'V', 'X', 'A', 'S', 'P', 'U', 'R', 'F', 'G', 'O', 'N', 'T'].indexOf(k) >= 0)
      || ((e.ctrlKey || e.metaKey) && e.shiftKey && ['I', 'J', 'C', 'K'].indexOf(k) >= 0);
    if (blocked) {
      e.preventDefault();
      e.stopPropagation();
      report('blocked_key', (e.ctrlKey ? 'Ctrl+' : '') + (e.shiftKey ? 'Shift+' : '') + e.key);
      return;
    }
    if (e.key === 'Escape') { $('lightbox').classList.add('d-none'); if (reviewOpen) closeReview(); }
    if (finished || locked || gateOpen || reviewOpen || e.ctrlKey || e.metaKey || e.altKey) return;
    if (document.querySelector('.modal.show')) return;
    if (!$('calc').classList.contains('d-none') && $('calc').contains(document.activeElement)) return;
    var idx = LETTERS.indexOf(k);
    var q = Q[current];
    if (idx >= 0 && q.options[idx]) { choose(q.options[idx].key); e.preventDefault(); }
    else if (e.key === 'ArrowRight' || k === 'N') { go(current + 1); e.preventDefault(); }
    else if (e.key === 'ArrowLeft' || k === 'P') { go(current - 1); e.preventDefault(); }
    else if (k === 'F') { $('flagBtn').click(); e.preventDefault(); }
  }, true);
  document.addEventListener('keyup', function (e) {
    if (e.key === 'PrintScreen') { report('blocked_key', 'PrintScreen'); try { navigator.clipboard.writeText(''); } catch (x) {} }
  });

  // ------------------------------------------------------------ camera snapshots
  var stream = null, camTimer = null;
  function camStatus(text, ok) { var el = $('sCam'); if (el) { el.textContent = text; el.className = ok ? 'ok' : 'bad'; } }
  function startCamera() {
    if (!P.webcam || stream) return;
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { camStatus('Not available'); report('camera_blocked', 'This browser cannot use a camera here (HTTPS is required)'); return; }
    camAsking = true;
    var asked = function () { camAsking = false; settleUntil = Math.max(settleUntil, Date.now() + 1500); };
    navigator.mediaDevices.getUserMedia({ video: { width: 320, height: 240, facingMode: 'user' }, audio: false }).then(function (s) {
      asked();
      stream = s;
      var v = $('camView');
      v.srcObject = s;
      $('camBox').classList.remove('d-none');
      camStatus('On', true);
      setTimeout(snap, 4000);
      camTimer = setInterval(snap, 60000);
    }).catch(function (err) {
      asked();
      camStatus('Blocked');
      report('camera_blocked', err && err.name ? err.name : 'Camera refused');
      sync();
    });
  }
  function snap() {
    var v = $('camView');
    if (!stream || !v.videoWidth || finished) return;
    var c = document.createElement('canvas');
    c.width = 320; c.height = Math.round(320 * v.videoHeight / v.videoWidth);
    c.getContext('2d').drawImage(v, 0, 0, c.width, c.height);
    fetch(X.snapApi, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ attempt: X.attempt, token: X.token, csrf: X.csrf, image: c.toDataURL('image/jpeg', 0.6) })
    }).catch(function () {});
  }
  function stopCamera() {
    clearInterval(camTimer);
    if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
    stream = null;
  }

  // ------------------------------------------------------------ calculator (no eval)
  var calc = { display: '0', acc: null, op: null, fresh: true };
  function calcShow() { $('calcScreen').textContent = calc.display; }
  function apply(a, b, op) {
    switch (op) { case '+': return a + b; case '-': return a - b; case '*': return a * b; case '/': return b === 0 ? NaN : a / b; }
    return b;
  }
  function fmt(n) { return isFinite(n) ? String(+n.toPrecision(12)) : 'Error'; }
  function calcKey(k) {
    if (/^[0-9]$/.test(k)) {
      calc.display = (calc.fresh || calc.display === '0') ? k : (calc.display.length < 14 ? calc.display + k : calc.display);
      calc.fresh = false;
    } else if (k === '.') {
      if (calc.fresh) { calc.display = '0.'; calc.fresh = false; } else if (calc.display.indexOf('.') < 0) calc.display += '.';
    } else if (k === 'C') { calc = { display: '0', acc: null, op: null, fresh: true }; }
    else if (k === 'back') { calc.display = calc.display.length > 1 && !calc.fresh ? calc.display.slice(0, -1) : '0'; }
    else if (k === '%') { calc.display = fmt(parseFloat(calc.display) / 100); calc.fresh = true; }
    else if ('+-*/'.indexOf(k) >= 0) {
      var v = parseFloat(calc.display);
      if (calc.op && !calc.fresh) { calc.acc = apply(calc.acc, v, calc.op); calc.display = fmt(calc.acc); } else if (calc.acc === null || !calc.op) calc.acc = v;
      calc.op = k; calc.fresh = true;
    } else if (k === '=') {
      if (calc.op) { calc.display = fmt(apply(calc.acc, parseFloat(calc.display), calc.op)); calc.acc = null; calc.op = null; calc.fresh = true; }
    }
    calcShow();
  }
  $('calcKeys').addEventListener('click', function (e) { var b = e.target.closest('button'); if (b) calcKey(b.getAttribute('data-k')); });
  $('calcBtn').addEventListener('click', function () { $('calc').classList.toggle('d-none'); });
  $('calcClose').addEventListener('click', function () { $('calc').classList.add('d-none'); });
  (function drag() {
    var el = $('calc'), head = $('calcHead'), sx, sy, ox, oy;
    head.addEventListener('mousedown', function (e) {
      if (e.target.closest('button')) return;
      var r = el.getBoundingClientRect(); sx = e.clientX; sy = e.clientY; ox = r.left; oy = r.top;
      function move(ev) { el.style.left = (ox + ev.clientX - sx) + 'px'; el.style.top = (oy + ev.clientY - sy) + 'px'; el.style.right = 'auto'; el.style.bottom = 'auto'; }
      function up() { document.removeEventListener('mousemove', move); document.removeEventListener('mouseup', up); }
      document.addEventListener('mousemove', move); document.addEventListener('mouseup', up);
    });
  })();


  // ------------------------------------------------------------ start
  $('xLoading').classList.add('gone');
  if (!Q.length) {
    block('No questions', 'This exam has no questions. Please tell the invigilator.');
    return;
  }
  render();
  showViolations();
  if (locked) {
    frozen = Math.max(0, X.remaining);
    armed = true;
    gate('locked');
  } else if (P.on || X.resumed) {
    gate('begin');
  } else {
    armed = true;
    report('page_opened', 'Paper opened');
  }
  tick();
  sync();
  if (P.on && !fsSupported) report('no_fullscreen', navigator.userAgent.slice(0, 120));
})();
