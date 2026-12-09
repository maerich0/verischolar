<?php
require_once __DIR__ . '/../config/config.php';
$me = require_student(true);
$forced = (int)($me['must_change_password'] ?? 0) === 1;

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $cur  = (string)($_POST['current'] ?? '');
    $new  = (string)($_POST['new'] ?? '');
    $new2 = (string)($_POST['new2'] ?? '');
    if (!password_verify($cur, $me['password_hash'])) {
        $errors[] = 'Current password is incorrect.';
    } else {
        array_push($errors, ...password_errors($new));
        if ($new !== $new2) { $errors[] = 'New passwords do not match.'; }
    }
    if (!$errors) {
        db()->prepare('UPDATE students SET password_hash = ?, must_change_password = 0 WHERE id = ?')
            ->execute([password_hash($new, PASSWORD_DEFAULT), $me['id']]);
        flash('success', 'Password changed.');
        redirect('student/profile.php');
    }
}

$pageTitle = 'Account / Profile';
$area = 'student';
$nav  = 'profile';
require __DIR__ . '/../includes/header.php';
?>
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
                <dt>Full Name</dt><dd><?= e($me['full_name']) ?></dd>
                <dt>Student Number</dt><dd><?= e($me['student_no']) ?></dd>
                <dt>Birthday</dt><dd><?= fmt_date($me['birthday'], 'F d, Y') ?></dd>
                <dt>Program</dt><dd><?= e($me['program']) ?></dd>
                <dt>Year and Section</dt><dd><?= e($me['year_section']) ?></dd>
            </dl>
            <p class="small text-muted mt-3 mb-0">Need to correct your registered information? Please contact the OSAS office.</p>
            <a class="btn btn-outline-secondary mt-3" href="<?= url('student/logout.php') ?>"><i class="bi bi-box-arrow-right"></i> Log Out</a>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="panel">
            <h2 class="h5 mb-3">Change Password</h2>
            <form method="post">
                <?= csrf_field() ?>
                <div class="mb-3"><label class="form-label" for="current">Current Password</label><input class="form-control" type="password" id="current" name="current" required autocomplete="current-password"></div>
                <div class="mb-3"><label class="form-label" for="new">New Password</label><input class="form-control" type="password" id="new" name="new" required autocomplete="new-password"><div class="form-text">At least 8 characters, one uppercase letter and two numbers.</div></div>
                <div class="mb-3"><label class="form-label" for="new2">Confirm New Password</label><input class="form-control" type="password" id="new2" name="new2" required autocomplete="new-password"></div>
                <button class="btn btn-outline-pup">Update Password</button>
            </form>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
