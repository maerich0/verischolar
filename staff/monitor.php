<?php
require_once __DIR__ . '/../config/config.php';
require_staff();

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 12;
$total   = (int)db()->query('SELECT COUNT(*) FROM scholarships')->fetchColumn();
$pages   = max(1, (int)ceil($total / $perPage));
if ($page > $pages) { $page = $pages; }
$offset  = ($page - 1) * $perPage;

$st = db()->prepare(
    "SELECT s.id, s.title, s.slots, s.deadline,
            (SELECT COUNT(*) FROM applications a WHERE a.scholarship_id = s.id) AS total_apps,
            (SELECT COUNT(*) FROM applications a WHERE a.scholarship_id = s.id AND a.status IN ('Submitted','Under Review')) AS to_review,
            (SELECT COUNT(*) FROM applications a WHERE a.scholarship_id = s.id AND a.status = 'Action Required') AS waiting
     FROM scholarships s ORDER BY s.created_at DESC, s.id DESC
     LIMIT ? OFFSET ?"
);
$st->execute([$perPage, $offset]);
$rows = $st->fetchAll();

$pageTitle = 'Monitor';
$area = 'staff';
$nav  = 'monitor';
require __DIR__ . '/../includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h1 class="h3 page-title mb-1">Monitor</h1>
        <p class="text-muted mb-0">Select a scholarship to see its applicants.</p>
    </div>
    <a class="btn btn-outline-pup" href="<?= url('staff/db_monitor.php') ?>"><i class="bi bi-database-check"></i> DB &amp; Trigger Monitor</a>
</div>

<?php if (!$rows): ?>
    <div class="panel text-center text-muted py-5">No scholarships yet.</div>
<?php else: ?>
<div class="row g-4">
    <?php foreach ($rows as $s): ?>
    <div class="col-md-6 col-lg-4">
        <a class="card monitor-card text-decoration-none h-100" href="<?= url('staff/applicants.php?id=' . (int)$s['id']) ?>">
            <div class="card-body">
                <h2 class="card-title h5"><?= e($s['title']) ?></h2>
                <div class="d-flex gap-4 my-3">
                    <div><div class="num"><?= (int)$s['slots'] ?></div><div class="small text-muted">Total Available Slots</div></div>
                    <div><div class="num"><?= (int)$s['total_apps'] ?></div><div class="small text-muted">Submitted Applications</div></div>
                </div>
                <?php if ($s['to_review'] || $s['waiting']): ?>
                <div class="small">
                    <?php if ($s['to_review']): ?><span class="badge bg-info text-dark"><?= (int)$s['to_review'] ?> to review</span><?php endif; ?>
                    <?php if ($s['waiting']): ?><span class="badge bg-warning text-dark"><?= (int)$s['waiting'] ?> waiting on student</span><?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="card-footer bg-transparent small fw-semibold text-maroon">View applicants <i class="bi bi-arrow-right-short"></i></div>
        </a>
    </div>
    <?php endforeach; ?>
</div>
<?php if ($pages > 1): ?>
<nav aria-label="Scholarships pagination" class="mt-4">
    <ul class="pagination justify-content-center mb-0">
        <?php for ($p = 1; $p <= $pages; $p++): ?>
            <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                <a class="page-link" href="<?= url('staff/monitor.php?page=' . $p) ?>"><?= $p ?></a>
            </li>
        <?php endfor; ?>
    </ul>
</nav>
<?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
