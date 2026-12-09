<?php

require_once __DIR__ . '/../config/config.php';
require_staff();

// Close / reopen a scholarship, or delete a whole provider
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'toggle') {
        $st = db()->prepare('SELECT * FROM scholarships WHERE id = ?');
        $st->execute([(int)($_POST['id'] ?? 0)]);
        if ($s = $st->fetch()) {
            if (scholarship_accepting($s)) {
                db()->prepare("UPDATE scholarships SET status = 'closed', reopened = 0 WHERE id = ?")->execute([$s['id']]);
                flash('success', 'Applications for "' . $s['title'] . '" are now closed.');
            } else {
                $reopened = $s['deadline'] < date('Y-m-d') ? 1 : 0;   // explicit reopen after the deadline
                db()->prepare("UPDATE scholarships SET status = 'open', reopened = ? WHERE id = ?")->execute([$reopened, $s['id']]);
                flash('success', 'Applications for "' . $s['title'] . '" are open again.');
            }
        }
    } elseif ($action === 'delete_provider') {
        $provider = trim((string)($_POST['provider'] ?? ''));
        $pdo = db();
        try {
            $pdo->beginTransaction();
            $call = $pdo->prepare('CALL sp_delete_provider(?, NULL, NULL)');
            $call->execute([$provider]);
            $res = $call->fetch() ?: ['o_deleted_count' => 0, 'o_cover_images' => '{}'];
            $pdo->commit();

            $deletedCount = (int)($res['o_deleted_count'] ?? 0);
            if ($deletedCount === 0) {
                flash('info', 'That provider has no scholarships.');
            } else {
                $rawImgs = trim((string)($res['o_cover_images'] ?? ''), '{}');
                foreach ($rawImgs !== '' ? explode(',', $rawImgs) : [] as $imgPath) {
                    $imgPath = trim($imgPath, '" ');
                    if ($imgPath !== '') { @unlink(__DIR__ . '/../' . $imgPath); }
                }
                flash('success', 'Provider "' . ($provider !== '' ? $provider : 'Other Scholarships') . '" and its ' . $deletedCount . ' scholarship(s) were deleted.');
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            flash('danger', str_contains($e->getMessage(), 'already have')
                ? 'Cannot delete this provider: its scholarships already have submitted applications. Close the scholarships instead.'
                : 'Could not delete the provider. It may still be in use.');
        }
    }
    redirect('staff/home.php');
}

$pdo = db();
$scholarships = $pdo->query('SELECT * FROM scholarships ORDER BY created_at DESC, id DESC')->fetchAll();
$reqsBy = requirements_by_scholarship();

$statRow = $pdo->query('SELECT * FROM fn_get_scholarship_stats()')->fetch() ?: [];
$stats = [
    'open'   => (int)($statRow['open_count'] ?? 0),
    'apps'   => (int)($statRow['total_apps'] ?? 0),
    'review' => (int)($statRow['awaiting_review'] ?? 0),
    'action' => (int)($statRow['waiting_students'] ?? 0),
];
$payload = [];
foreach ($scholarships as $s) {
    $payload[(int)$s['id']] = scholarship_payload($s, $reqsBy[(int)$s['id']] ?? []);
}
$vs = ['mode' => 'staff', 'scholarships' => $payload];
$extraScripts = '<script>window.VS = '
    . json_encode($vs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)
    . ';</script>';

$mode = 'staff';
$pageTitle = 'Home';
$area = 'staff';
$nav  = 'home';
require __DIR__ . '/../includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h3 page-title mb-0">Scholarships</h1>
        <div class="text-muted small">Welcome, <?= e($_SESSION['staff_name'] ?? 'OSAS Staff') ?>.</div>
    </div>
    <a class="btn btn-pup" href="<?= url('staff/scholarship_form.php') ?>"><i class="bi bi-plus-lg"></i> ADD SCHOLARSHIP</a>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3"><div class="stat-card"><div class="num"><?= $stats['open'] ?></div><div class="text-muted small">Open Scholarships</div></div></div>
    <div class="col-6 col-lg-3"><div class="stat-card"><div class="num"><?= $stats['apps'] ?></div><div class="text-muted small">Total Applications</div></div></div>
    <div class="col-6 col-lg-3"><div class="stat-card gold"><div class="num"><?= $stats['review'] ?></div><div class="text-muted small">Awaiting Review</div></div></div>
    <div class="col-6 col-lg-3"><div class="stat-card gold"><div class="num"><?= $stats['action'] ?></div><div class="text-muted small">Waiting on Students</div></div></div>
</div>

<?php require __DIR__ . '/../includes/scholarship_grid.php'; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>