<?php
/**
 * Shared header + navbar.
 * Set before including:  $pageTitle (string), $area ('public' | 'student' | 'staff'), $nav (active menu key)
 */
$pageTitle = $pageTitle ?? APP_NAME;
$area      = $area ?? 'public';
$nav       = $nav ?? '';
$navActive = fn(string $k) => $nav === $k ? ' active' : '';
$unread    = ($area === 'student' && student_logged_in()) ? unread_notification_count((int)$_SESSION['student_id']) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <title><?= e($pageTitle) ?> | <?= APP_NAME ?> · PUP Sto. Tomas OSAS</title>
    <link rel="icon" href="<?= url('images/PUPLogo.png') ?>">
    <link href="<?= url('assets/vendor/bootstrap/css/bootstrap.min.css') ?>" rel="stylesheet">
    <link href="<?= url('assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>" rel="stylesheet">
    <link href="<?= url('assets/css/style.css') ?>?v=<?= APP_ASSET_VERSION ?>" rel="stylesheet">
</head>
<body class="area-<?= e($area) ?>">

<?php if ($area !== 'public'): ?>
<nav class="navbar navbar-expand-lg navbar-pup sticky-top">
    <div class="container">
        <a class="navbar-brand brand-pup"
        href="<?= url($area === 'staff' ? (staff_logged_in() ? 'staff/home.php' : 'index.php') : 'student/home.php') ?>">
            <img src="<?= url('images/PUPLogo.png') ?>" alt="PUP Logo" height="34"
                style="height:34px;width:auto;max-height:34px" onerror="this.style.display='none'">
            <span class="brand-name"><?= APP_NAME ?></span>
            <span class="brand-sep"></span>
            <span class="brand-sub">PUP Sto. Tomas Campus &middot; OSAS <?= $area === 'staff' ? 'Staff' : 'Student' ?></span>
        </a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav"
                aria-controls="mainNav" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="mainNav">
            <ul class="navbar-nav ms-auto align-items-lg-center gap-lg-1">
            <?php if ($area === 'student'): ?>
                <li class="nav-item"><a class="nav-link<?= $navActive('home') ?>" href="<?= url('student/home.php') ?>">Home</a></li>
                <?php if (!student_logged_in()): ?>
                    <li class="nav-item"><a class="nav-link<?= $navActive('login') ?>" href="<?= url('student/auth.php?tab=login') ?>">Log In</a></li>
                <?php else: ?>
                    <li class="nav-item"><a class="nav-link<?= $navActive('applications') ?>" href="<?= url('student/my_applications.php') ?>">My Applications</a></li>
                    <?php require __DIR__ . '/notif_bell.php'; ?>
                    <li class="nav-item">
                        <a class="nav-link icon-link<?= $navActive('profile') ?>" href="<?= url('student/profile.php') ?>" title="Account/Profile" aria-label="Account/Profile">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 20c0-4 3.6-6 8-6s8 2 8 6"/></svg>
                        </a>
                    </li>
                <?php endif; ?>
            <?php elseif (staff_logged_in()): ?>
                <li class="nav-item"><a class="nav-link<?= $navActive('home') ?>" href="<?= url('staff/home.php') ?>">Home</a></li>
                <li class="nav-item"><a class="nav-link<?= $navActive('monitor') ?>" href="<?= url('staff/monitor.php') ?>">Monitor</a></li>
                <li class="nav-item"><a class="nav-link<?= $navActive('account') ?>" href="<?= url('staff/account.php') ?>">Account</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= url('staff/logout.php') ?>">Log Out</a></li>
            <?php endif; ?>
            </ul>
        </div>
    </div>
</nav>
<?php endif; ?>

<main class="<?= $area === 'public' ? '' : 'container py-4' ?>">
<?php foreach (get_flashes() as $f): ?>
    <div class="<?= $area === 'public' ? 'container pt-3' : '' ?>">
        <div class="alert alert-<?= e($f['type']) ?> alert-dismissible fade show" role="alert">
            <?= e($f['message']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    </div>
<?php endforeach; ?>