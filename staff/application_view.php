<?php
require_once __DIR__ . '/../config/config.php';
$staff = require_staff();
$staffId = (int)$staff['id'];

$appId = (int)($_GET['id'] ?? 0);
$st = db()->prepare(
    'SELECT a.*, st.student_no, sc.title, sc.deadline
     FROM applications a
     JOIN students st ON st.id = a.student_id
     JOIN scholarships sc ON sc.id = a.scholarship_id
     WHERE a.id = ?'
);
$st->execute([$appId]);
$app = $st->fetch();
if (!$app) {
    flash('danger', 'Application not found.');
    redirect('staff/monitor.php');
}
$self = 'staff/application_view.php?id=' . $appId;

$dq = db()->prepare('SELECT * FROM application_documents WHERE application_id = ? ORDER BY id');
$dq->execute([$appId]);
$docs = $dq->fetchAll();

// All uploaded versions of every document (correction history)
$filesBy = [];
$fq = db()->prepare(
    'SELECT f.* FROM document_files f JOIN application_documents d ON d.id = f.document_id
     WHERE d.application_id = ? ORDER BY f.version_no DESC, f.id DESC'
);
$fq->execute([$appId]);
foreach ($fq->fetchAll() as $f) {
    $filesBy[(int)$f['document_id']][] = $f;
}

$errors = [];
$posted = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $pdo = db();

    /* ---------- Review each document ---------- */
    if ($action === 'review_docs') {
        $statusIn  = (array)($_POST['doc_status'] ?? []);
        $commentIn = (array)($_POST['doc_comment'] ?? []);
        $plan = [];
        foreach ($docs as $d) {
            $did = (int)$d['id'];
            $ns  = is_string($statusIn[$did] ?? null) ? $statusIn[$did] : $d['status'];
            if (!in_array($ns, DOC_STATUSES, true)) { $ns = $d['status']; }
            $nc = mb_substr(trim(is_string($commentIn[$did] ?? null) ? $commentIn[$did] : (string)$d['staff_comment']), 0, 500);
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
                $upd = $pdo->prepare('UPDATE application_documents SET status = ?, staff_comment = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ? AND application_id = ?');
                $changedCount = 0; $anyNeeds = false; $allVerified = true; $flagged = [];
                foreach ($plan as $did => $p) {
                    if ($p['status'] === 'Needs Correction') { $anyNeeds = true; }
                    if ($p['status'] !== 'Verified') { $allVerified = false; }
                    if (!$p['changed']) { continue; }
                    $changedCount++;
                    $upd->execute([$p['status'], $p['comment'] !== '' ? $p['comment'] : null, $staffId, $did, $appId]);
                    log_activity($appId, 'staff', $staffId, 'doc_reviewed',
                        $p['doc']['requirement_name'] . ': ' . $p['status'] . ($p['comment'] !== '' ? ' - ' . $p['comment'] : ''));
                    if ($p['status'] === 'Needs Correction') { $flagged[] = $p['doc']['requirement_name']; }
                }

                // The overall status follows the document review
                $old = $app['status']; $new = $old;
                if ($anyNeeds)                                                      { $new = 'Action Required'; }
                elseif ($old === 'Submitted' && $changedCount > 0)                  { $new = 'Under Review'; }
                elseif ($old === 'Action Required' && $changedCount > 0)            { $new = 'Under Review'; }
                elseif (in_array($old, ['Requirements Complete', 'Forwarded to PUP Main Campus'], true) && !$allVerified) { $new = 'Under Review'; }

                $pendingNotifications = [];
                if ($new !== $old) {
                    $pdo->prepare('UPDATE applications SET status = ? WHERE id = ?')->execute([$new, $appId]);
                    log_activity($appId, 'staff', $staffId, 'status_changed', "Status changed from $old to $new.");
                    if ($new === 'Under Review') {
                        $pendingNotifications[] = ['review', status_notification('Under Review', $app['title'])[1]];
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
                if ($changedCount && $allVerified && $docs) {
                    flash('info', 'All documents are verified. You can now set the application to “Requirements Complete”.');
                }
            } catch (PDOException $ex) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                flash('danger', 'Could not save the review. Please try again.');
            }
            redirect($self);
        }

    /* ---------- Update the overall status ---------- */
    } elseif ($action === 'update_status') {
        $new = (string)($_POST['status'] ?? '');
        $msg = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 500);
        $allVerified = $docs && count(array_filter($docs, fn($d) => $d['status'] !== 'Verified')) === 0;
        $anyNeeds    = count(array_filter($docs, fn($d) => $d['status'] === 'Needs Correction')) > 0;

        if (!in_array($new, APPLICATION_STATUSES, true)) {
            $errors[] = 'Invalid status.';
        } elseif (in_array($new, ['Requirements Complete', 'Forwarded to PUP Main Campus'], true) && !$allVerified) {
            $errors[] = 'Every document must be Verified before the application can be marked "' . $new . '".';
        } elseif ($new === 'Action Required' && !$anyNeeds && $msg === '') {
            $errors[] = 'Add a message telling the student what additional documents or actions are needed.';
        }
        if (!$errors) {
            $old = $app['status'];
            $pdo->prepare('UPDATE applications SET status = ?, staff_message = ? WHERE id = ?')->execute([$new, $msg !== '' ? $msg : null, $appId]);
            if ($new !== $old || $msg !== (string)$app['staff_message']) {
                log_activity($appId, 'staff', $staffId, 'status_changed',
                    $new !== $old ? "Status changed from $old to $new." . ($msg !== '' ? " Message: $msg" : '') : "OSAS updated the message: $msg");
                [$type, $text] = status_notification($new, $app['title']);
                notify((int)$app['student_id'], $appId, $type, $text . ($msg !== '' ? " Message from OSAS: $msg" : ''));
            }
            flash('success', 'Application status updated.');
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
require __DIR__ . '/../includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= url('staff/monitor.php') ?>">Monitor</a></li>
        <li class="breadcrumb-item"><a href="<?= url('staff/applicants.php?id=' . (int)$app['scholarship_id']) ?>"><?= e($app['title']) ?></a></li>
        <li class="breadcrumb-item active"><?= e($app['full_name']) ?></li>
    </ol>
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
                <dt>Student Number</dt><dd><?= e($app['student_no']) ?></dd>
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
            <div class="mt-2">Status: <?= status_badge($app['status']) ?></div>
        </div>
    </div>

    <!-- Right: documents + management -->
    <div class="col-lg-8">
        <form method="post" class="panel mb-4">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="review_docs">
            <h2 class="h5 page-title mb-3">Submitted Requirements</h2>
            <div class="d-grid gap-3 mb-3">
            <?php foreach ($docs as $d):
                $did   = (int)$d['id'];
                $files = $filesBy[$did] ?? [];
                $cur   = $files[0] ?? null;           // newest version first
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
                                <?php if ((int)$cur['version_no'] > 1): ?><span class="badge bg-info text-dark">Resubmitted · v<?= (int)$cur['version_no'] ?></span><?php endif; ?>
                            </small>
                            <?php else: ?><small class="text-danger">No file</small><?php endif; ?>
                        </div>
                        <?php if ($cur): ?>
                        <div class="btn-group align-self-start">
                            <button type="button" class="btn btn-sm btn-outline-secondary js-preview"
                                    data-url="<?= url('download.php?id=' . (int)$cur['id']) ?>" data-kind="<?= e($d['file_type']) ?>"
                                    data-name="<?= e($d['requirement_name']) ?>"><i class="bi bi-eye"></i> Preview</button>
                            <a class="btn btn-sm btn-outline-secondary" href="<?= url('download.php?id=' . (int)$cur['id'] . '&dl=1') ?>"><i class="bi bi-download"></i> Download</a>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="row g-2">
                        <div class="col-md-4">
                            <select class="form-select form-select-sm" name="doc_status[<?= $did ?>]" aria-label="Document review status">
                                <?php foreach (DOC_STATUSES as $ds): ?><option <?= $stVal === $ds ? 'selected' : '' ?>><?= e($ds) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-8">
                            <input class="form-control form-control-sm" name="doc_comment[<?= $did ?>]" maxlength="500"
                                   placeholder="Comment (required for Needs Correction), e.g. Please upload a clearer copy." value="<?= e($cmVal) ?>">
                        </div>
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
            <button class="btn btn-pup px-4"><i class="bi bi-check2-circle"></i> Save Document Review</button>
            <span class="small text-muted ms-2">Marking a document “Needs Correction” sets the application to Action Required and notifies the student.</span>
        </form>

        <div class="row g-4">
            <div class="col-md-7">
                <form method="post" class="panel h-100">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="update_status">
                    <h2 class="h6 fw-bold text-uppercase text-muted">Overall Application Status</h2>
                    <select class="form-select mb-2" name="status" aria-label="Application status">
                        <?php foreach (APPLICATION_STATUSES as $s): ?><option <?= $app['status'] === $s ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?>
                    </select>
                    <textarea class="form-control mb-2" name="message" rows="3" maxlength="500" placeholder="Message to the student (optional; required for Action Required without a flagged document)"><?= e($app['staff_message']) ?></textarea>
                    <button class="btn btn-outline-pup">Update Status</button>
                    <p class="small text-muted mt-2 mb-0">“Requirements Complete” only means OSAS finished checking the documents. It is <strong>not</strong> a scholarship approval.</p>
                </form>
            </div>
            <div class="col-md-5">
                <form method="post" class="panel h-100">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="remind">
                    <h2 class="h6 fw-bold text-uppercase text-muted">Send Reminder</h2>
                    <textarea class="form-control mb-2" name="message" rows="3" maxlength="450" placeholder="e.g. Please submit your missing documents."></textarea>
                    <button class="btn btn-outline-pup"><i class="bi bi-bell"></i> Send</button>
                </form>
            </div>
        </div>

        <div class="panel mt-4">
            <h2 class="h6 fw-bold text-uppercase text-muted">Activity &amp; Correction History</h2>
            <ul class="timeline mb-0">
            <?php foreach ($log as $l): ?>
                <li>
                    <div class="small"><span class="badge bg-light text-dark border"><?= e($l['actor_type']) ?></span> <?= e($l['detail'] ?? $l['action']) ?></div>
                    <small class="text-muted"><?= fmt_date($l['created_at'], 'M d, Y g:i A') ?></small>
                </li>
            <?php endforeach; ?>
            </ul>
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
<?php require __DIR__ . '/../includes/footer.php'; ?>