<?php
require_once __DIR__ . '/../../config/config.php';
$me = require_student(true);
$forced = (int)($me['must_change_password'] ?? 0) === 1;

$errors = [];
$hasNo  = trim((string)($me['student_no'] ?? '')) !== '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['student_no'])) {
        $no = trim((string)$_POST['student_no']);
        if ($hasNo || !preg_match('/^[A-Za-z0-9-]{4,30}$/', $no)) {
            flash('danger', 'Please enter a valid student number (letters, numbers and dashes only).');
        } else {
            try {
                db()->prepare('UPDATE students SET student_no = ? WHERE id = ?')->execute([$no, $me['id']]);
                flash('success', 'Student number saved.');
            } catch (PDOException $ex) {
                flash('danger', 'That student number is already used by another account. Please contact OSAS.');
            }
        }
        redirect('student/account/profile.php');
    }
    $cur  = (string)($_POST['current'] ?? '');
    $new  = (string)($_POST['new'] ?? '');
    $new2 = (string)($_POST['new2'] ?? '');
    if (!password_verify($cur, $me['password_hash'])) {
        $errors[] = 'Current password is incorrect.';
    } else {
        array_push($errors, ...password_errors($new));
        if ($new !== $new2) { $errors[] = 'New passwords do not match.'; }
        if ($new === $cur) { $errors[] = 'Your new password must be different from your current password.'; }
    }
    if (!$errors) {
        db()->prepare('UPDATE students SET password_hash = ?, must_change_password = 0 WHERE id = ?')
            ->execute([password_hash($new, PASSWORD_DEFAULT), $me['id']]);
        flash('success', 'Password changed.');
        redirect('student/account/profile.php');
    }
}

$pageTitle = 'Account / Profile';
$area = 'student';
$nav  = 'profile';
require __DIR__ . '/../../includes/layout/header.php';
?>
<style>
/* Mata sa password: walang box sa hover, click at focus */
.panel form .mb-3 button,
.panel form .mb-3 button:hover,
.panel form .mb-3 button:focus,
.panel form .mb-3 button:active,
.panel form .mb-3 button:focus-visible {
  background:transparent !important; border:0 !important; outline:0 !important; box-shadow:none !important;
  color:#7A1313 !important; -webkit-tap-highlight-color:transparent; }
.panel form .mb-3 button:focus-visible { color:#C58A1C !important; }  /* para sa gumagamit ng keyboard */
.panel form .form-control:focus { border-color:#E0A030; box-shadow:0 0 0 .2rem rgba(224,160,48,.25); }
</style>
<h1 class="h3 page-title mb-3">Account / Profile</h1>
<?php if ($forced): ?>
    <div class="alert alert-warning"><i class="bi bi-shield-exclamation"></i> Your account is using a temporary password. Please set a new password to continue.</div>
<?php endif; ?>
<?php if ($errors): ?>
    <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="panel">
            <h2 class="h5 mb-3">Registered Information</h2>
            <dl class="info-list info-list-wide mb-0">
                <dt>Student No.</dt><dd><?= e($hasNo ? $me['student_no'] : 'Not yet added') ?></dd>
                <dt>Full Name</dt><dd><?= e($me['full_name']) ?></dd>
                <dt>Email</dt><dd><?= e($me['email']) ?></dd>
                <dt>Birthday</dt><dd><?= fmt_date($me['birthday'], 'F d, Y') ?></dd>
                <dt>Program</dt><dd><?= e($me['program']) ?></dd>
                <dt>Year and Section</dt><dd><?= e($me['year_section']) ?></dd>
            </dl>
            <?php if (!$hasNo && !$forced): ?>
            <form method="post" class="d-flex gap-2 mt-3">
                <?= csrf_field() ?>
                <input class="form-control" name="student_no" required maxlength="30" placeholder="Your student number" aria-label="Student number">
                <button class="btn btn-outline-pup text-nowrap">Save</button>
            </form>
            <?php endif; ?>
            <p class="small text-muted mt-3 mb-0">Need to correct your registered information? Please contact the OSAS office.</p>
            <a class="btn btn-sm btn-outline-secondary px-3 mt-3" href="<?= url('student/account/logout.php') ?>"><i class="bi bi-box-arrow-right"></i> Log Out</a>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="panel">
            <h2 class="h5 mb-3">Change Password</h2>
            <form method="post">
                <?= csrf_field() ?>
                <div class="mb-3"><label class="form-label" for="current">Current Password</label><input class="form-control" type="password" id="current" name="current" required autocomplete="current-password"></div>
                <div class="mb-3"><label class="form-label" for="new">New Password</label><input class="form-control" type="password" id="new" name="new" required autocomplete="new-password"><div class="form-text">At least 8 characters, one uppercase letter and two numbers.</div><div class="small mt-1" id="newMsg" aria-live="polite"></div></div>
                <div class="mb-3"><label class="form-label" for="new2">Confirm New Password</label><input class="form-control" type="password" id="new2" name="new2" required autocomplete="new-password"><div class="small mt-1" id="matchMsg" aria-live="polite"></div></div>
                <button class="btn btn-sm btn-outline-pup px-3" id="updateBtn">Update Password</button>
            </form>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var cur = document.getElementById('current');
    var pw = document.getElementById('new');
    var pw2 = document.getElementById('new2');
    var newMsg = document.getElementById('newMsg');
    var matchMsg = document.getElementById('matchMsg');
    var btn = document.getElementById('updateBtn');

    function show(el, text, ok) {
        el.textContent = text;
        el.style.color = ok ? '#256B3E' : '#9E1F1A';
    }
    function check() {
        var v = pw.value;
        var strong = v.length >= 8 && /[A-Z]/.test(v) && (v.match(/[0-9]/g) || []).length >= 2;
        var different = v !== cur.value;
        var same = v === pw2.value;

        if (!v) { newMsg.textContent = ''; }
        else if (!strong) { show(newMsg, 'Password does not meet the requirements yet.', false); }
        else if (!different) { show(newMsg, 'New password must be different from your current password.', false); }
        else { show(newMsg, 'Password meets the requirements.', true); }

        if (!pw2.value) { matchMsg.textContent = ''; }
        else { show(matchMsg, same ? 'Passwords match.' : 'Passwords do not match.', same); }

        btn.disabled = !(cur.value && strong && different && same);
    }
    [cur, pw, pw2].forEach(function (el) { el.addEventListener('input', check); });
    check();
});
</script>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>