<?php
require_once __DIR__ . '/config/config.php';
$pageTitle = 'Welcome';
$area = 'public';
require __DIR__ . '/includes/header.php';
?>
<div class="landing">
    <div class="landing-card">
        <img class="logo" src="<?= url('images/PUPLogo.png') ?>" alt="PUP Logo" onerror="this.style.display='none'">
        <h1><?= APP_NAME ?></h1>
        <p class="campus">
            A scholarship application and document submission platform for<br>
            <strong>PUP Sto. Tomas Campus</strong> · Office of Student Affairs and Services (OSAS)
        </p>
        <p class="fw-semibold mb-3">Continue as:</p>
        <div class="row g-3">
            <div class="col-sm-6">
                <a class="role-btn" href="<?= url('student/home.php') ?>">
                    <span class="role-title">Student</span>
                    <small>Browse scholarships &amp; apply</small>
                </a>
            </div>
            <div class="col-sm-6">
                <a class="role-btn" href="<?= url('staff/login.php') ?>">
                    <span class="role-title">OSAS Staff</span>
                    <small>Manage &amp; review applications</small>
                </a>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>