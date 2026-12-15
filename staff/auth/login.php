<?php
require_once __DIR__ . '/../../config/config.php';

if (current_staff()) {
    redirect('staff/scholarships/home.php');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_SESSION['student_id'])) {
        unset($_SESSION['student_id']);
        db_sync_role();
    }
    $username = trim((string)($_POST['username'] ?? ''));
    $pwd      = (string)($_POST['password'] ?? '');

    if (login_locked('staff', $username)) {
        $error = 'Too many failed attempts. Please wait ' . LOGIN_WINDOW_MINUTES . ' minutes and try again.';
    } else {
        $st = db()->prepare('SELECT * FROM staff WHERE username = ? AND is_active = 1');
        $st->execute([$username]);
        $u = $st->fetch();
        if ($u && password_verify($pwd, $u['password_hash'])) {
            clear_failed_logins('staff', $username);
            session_regenerate_id(true);
            unset($_SESSION['csrf']);
            $_SESSION['staff_id']   = (int)$u['id'];
            $_SESSION['staff_name'] = $u['full_name'];
            $_SESSION['staff_role'] = $u['role'] ?? 'staff';
            db_sync_role();
            redirect('staff/scholarships/home.php');
        }
        record_failed_login('staff', $username);
        $error = 'Incorrect username or password.';
    }
}

$pageTitle = 'OSAS Staff Log In';
$area = 'staff';
require __DIR__ . '/../../includes/layout/header.php';
?>
<div class="panel auth-card">
    <div class="text-center mb-3">
        <img class="logo mb-2" src="<?= url('images/PUPLogo.png') ?>" alt="PUP Logo" onerror="this.style.display='none'">
        <h1 class="h4 page-title">OSAS Staff Log In</h1>
        <p class="text-muted small mb-0">Authorized personnel only</p>
    </div>
    <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
    <form method="post">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="username">Username</label>
            <input class="form-control" id="username" name="username" required autofocus autocomplete="username" value="<?= e($_POST['username'] ?? '') ?>">
        </div>
        <div class="mb-3">
            <label class="form-label" for="password">Password</label>
            <input class="form-control" type="password" id="password" name="password" required autocomplete="current-password">
        </div>
        <button class="btn btn-pup w-100">Log In</button>
    </form>
    <p class="text-center small mt-3 mb-0"><a href="<?= url('index.php') ?>">&larr; Back to start</a></p>
</div>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>
