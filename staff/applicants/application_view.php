<?php
require_once __DIR__ . '/../../config/config.php';
$staff = require_staff();
$staffId = (int)$staff['id'];

$appId = (int)($_GET['id'] ?? 0);

// Opening "View Details" on a new application starts the review
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $start = db()->prepare("UPDATE applications SET status = 'Under Review' WHERE id = ? AND status = 'Submitted' RETURNING student_id, scholarship_id");
    $start->execute([$appId]);
    if ($row = $start->fetch()) {
        $t = db()->prepare('SELECT title FROM scholarships WHERE id = ?');
        $t->execute([$row['scholarship_id']]);
        [$type, $text] = status_notification('Under Review', (string)$t->fetchColumn());
        notify((int)$row['student_id'], $appId, $type, $text);
    }
}

$st = db()->prepare(
    'SELECT a.*, st.email AS student_email, sc.title, sc.deadline
     FROM applications a
     JOIN students st ON st.id = a.student_id
     JOIN scholarships sc ON sc.id = a.scholarship_id
     WHERE a.id = ?'
);
$st->execute([$appId]);
$app = $st->fetch();
if (!$app) {
    flash('danger', 'Application not found.');
    redirect('staff/monitoring/monitor.php');
}
$self = 'staff/applicants/application_view.php?id=' . $appId;

$dq = db()->prepare(
    'SELECT d.* FROM application_documents d
     JOIN scholarship_requirements sr ON sr.id=d.requirement_id AND sr.is_active=1
     WHERE d.application_id = ? ORDER BY sr.sort_order, d.id'
);
$dq->execute([$appId]);
$docs = $dq->fetchAll();

// All uploaded versions of every document (correction history)
$filesBy = [];
$fq = db()->prepare(
    'SELECT f.* FROM document_files f JOIN application_documents d ON d.id = f.document_id
     WHERE d.application_id = ? ORDER BY f.is_current DESC, f.version_no DESC, f.id DESC'
);
$fq->execute([$appId]);
foreach ($fq->fetchAll() as $f) {
    $filesBy[(int)$f['document_id']][] = $f;
}

$errors = [];
$posted = null;
$locked = $app['status'] === 'Forwarded to Providers';
$hasCorrection = (bool)array_filter($docs, static fn($d) => $d['status'] === 'Needs Correction');
$currentFileByDoc = [];
foreach ($filesBy as $docKey => $versions) {
    // Historical versions do not count as a current submission.
    if (!empty($versions[0]['id']) && (int)($versions[0]['is_current'] ?? 0) === 1) {
        $currentFileByDoc[$docKey] = true;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $pdo = db();

    /* ---------- Review each document ---------- */
    if ($action === 'review_docs' && $locked) {
        flash('warning', 'Already forwarded to the Providers, so documents are locked. No further submission or status changes are allowed.');
        redirect($self);

    } elseif ($action === 'review_docs') {
        $statusIn  = (array)($_POST['doc_status'] ?? []);
        $commentIn = (array)($_POST['doc_comment'] ?? []);
        $plan = [];
        foreach ($docs as $d) {
            $did = (int)$d['id'];
            $ns  = is_string($statusIn[$did] ?? null) ? $statusIn[$did] : $d['status'];
            $allowedStatuses = ['Verified', 'Needs Correction', 'Submitted'];

            if (!in_array($ns, $allowedStatuses, true)) {
                $ns = $d['status'];
            }
            $nc = mb_substr(trim(is_string($commentIn[$did] ?? null) ? $commentIn[$did] : (string)$d['staff_comment']), 0, 500);
            // A requirement with no current uploaded file cannot be verified or marked for correction.
            if (empty($currentFileByDoc[$did])) { $ns = $d['status']; $nc = (string)$d['staff_comment']; }
            if ($ns === 'Needs Correction' && $nc === '') {
                $errors[] = 'Please add a comment explaining what to correct for "' . $d['requirement_name'] . '".';
            }
            $plan[$did] = ['status' => $ns, 'comment' => $nc, 'doc' => $d,
                           'changed' => $ns !== $d['status'] || $nc !== (string)$d['staff_comment']];
        }
        if ($errors) {
            $posted = $plan;   // redisplay what the staff typed
        } else {
            try {
                $pdo->beginTransaction();
                $upd = $pdo->prepare('CALL sp_review_document(?,?,?,?,?)');
                $changedCount = 0; $anyNeeds = false; $allVerified = true; $flagged = [];
                foreach ($plan as $did => $p) {
                    if ($p['status'] === 'Needs Correction') { $anyNeeds = true; }
                    if ($p['status'] !== 'Verified' || empty($currentFileByDoc[$did])) { $allVerified = false; }
                    if (!$p['changed']) { continue; }
                    $changedCount++;
                    $upd->execute([$did, $appId, $p['status'], $p['comment'], $staffId]);
                    if ($p['status'] === 'Needs Correction') { $flagged[] = $p['doc']['requirement_name']; }
                }

                // Let the database be the source of truth for the overall status.
                // fn_validate_application_status() checks application_documents directly,
                // so verify the persisted rows after all sp_review_document() calls.
                $old = $app['status'];
                $remaining = $pdo->prepare(
                    "SELECT COUNT(*) FROM application_documents
                     WHERE application_id = ? AND status <> 'Verified'"
                );
                $remaining->execute([$appId]);
                $unverifiedCount = (int)$remaining->fetchColumn();

                if ($anyNeeds || $unverifiedCount > 0) {
                    $new = 'Under Review';
                } elseif ($docs && $unverifiedCount === 0) {
                    $new = 'Requirements Verified';
                } elseif ($changedCount > 0 || $old === 'Requirements Verified') {
                    $new = 'Under Review';
                } else {
                    $new = $old;
                }

                $pendingNotifications = [];
                if ($new !== $old) {
                    $pdo->prepare('CALL sp_update_application_status(?,?,?,?)')->execute([$appId, $new, (string)$app['staff_message'], $staffId]);
                    if (!$flagged) {
                        $pendingNotifications[] = status_notification($new, $app['title']);
                    }
                }
                if ($flagged) {
                    $pendingNotifications[] = [
                        'correction',
                        'Correction needed for "' . $app['title'] . '": ' . implode(', ', $flagged) . '. Open your application to see the details and upload the corrected file.',
                    ];
                }
                $pdo->commit();

                foreach ($pendingNotifications as [$nType, $nMsg]) {
                    notify((int)$app['student_id'], $appId, $nType, $nMsg);
                }

                flash($changedCount ? 'success' : 'info', $changedCount ? 'Document review saved.' : 'No changes to save.');
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                // Keep the detailed database error in the PHP/Apache error log.
                // Do not expose SQL details to the browser.
                error_log(
                    'VeriScholar document review failed for application ' . $appId .
                    ', staff ' . $staffId . ': ' . get_class($ex) . ': ' . $ex->getMessage()
                );

                $dbMessage = $ex->getMessage();
                if (stripos($dbMessage, 'No available scholarship slots remain') !== false) {
                    flash('warning', 'No available scholarship slots remain. The documents were not marked as verified.');
                } else {
                    flash('danger', 'Could not save the review. Please try again. Check the server error log for the exact cause.');
                }
            }
            redirect($self);
        }

    /* ---------- Reminder to this student ---------- */
    } elseif ($action === 'remind') {
        $msg = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 450);
        if ($msg === '') {
            $errors[] = 'Please write the reminder message.';
        } else {
            notify((int)$app['student_id'], $appId, 'reminder', 'Reminder from OSAS (' . $app['title'] . '): ' . $msg);
            log_activity($appId, 'staff', $staffId, 'reminder_sent', 'OSAS sent a reminder: ' . $msg);
            flash('success', 'Reminder sent to the student.');
            redirect($self);
        }
    }
}

$lq = db()->prepare('SELECT * FROM activity_log WHERE application_id = ? ORDER BY created_at DESC, id DESC LIMIT 50');
$lq->execute([$appId]);
$log = $lq->fetchAll();

$pageTitle = 'Application Details';
$area = 'staff';
$nav  = 'monitor';
require __DIR__ . '/../../includes/layout/header.php';
?>
<style>
/* Walang underline sa mga button */
.panel .btn,
.panel label.btn,
.panel .btn:hover,
.panel .btn:focus {
    text-decoration: none;
}

/* Action bar sa ilalim ng Submitted Requirements: Verify all | Save | paalala sa tabi */
.review-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: .5rem .75rem;
}
.review-actions .btn { white-space: nowrap; }
.review-actions .review-note {
    flex: 1 1 260px;
    min-width: 0;
    margin: 0;
    font-size: .8rem;
    line-height: 1.45;
}

/* Mga label: malambot na tint + border, hindi solid na madilim (akma sa palette ng site) */
.badge-forwarded,
.badge-resub,
.badge-actor {
    font-weight: 600;
    border: 1px solid transparent;
}
/* Forwarded to provider: mahinang berde */
.badge-forwarded { background: #E4F0E8; color: #1E5A33; border-color: #C5DBCC; }
/* Resubmitted: mahinang gold */
.badge-resub     { background: #FBF0D2; color: #8A5A00; border-color: #EBD59A; }
/* Actor sa history: neutral, may tint kada uri */
.badge-actor           { background: #F5F2EA; color: #5B5547; border-color: #E0D9C9; text-transform: capitalize; }
.badge-actor-student   { background: #FBF0D2; color: #8A5A00; border-color: #EBD59A; }
.badge-actor-staff     { background: #FBE9E7; color: #7A1313; border-color: #EFC7C1; }

/* Review buttons: malambot na kulay (hindi solid), akma sa palette ng site */
.doc-review .btn-group .btn { background: #fff; font-weight: 500; }
.doc-review .btn-outline-success   { color: #256B3E; border-color: #C5DBCC; }
.doc-review .btn-outline-danger    { color: #7A1313; border-color: #E3C9C6; }
.doc-review .btn-outline-secondary { color: #5B5547; border-color: #D9D3C5; }

.doc-review .btn-outline-success:hover   { background: #F1F7F3; color: #256B3E; border-color: #256B3E; }
.doc-review .btn-outline-danger:hover    { background: #FAF0EF; color: #7A1313; border-color: #7A1313; }
.doc-review .btn-outline-secondary:hover { background: #F5F2EA; color: #3D3A34; border-color: #8C8576; }

/* Napili (checked): light tint + may border, hindi solid */
.doc-review .btn-check:checked + .btn-outline-success   { background: #E4F0E8; color: #1E5A33; border-color: #256B3E; font-weight: 700; }
.doc-review .btn-check:checked + .btn-outline-danger    { background: #F7E6E4; color: #7A1313; border-color: #7A1313; font-weight: 700; }
.doc-review .btn-check:checked + .btn-outline-secondary { background: #ECE8DD; color: #3D3A34; border-color: #8C8576; font-weight: 700; }
.doc-review .btn-check:focus-visible + .btn { box-shadow: 0 0 0 .2rem rgba(224,160,48,.25); }

/* Row na Needs Correction: mahinang tint, hindi matingkad na pink */
.doc-row.needs-fix { background: #FCF6F4; border-color: #E3C9C6; }

/* Verify all: kapareho ng palette */
#verify-all { color: #256B3E; border-color: #256B3E; background: #fff; }
#verify-all:hover:not(:disabled) { background: #E4F0E8; color: #1E5A33; border-color: #256B3E; }
#verify-all:disabled { color: #8A9A8F; border-color: #C9D4CC; }

/* Breadcrumb na naka-button: Monitor > Scholarship > Pangalan ng student */
.crumb-nav { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; margin-bottom: 1rem; }
.crumb-btn {
    display: inline-block;
    max-width: 360px;
    padding: .35rem .85rem;
    border: 1px solid #E0D9C9;
    border-radius: 8px;
    background: #fff;
    color: #7A1313;
    font-size: .85rem;
    font-weight: 600;
    line-height: 1.3;
    text-decoration: none;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
a.crumb-btn:hover { background: #FBF0D2; border-color: #E0A030; color: #5C1414; text-decoration: none; }
a.crumb-btn:focus-visible { outline: 2px solid #E0A030; outline-offset: 2px; }
.crumb-current { font-size: .9rem; font-weight: 600; color: #3D3A34; }
.crumb-sep { font-size: .7rem; color: #8C8576; }
@media (max-width: 575.98px) { .crumb-btn { max-width: 100%; } }
</style>
<nav class="crumb-nav" aria-label="breadcrumb">
    <a class="crumb-btn" href="<?= url('staff/monitoring/monitor.php') ?>">Monitor</a>
    <i class="bi bi-chevron-right crumb-sep" aria-hidden="true"></i>
    <a class="crumb-btn" href="<?= url('staff/applicants/applicants.php?id=' . (int)$app['scholarship_id']) ?>" title="<?= e($app['title']) ?>"><?= e($app['title']) ?></a>
    <i class="bi bi-chevron-right crumb-sep" aria-hidden="true"></i>
    <span class="crumb-current" aria-current="page"><?= e($app['full_name']) ?></span>
</nav>

<?php if ($errors): ?>
    <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<div class="row g-4">
    <!-- Left: student information -->
    <div class="col-lg-4">
        <div class="panel mb-4">
            <h2 class="h6 fw-bold text-uppercase text-muted">Student Information</h2>
            <dl class="info-list mb-0">
                <dt>Full Name</dt><dd><?= e($app['full_name']) ?></dd>
                <dt>Email</dt><dd><?= e($app['student_email']) ?></dd>
                <dt>Birthday</dt><dd><?= fmt_date($app['birthday'], 'F d, Y') ?></dd>
                <dt>Address</dt><dd><?= e($app['address']) ?></dd>
                <dt>Program</dt><dd><?= e($app['program']) ?></dd>
                <dt>Year and Section</dt><dd><?= e($app['year_section']) ?></dd>
                <dt>Applying as</dt><dd><?= $app['applicant_type'] === 'New' ? 'New applicant' : 'Existing scholar' ?></dd>
            </dl>
        </div>
        <div class="panel">
            <h2 class="h6 fw-bold text-uppercase text-muted">Scholarship</h2>
            <div class="fw-semibold"><?= e($app['title']) ?></div>
            <div class="small text-muted mt-1">Submitted <?= fmt_date($app['submitted_at'], 'M d, Y g:i A') ?><br>Deadline <?= fmt_date($app['deadline']) ?></div>
            <div class="mt-2 small">
                <?php if (!empty($app['forwarded_at'])): ?>
                    <span class="badge badge-forwarded">Forwarded to provider</span> <?= fmt_date($app['forwarded_at'], 'M d, Y g:i A') ?>
                <?php else: ?>
                    <span class="text-muted">Not yet forwarded to the provider</span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Right: documents + management -->
    <div class="col-lg-8">
        <form method="post" class="panel mb-4">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="review_docs">
            <h2 class="h5 page-title mb-3">Submitted Requirements</h2>
            <?php if ($locked): ?><div class="alert alert-secondary py-2 small">Already forwarded to the Providers, so documents are locked.</div><?php endif; ?>
            <div class="d-grid gap-3 mb-3">
            <?php foreach ($docs as $d):
                $did   = (int)$d['id'];
                $files = $filesBy[$did] ?? [];
                $cur   = !empty($files[0]) && (int)($files[0]['is_current'] ?? 0) === 1 ? $files[0] : null; // only the current version is reviewable
                $ft    = FILE_TYPES[$d['file_type']];
                $stVal = $posted[$did]['status']  ?? $d['status'];
                $cmVal = $posted[$did]['comment'] ?? (string)$d['staff_comment'];
            ?>
                <div class="doc-row <?= $stVal === 'Needs Correction' ? 'needs-fix' : '' ?>">
                    <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                        <div>
                            <div class="fw-semibold req-label"><?= e($d['requirement_name']) ?></div>
                            <?php if ($cur): ?>
                            <small class="text-muted">
                                <i class="bi bi-paperclip"></i> <?= e($cur['original_name']) ?> · <?= e($ft['short']) ?> · <?= fmt_date($cur['uploaded_at'], 'M d, Y g:i A') ?>
                                <?php if ((int)$cur['version_no'] > 1): ?><span class="badge badge-resub">Resubmitted · v<?= (int)$cur['version_no'] ?></span><?php endif; ?>
                            </small>
                            <?php else: ?><small class="text-danger">No file — status review is disabled until a file is uploaded.</small><?php endif; ?>
                        </div>
                        <?php if ($cur): ?>
                        <div class="align-self-start">
                            <button type="button" class="btn btn-sm btn-outline-secondary js-preview"
                                    data-url="<?= url('download.php?id=' . (int)$cur['id']) ?>" data-kind="<?= e($d['file_type']) ?>"
                                    data-name="<?= e($d['requirement_name']) ?>"><i class="bi bi-eye"></i> Preview</button>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="doc-review">
                        <div class="btn-group btn-group-sm" role="group" aria-label="Review <?= e($d['requirement_name']) ?>">
                            <?php foreach (['Verified' => 'success', 'Needs Correction' => 'danger', 'Submitted' => 'secondary'] as $opt => $clr):
                                $rid = 'ds-' . $did . '-' . strtolower(str_replace(' ', '', $opt)); ?>
                                <input type="radio" class="btn-check js-docstatus" name="doc_status[<?= $did ?>]" id="<?= $rid ?>" value="<?= e($opt) ?>"
                                       <?= $stVal === $opt ? 'checked' : '' ?> <?= ($locked || empty($cur)) ? 'disabled' : '' ?>>
                                <label class="btn btn-outline-<?= $clr ?>" for="<?= $rid ?>"><?= $opt === 'Submitted' ? 'Pending' : e($opt) ?></label>
                            <?php endforeach; ?>
                        </div>
                        <input class="form-control form-control-sm mt-2 js-doccomment <?= $stVal === 'Needs Correction' ? '' : 'd-none' ?>" name="doc_comment[<?= $did ?>]" maxlength="500"
                               placeholder="What should the student fix? (required)" value="<?= e($cmVal) ?>" <?= ($locked || empty($cur)) ? 'disabled' : '' ?>>
                    </div>
                    <?php if (count($files) > 1): ?>
                        <details class="mt-2 small">
                            <summary class="text-muted">Earlier versions (<?= count($files) - 1 ?>)</summary>
                            <ul class="mb-0 mt-1">
                            <?php foreach (array_slice($files, 1) as $f): ?>
                                <li>v<?= (int)$f['version_no'] ?> · <?= e($f['original_name']) ?> · <?= fmt_date($f['uploaded_at'], 'M d, Y g:i A') ?>
                                    — <a href="<?= url('download.php?id=' . (int)$f['id']) ?>" target="_blank">open</a></li>
                            <?php endforeach; ?>
                            </ul>
                        </details>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>

            <div class="review-actions">
                <?php if (!$locked && count($docs) > 1): ?>
                <button type="button" class="btn btn-outline-success" id="verify-all" <?= ($locked || $hasCorrection || count($currentFileByDoc) !== count($docs)) ? "disabled" : "" ?>><i class="bi bi-check-all"></i> Verify all</button>
                <?php endif; ?>
                <button class="btn btn-pup px-4" <?= $locked ? 'disabled' : '' ?>><i class="bi bi-check2-circle"></i> Save Document Review</button>
                <span class="review-note text-muted"><?= $locked ? 'Already forwarded to the Providers, so documents are locked.' : 'Marking a document “Needs Correction” keeps the application Under Review and notifies the student.' ?></span>
            </div>
        </form>

        <details class="panel">
            <summary class="fw-semibold" style="cursor:pointer"><i class="bi bi-bell"></i> Send a reminder to this student</summary>
            <form method="post" class="mt-3">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="remind">
                <textarea class="form-control mb-2" name="message" rows="2" maxlength="450" placeholder="e.g. Please submit your missing documents."></textarea>
                <button class="btn btn-outline-pup btn-sm"><i class="bi bi-send"></i> Send</button>
            </form>
        </details>

        <div class="panel mt-4">
            <h2 class="h6 fw-bold text-uppercase text-muted">Activity &amp; Correction History</h2>
            <div class="history-scroll" tabindex="0" aria-label="History records">
            <ul class="timeline mb-0">
            <?php foreach ($log as $l): ?>
                <li>
                    <div class="small"><span class="badge badge-actor badge-actor-<?= e(preg_replace('/[^a-z]/', '', strtolower((string)$l['actor_type']))) ?>"><?= e($l['actor_type']) ?></span> <?= e($l['detail'] ?? $l['action']) ?></div>
                    <small class="text-muted"><?= fmt_date($l['created_at'], 'M d, Y g:i A') ?></small>
                </li>
            <?php endforeach; ?>
            </ul>
            </div>
        </div>
    </div>
</div>

<!-- Document preview -->
<div class="modal fade" id="previewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header modal-pup"><h2 class="modal-title h5" id="pv-title">Preview</h2><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body text-center">
                <img id="pv-img" class="img-fluid d-none" alt="Document preview">
                <iframe id="pv-pdf" class="d-none" title="PDF preview" style="width:100%;height:75vh;border:0"></iframe>
            </div>
            <div class="modal-footer"><a id="pv-dl" class="btn btn-outline-pup" href="#"><i class="bi bi-download"></i> Download</a><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
        </div>
    </div>
</div>
<script>
var all = document.getElementById('verify-all');

function updateVerifyAllState() {
    if (!all) return;
    // Do not allow bulk verification while any document is marked for correction,
    // including changes that have not yet been saved to the database.
    var hasUnsavedCorrection = Array.from(document.querySelectorAll('.doc-row')).some(function (row) {
        var selected = row.querySelector('.js-docstatus:checked');
        return selected && selected.value === 'Needs Correction';
    });
    all.disabled = hasUnsavedCorrection;
    all.title = hasUnsavedCorrection
        ? 'Save the document review after resolving all correction flags before using Verify all.'
        : '';
}

document.querySelectorAll('.doc-row').forEach(function (row) {
    var box = row.querySelector('.js-doccomment');
    function sync() {
        var on = row.querySelector('.js-docstatus:checked');
        var fix = on && on.value === 'Needs Correction';
        if (box) { box.classList.toggle('d-none', !fix); box.required = fix; }
        row.classList.toggle('needs-fix', fix);
        updateVerifyAllState();
    }
    row.querySelectorAll('.js-docstatus').forEach(function (r) { r.addEventListener('change', sync); });
    sync();
});

if (all) { all.addEventListener('click', function () {
    // Extra guard in case the button is triggered programmatically.
    if (all.disabled) return;
    document.querySelectorAll('.js-docstatus[value="Verified"]').forEach(function (r) { r.checked = true; r.dispatchEvent(new Event('change')); });
    updateVerifyAllState();
}); }
</script>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>