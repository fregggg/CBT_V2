<?php
/** Candidate sign-in, with the entrance to the Exam Office. */
require __DIR__ . '/app/bootstrap.php';

if (current_candidate()) {
    redirect('home.php');
}

$error = '';
$regNo = '';
$needPin = setting('require_pin', '1') === '1';
if (is_post()) {
    verify_csrf();
    $regNo = (string)input('reg_no');
    $regKey = mb_substr(preg_replace('/\s+/', '', strtoupper($regNo)), 0, 60);
    if (too_many_attempts('candidate_login', 300)) {
        $error = 'Too many unsuccessful sign-ins from this network. Please wait a few minutes or call an invigilator.';
    } elseif ($regKey !== '' && too_many_attempts('candidate_login', 6, 15, $regKey)) {
        $error = 'Too many wrong PINs for this registration number. Wait 15 minutes or ask an invigilator to check your PIN slip.';
    } elseif ($regNo === '' || ($needPin && trim((string)input('pin')) === '')) {
        $error = $needPin ? 'Enter your registration number and your PIN.' : 'Enter your registration number.';
    } else {
        $s = db()->prepare('SELECT id, full_name, pin_hash FROM candidates WHERE reg_no = ?');
        $s->execute([preg_replace('/\s+/', '', strtoupper($regNo))]);
        $c = $s->fetch();
        $pinOk = !$needPin || ($c && $c['pin_hash'] && password_verify(preg_replace('/\s+/', '', (string)input('pin')), $c['pin_hash']));
        if ($c && $needPin && !$c['pin_hash']) {
            audit('candidate_no_pin', $regKey, 'system');
            $error = 'No PIN has been issued to you yet. Please see the Exam Office or an invigilator.';
        } elseif ($c && $pinOk) {
            session_regenerate_id(true);
            $_SESSION = ['candidate_id' => (int)$c['id']];
            audit('candidate_login', $regNo, 'candidate', (int)$c['id']);
            redirect('home.php');
        }
        if ($error === '') {
            audit('candidate_login_failed', $regKey, 'system');
            $error = $needPin ? 'The registration number or PIN is not correct. Check your PIN slip and try again.' : 'That registration number was not found. Check it and try again, or call an invigilator.';
        }
    }
}

auth_start('Candidate sign in', setting('portal_title', 'Computer Based Test'),
    'Write your examinations on a secure, timed system. Every answer is saved the moment you choose it.', [
        ['clock', 'The timer is shown on screen at all times'],
        ['flag', 'Flag questions and return to them before you submit'],
        ['shield', 'Your answers are kept safe even if the computer restarts'],
    ]);
?>
<div class="eyebrow">Candidates</div>
<h2>Sign in to your exam</h2>
<p class="lead-sm">Enter your registration number<?= $needPin ? ' and the PIN printed on your examination slip' : ' exactly as it appears on your examination slip' ?>.</p>
<?php render_flashes(); ?>
<?php if ($error): ?><div class="alert alert-danger d-flex gap-2"><?= icon('alert', 'mt-1') ?><div><?= e($error) ?></div></div><?php endif; ?>
<form method="post" autocomplete="off" novalidate>
  <?= csrf_field() ?>
  <label class="form-label" for="reg_no">Registration number</label>
  <input class="form-control form-control-lg mb-3" id="reg_no" name="reg_no" value="<?= e($regNo) ?>" placeholder="e.g. PCN/E/24/001" autofocus required spellcheck="false" autocapitalize="characters">
  <?php if ($needPin): ?>
    <label class="form-label" for="pin">PIN</label>
    <input class="form-control form-control-lg mb-3 pin-input" id="pin" name="pin" type="password" inputmode="numeric" autocomplete="off" maxlength="12" placeholder="••••••" required>
  <?php endif; ?>
  <button class="btn btn-primary btn-lg w-100" type="submit">Continue<?= icon('right') ?></button>
</form>
<p class="small text-muted mt-3 mb-0"><?= e(setting('support_note')) ?></p>

<a class="portal-switch" href="<?= e(url('result.php')) ?>">
  <span class="ic" style="background:var(--red)"><?= icon('scroll') ?></span>
  <span><span class="t d-block">Check your semester result</span><span class="d">With a scratch card, or your surname where a result is open</span></span>
  <span class="go"><?= icon('right') ?></span>
</a>
<a class="portal-switch mt-2" href="<?= e(url('admin/index.php')) ?>">
  <span class="ic"><?= icon('building') ?></span>
  <span><span class="t d-block">Exam Office</span><span class="d">Staff sign in: exam officers and invigilators</span></span>
  <span class="go"><?= icon('right') ?></span>
</a>
<?php auth_end(); ?>
