<?php
require_once __DIR__ . '/../config/config.php';
$me    = require_student();
$sid   = (int)$me['id'];
$appId = (int)($_GET['id'] ?? 0);

$st = db()->prepare(
    'SELECT a.*, sc.title, sc.provider, sc.deadline
     FROM applications a JOIN scholarships sc ON sc.id = a.scholarship_id
     WHERE a.id = ? AND a.student_id = ?'   // students can only open their own applications
);
$st->execute([$appId, $sid]);
$app = $st->fetch();
if (!$app) {
    flash('danger', 'Application not found.');
    redirect('student/my_applications.php');
}

/* ---------- Upload a corrected / additional document ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $docId = (int)($_POST['doc_id'] ?? 0);
    $d = db()->prepare('SELECT * FROM application_documents WHERE id = ? AND application_id = ?');
    $d->execute([$docId, $appId]);
    $doc = $d->fetch();

    if (!$doc || $doc['status'] !== 'Needs Correction') {
        flash('danger', 'That document does not need a replacement.');
    } elseif ($app['status'] === 'Forwarded to PUP Main Campus') {
        flash('warning', 'This application has already been forwarded to the PUP Main Campus.');
    } else {
        $new = null;
        try {
            $new = store_upload($_FILES['file'] ?? [], $doc['requirement_name'], $doc['file_type']);
            $pdo = db();
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT id FROM application_documents WHERE id = ? AND application_id = ? FOR UPDATE');
            $lock->execute([$docId, $appId]);
            $ver = $pdo->prepare('SELECT COALESCE(MAX(version_no), 0) + 1 FROM document_files WHERE document_id = ?');
            $ver->execute([$docId]);
            $versionNo = (int)$ver->fetchColumn();
            if ($versionNo > 10) {
                $pdo->rollBack();
                delete_upload($new['stored']);
                flash('danger', 'Maximum resubmission limit (10 versions) reached for this document. Please contact OSAS.');
                redirect('student/application.php?id=' . $appId);
            }

            $pdo->prepare('UPDATE document_files SET is_current = 0 WHERE document_id = ?')->execute([$docId]);
            $pdo->prepare('INSERT INTO document_files (document_id, version_no, original_name, stored_name, mime_type, size_bytes) VALUES (?,?,?,?,?,?)')
                ->execute([$docId, $versionNo, $new['original'], $new['stored'], $new['mime'], $new['size']]);
            $pdo->prepare("UPDATE application_documents SET status = 'Submitted', staff_comment = NULL, reviewed_at = NULL WHERE id = ?")
                ->execute([$docId]);

            // When every correction has been answered, send the application back to review
            $left = $pdo->prepare("SELECT COUNT(*) FROM application_documents WHERE application_id = ? AND status = 'Needs Correction'");
            $left->execute([$appId]);
            if ((int)$left->fetchColumn() === 0 && $app['status'] === 'Action Required') {
                $pdo->prepare("UPDATE applications SET status = 'Under Review' WHERE id = ?")->execute([$appId]);
                log_activity($appId, 'system', null, 'status_changed', 'Status changed to Under Review (all requested corrections were uploaded).');
            }
            log_activity($appId, 'student', $sid, 'doc_replaced', $doc['requirement_name'] . ': new file uploaded (version ' . $versionNo . ').');
            $pdo->commit();
            flash('success', 'Document uploaded. OSAS will review it again.');
        } catch (RuntimeException $ex) {
            if ($new) { delete_upload($new['stored']); }
            flash('danger', $ex->getMessage());
        } catch (Throwable $ex) {
            if (db()->inTransaction()) { db()->rollBack(); }
            if ($new) { delete_upload($new['stored']); }
            error_log('VeriScholar document replace failed: ' . $ex->getMessage());
            flash('danger', 'Could not save your file. Please try again.');
        }
    }
    redirect('student/application.php?id=' . $appId);
}

$dq = db()->prepare(
    'SELECT d.*, f.id AS file_id, f.original_name, f.version_no, f.uploaded_at
     FROM application_documents d
     LEFT JOIN document_files f ON f.document_id = d.id AND f.is_current = 1
     WHERE d.application_id = ? ORDER BY d.id'
);
$dq->execute([$appId]);
$docs = $dq->fetchAll();

$lq = db()->prepare('SELECT * FROM activity_log WHERE application_id = ? ORDER BY created_at DESC, id DESC LIMIT 30');
$lq->execute([$appId]);
$log = $lq->fetchAll();

// Progress tracker
$steps  = ['Submitted', 'Under Review', 'Requirements Complete', 'Forwarded to PUP Main Campus'];
$stepIx = ['Submitted' => 0, 'Under Review' => 1, 'Action Required' => 1, 'Requirements Complete' => 2, 'Forwarded to PUP Main Campus' => 3][$app['status']];

$pageTitle = 'Application Details';
$area = 'student';
$nav  = 'applications';
require __DIR__ . '/../includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= url('student/my_applications.php') ?>">My Applications</a></li>
        <li class="breadcrumb-item active">Details</li>
    </ol>
</nav>

<div class="panel mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
        <div>
            <h1 class="h4 page-title mb-1"><?= e($app['title']) ?></h1>
            <?php if ($p = optional_text($app['provider'])): ?><div class="text-muted"><?= e($p) ?></div><?php endif; ?>
        </div>
        <div class="fs-5"><?= status_badge($app['status']) ?></div>
    </div>

    <ol class="tracker my-4">
        <?php foreach ($steps as $i => $label): ?>
            <li class="<?= $i < $stepIx ? 'done' : ($i === $stepIx ? 'current' . ($app['status'] === 'Action Required' ? ' warn' : '') : '') ?>">
                <span class="dot"><?= $i < $stepIx ? '<i class="bi bi-check-lg"></i>' : $i + 1 ?></span>
                <span class="lbl"><?= e($label) ?></span>
            </li>
        <?php endforeach; ?>
    </ol>

    <div class="alert alert-<?= $app['status'] === 'Action Required' ? 'warning' : 'light border' ?> mb-0">
        <?= e(status_description($app['status'])) ?>
        <?php if ($app['staff_message']): ?>
            <hr class="my-2"><strong>Message from OSAS:</strong> <?= nl2br(e($app['staff_message'])) ?>
        <?php endif; ?>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="panel">
            <h2 class="h5 page-title mb-3">Submitted Documents</h2>
            <div class="d-grid gap-3">
            <?php foreach ($docs as $d): $ft = FILE_TYPES[$d['file_type']]; ?>
                <div class="doc-row <?= $d['status'] === 'Needs Correction' ? 'needs-fix' : '' ?>">
                    <div class="d-flex flex-wrap justify-content-between gap-2">
                        <div>
                            <div class="fw-semibold req-label"><?= e($d['requirement_name']) ?></div>
                            <small class="text-muted">
                                <i class="bi bi-paperclip"></i> <?= e($d['original_name'] ?? '—') ?>
                                <?php if ($d['uploaded_at']): ?> · uploaded <?= fmt_date($d['uploaded_at'], 'M d, Y') ?><?php endif; ?>
                                <?php if ((int)$d['version_no'] > 1): ?> · version <?= (int)$d['version_no'] ?><?php endif; ?>
                            </small>
                        </div>
                        <div class="text-end">
                            <?= status_badge($d['status']) ?>
                            <?php if ($d['file_id']): ?>
                                <a class="btn btn-sm btn-outline-secondary ms-2" target="_blank" href="<?= url('download.php?id=' . (int)$d['file_id']) ?>">View</a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($d['status'] === 'Needs Correction'): ?>
                        <div class="correction-note mt-2">
                            <i class="bi bi-chat-left-text-fill"></i>
                            <strong>OSAS:</strong> <?= $d['staff_comment'] ? e($d['staff_comment']) : 'Please upload a corrected document.' ?>
                        </div>
                        <?php if ($app['status'] !== 'Forwarded to PUP Main Campus'): ?>
                        <form method="post" enctype="multipart/form-data" class="row g-2 mt-1">
                            <?= csrf_field() ?>
                            <input type="hidden" name="doc_id" value="<?= (int)$d['id'] ?>">
                            <div class="col-md-8">
                                <input class="form-control form-control-sm upload-input-inline" type="file" name="file" required
                                       accept="<?= e($ft['accept']) ?>" data-max="<?= MAX_UPLOAD_BYTES ?>" data-ext="<?= e(implode(',', $ft['ext'])) ?>" data-label="<?= e($ft['label']) ?>">
                                <div class="form-text">Accepted format: <?= e($ft['label']) ?></div>
                                <div class="file-error small text-danger d-none"></div>
                            </div>
                            <div class="col-md-4"><button class="btn btn-sm btn-pup w-100"><i class="bi bi-upload"></i> Upload &amp; Resubmit</button></div>
                        </form>
                        <?php endif; ?>
                    <?php elseif ($d['status'] === 'Verified' && $d['staff_comment']): ?>
                        <div class="small text-muted mt-2"><i class="bi bi-chat-left-text"></i> <?= e($d['staff_comment']) ?></div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="panel mb-4">
            <h2 class="h6 fw-bold text-uppercase text-muted">Submitted Information</h2>
            <dl class="info-list mb-0">
                <dt>Full Name</dt><dd><?= e($app['full_name']) ?></dd>
                <dt>Birthday</dt><dd><?= fmt_date($app['birthday'], 'F d, Y') ?></dd>
                <dt>Address</dt><dd><?= e($app['address']) ?></dd>
                <dt>Program / Year &amp; Section</dt><dd><?= e($app['program'] . ' ' . $app['year_section']) ?></dd>
                <dt>Applying as</dt><dd><?= $app['applicant_type'] === 'New' ? 'New applicant' : 'Existing scholar' ?></dd>
                <dt>Submitted</dt><dd><?= fmt_date($app['submitted_at'], 'M d, Y g:i A') ?></dd>
                <dt>Last updated</dt><dd><?= fmt_date($app['updated_at'], 'M d, Y g:i A') ?></dd>
            </dl>
        </div>
        <div class="panel">
            <h2 class="h6 fw-bold text-uppercase text-muted">History</h2>
            <ul class="timeline mb-0">
            <?php foreach ($log as $l): ?>
                <li><div class="small"><?= e($l['detail'] ?? $l['action']) ?></div><small class="text-muted"><?= fmt_date($l['created_at'], 'M d, Y g:i A') ?></small></li>
            <?php endforeach; ?>
            </ul>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
