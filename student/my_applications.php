<?php
require_once __DIR__ . '/../config/config.php';
$me  = require_student();
$sid = (int)$me['id'];

$st = db()->prepare(
    "SELECT a.*, sc.title,
            (SELECT COUNT(*) FROM application_documents d WHERE d.application_id = a.id AND d.status = 'Needs Correction') AS needs_fix
     FROM applications a
     JOIN scholarships sc ON sc.id = a.scholarship_id
     WHERE a.student_id = ?
     ORDER BY a.submitted_at DESC"
);
$st->execute([$sid]);
$apps = $st->fetchAll();

$pageTitle = 'My Applications';
$area = 'student';
$nav  = 'applications';
require __DIR__ . '/../includes/header.php';
?>
<h1 class="h3 page-title mb-3">My Applications</h1>

<?php if (!$apps): ?>
    <div class="panel text-center text-muted py-5">
        You haven't applied for any scholarship yet.
        <div class="mt-3"><a class="btn btn-pup" href="<?= url('student/home.php') ?>">Browse Scholarships</a></div>
    </div>
<?php else: ?>
<div class="row g-4">
    <?php foreach ($apps as $a): ?>
    <div class="col-md-6 col-lg-4">
        <div class="card app-card h-100">
            <div class="card-body d-flex flex-column">
                <h2 class="card-title h5 mb-2"><?= e($a['title']) ?></h2>
                <div class="small text-muted mb-2">Submitted <?= fmt_date($a['submitted_at'], 'M d, Y g:i A') ?></div>
                <div class="mb-2"><?= status_badge($a['status']) ?></div>
                <?php if ((int)$a['needs_fix'] > 0): ?>
                    <div class="small text-danger mb-2"><?= (int)$a['needs_fix'] ?> document(s) need correction</div>
                <?php endif; ?>
                <a class="btn btn-outline-pup mt-auto" href="<?= url('student/application.php?id=' . (int)$a['id']) ?>">View Details</a>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>