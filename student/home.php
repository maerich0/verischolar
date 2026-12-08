<?php
require_once __DIR__ . '/../config/config.php';
$pageTitle = 'Home';
$area = 'student';
$nav  = 'home';

$scholarships = db()->query(
    "SELECT * FROM scholarships
     ORDER BY (status = 'open' AND (deadline >= CURRENT_DATE OR reopened = 1)) DESC, deadline ASC, created_at DESC"
)->fetchAll();
$reqsBy = requirements_by_scholarship();

$payload = [];
foreach ($scholarships as $s) {
    $payload[(int)$s['id']] = scholarship_payload($s, $reqsBy[(int)$s['id']] ?? []);
}
$vs = ['mode' => 'student', 'loggedIn' => student_logged_in(), 'authUrl' => url('student/auth.php'), 'scholarships' => $payload];
$extraScripts = '<script>window.VS = '
    . json_encode($vs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)
    . ';</script>';

$mode = 'student';
require __DIR__ . '/../includes/header.php';
?>
<div class="hero-strip">
    <h1 class="h3 fw-bold mb-1">Available Scholarships</h1>
    <p class="mb-0 opacity-75">Choose a scholarship, review the requirements, and submit your documents online.</p>
</div>
<?php require __DIR__ . '/../includes/scholarship_grid.php'; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>