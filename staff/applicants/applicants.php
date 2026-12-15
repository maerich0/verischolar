<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/applicants/match.php';
$staff = require_staff();

$sid = (int)($_GET['id'] ?? 0);
$sch = find_or_404('scholarships', $sid, 'staff/monitoring/monitor.php', 'Scholarship not found.');

$resubmitRequirementsQ = db()->prepare('SELECT id, name FROM scholarship_requirements WHERE scholarship_id=? AND is_active=1 ORDER BY sort_order,id');
$resubmitRequirementsQ->execute([$sid]);
$resubmitRequirements = $resubmitRequirementsQ->fetchAll();

/* ---------- Search ---------- */
$filters = [
    'q' => trim((string)($_GET['q'] ?? '')),
    'status' => trim((string)($_GET['status'] ?? '')),
    'sort' => (($_GET['sort'] ?? 'newest') === 'az' ? 'az' : 'newest'),
];

/* ---------- Send Update: Qualified / Not Qualified to the students in the "List of Applicants" ---------- */
$upd       = ['result' => '', 'names' => '', 'link' => '', 'note' => ''];
$updErrors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $upd['result'] = (string)($_POST['result'] ?? '');
    $upd['names']  = mb_substr(trim((string)($_POST['names'] ?? '')), 0, 20000);
    $upd['link']   = trim((string)($_POST['gc_link'] ?? ''));
    $upd['note']   = trim((string)($_POST['resubmit_note'] ?? ''));
    $resubmitReqs = array_values(array_unique(array_map('intval', (array)($_POST['resubmit_requirements'] ?? []))));

    if (!isset(SEND_UPDATE_RESULTS[$upd['result']]) && $upd['result'] !== 'need_resubmission') {
        $updErrors[] = 'Please choose Qualified or Not Qualified.';
    }
    if ($upd['names'] === '') {
        $updErrors[] = 'Please list the applicants who should receive this update (one name per line).';
    }
    if ($upd['result'] === 'qualified' && $upd['link'] === '') { $updErrors[] = 'A group chat link is required for qualified students.'; }
    if ($upd['result'] === 'need_resubmission' && !$resubmitReqs) { $updErrors[] = 'Select at least one requirement that must be resubmitted.'; }
    if ($upd['result'] === 'need_resubmission' && $upd['note'] === '') { $updErrors[] = 'Please enter the concern in the Note field.'; }
    if ($upd['link'] !== '' && !valid_group_chat_link($upd['link'])) {
        $updErrors[] = 'Please paste a valid Messenger group chat link that starts with https:// (for example https://m.me/j/...).';
    }
    if (!$updErrors && !send_update_installed()) {
        $updErrors[] = 'Nothing was sent. Please run sql/update_send_update.sql on the database first.';
    }

    $match = $updErrors ? null : match_applicant_names($sid, $upd['names']);
    if ($match !== null && !$match['matched']) {
        $updErrors[] = 'None of the listed names match an applicant of this scholarship. Nothing was sent.';
    }

    if (!$updErrors) {
        $label   = $upd['result'] === 'need_resubmission' ? 'Need Resubmission' : SEND_UPDATE_RESULTS[$upd['result']];
        $selectedRequirementNames = [];
        if ($upd['result'] === 'need_resubmission') {
            $selectedRequirementNames = array_values(array_map(
                static fn($r) => (string)$r['name'],
                array_filter($resubmitRequirements, static fn($r) => in_array((int)$r['id'], $resubmitReqs, true))
            ));
        }
        $message = $upd['result'] === 'need_resubmission'
            ? 'The providers checked your application for "' . $sch['title'] . '". You need to resubmit the following document(s): '
                . implode(', ', $selectedRequirementNames) . '. Please open My Applications and upload the requested file(s).'
            : result_notification($upd['result'], (string)$sch['title']);
        $link    = ($upd['result'] === 'qualified' && $upd['link'] !== '') ? $upd['link'] : null;
        $sent    = [];
        $failed  = [];
        foreach ($match['matched'] as $m) {
            try {
                if ($upd['result'] === 'need_resubmission') {
                    $pdo = db();
                    $pdo->beginTransaction();
                    $in = implode(',', array_fill(0, count($resubmitReqs), '?'));
                    $rq = $pdo->prepare("UPDATE application_documents SET status='Needs Correction', staff_comment=?, reviewed_at=CURRENT_TIMESTAMP, reviewed_by=? WHERE application_id=? AND requirement_id IN ($in)");
                    $rq->execute(array_merge([$upd['note'], (int)$staff['id'], (int)$m['id']], $resubmitReqs));
                    if ($rq->rowCount() < 1) { $pdo->rollBack(); throw new RuntimeException('No matching requirement was found for ' . $m['full_name']); }
                    $pdo->prepare("UPDATE applications SET status='Under Review', forwarded_at=NULL, forwarded_by=NULL, resubmission_requested_at=CURRENT_TIMESTAMP, resubmission_completed_at=NULL WHERE id=?")->execute([(int)$m['id']]);
                    log_activity((int)$m['id'], 'staff', (int)$staff['id'], 'resubmission_requested', 'Requirements requested: ' . $upd['note']);
                    $pdo->commit();
                }
                notify(
                    (int)$m['student_id'],
                    (int)$m['id'],
                    $upd['result'],
                    $message,
                    $upd['result'] === 'need_resubmission' ? 'Resubmission required: ' . $sch['title'] : 'Scholarship result: ' . $sch['title'],
                    $link,
                    $link !== null && $upd['result'] === 'qualified' ? 'Join this link for more updates' : null,
                    $message
                );
                $sent[] = $m['full_name'];
            } catch (Throwable $ex) {
                error_log('VeriScholar send update failed: ' . $ex->getMessage());
                $failed[] = $m['full_name'];
                continue;
            }
            try {
                log_activity($m['id'], 'staff', (int)$staff['id'], 'result_sent',
                    'OSAS sent the result: ' . $label . ($link ? ' (with group chat link)' : '') . '.');
            } catch (Throwable $ex) {
                error_log('VeriScholar result log failed: ' . $ex->getMessage());
            }
        }

        if ($sent) {
            flash('success', '"' . $label . '" update sent to ' . count($sent) . ' student(s): ' . implode('; ', $sent) . '.');
        }
        $skipped = $match['unmatched'];
        foreach ($match['ambiguous'] as $typed => $opts) { $skipped[] = $typed . ' (more than one match, use the email instead)'; }
        if ($skipped) {
            flash('warning', 'Not sent, no matching applicant found: ' . implode('; ', $skipped));
        }
        if ($failed) {
            flash('danger', 'Could not notify: ' . implode('; ', $failed) . '. Please try again for these students.');
        }
        redirect('staff/applicants/applicants.php?id=' . $sid);
    }
    // errors: the page is shown again with the dialog open and the typed list kept
}

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$offset  = ($page - 1) * $perPage;

$specialStatus = ['Needs Correction', 'Already Complied', 'Closed Application'];
if (in_array($filters['status'], $specialStatus, true)) {
    // Apply these workflow filters in SQL BEFORE pagination; filtering only the current page
    // would hide matching applicants on later pages and produce incorrect totals.
    $whereStatus = match ($filters['status']) {
        'Needs Correction' => "(EXISTS (SELECT 1 FROM application_documents d JOIN scholarship_requirements sr ON sr.id=d.requirement_id AND sr.is_active=1 WHERE d.application_id=a.id AND d.status='Needs Correction') OR (a.resubmission_requested_at IS NOT NULL AND a.resubmission_completed_at IS NULL))",
        'Already Complied' => "a.resubmission_completed_at IS NOT NULL",
        'Closed Application' => "a.forwarded_at IS NOT NULL AND a.resubmission_completed_at IS NULL",
    };
    $sql = "SELECT a.id, a.student_id, a.scholarship_id, a.applicant_type, a.full_name, a.birthday,
                   a.address, a.program, a.year_section, a.status, a.staff_message, a.submitted_at, a.updated_at,
                   st.student_no,
                   (SELECT COUNT(*) FROM application_documents d JOIN scholarship_requirements sr ON sr.id=d.requirement_id AND sr.is_active=1 WHERE d.application_id=a.id) AS doc_total,
                   (SELECT COUNT(*) FROM application_documents d JOIN scholarship_requirements sr ON sr.id=d.requirement_id AND sr.is_active=1 WHERE d.application_id=a.id AND d.status='Verified') AS doc_ok,
                   COUNT(*) OVER() AS total_count
            FROM applications a JOIN students st ON st.id=a.student_id
            WHERE a.scholarship_id=? AND $whereStatus
              AND (COALESCE(TRIM(?),'')='' OR a.full_name ILIKE '%'||TRIM(?)||'%' OR st.email ILIKE '%'||TRIM(?)||'%')
            ORDER BY " . ($filters['sort'] === 'az' ? 'a.full_name ASC' : 'a.submitted_at DESC') . "
            LIMIT ? OFFSET ?";
    $q = db()->prepare($sql);
    $q->execute([$sid, $filters['q'], $filters['q'], $filters['q'], $perPage, $offset]);
    $apps = $q->fetchAll();
} else {
    $q = db()->prepare('SELECT * FROM fn_search_applicants(?, ?, ?, ?, ?)');
    $q->execute([
        $sid,
        $filters['q'],
        in_array($filters['status'], ['Submitted','Under Review','Requirements Verified','Forwarded to Providers'], true) ? $filters['status'] : '',
        $perPage,
        $offset,
    ]);
    $apps = $q->fetchAll();
    if ($filters['sort'] === 'az') {
        usort($apps, static fn($a, $b) => strcasecmp((string)$a['full_name'], (string)$b['full_name']));
    }
}
// Provider/resubmission state for the rows currently displayed.
$forwardedAt = [];
if ($apps) {
    $ids = array_values(array_unique(array_map('intval', array_column($apps, 'id'))));
    $fq  = db()->prepare('SELECT id, forwarded_at, resubmission_requested_at, resubmission_completed_at FROM applications WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $fq->execute($ids);
    foreach ($fq->fetchAll() as $fr) { $forwardedAt[(int)$fr['id']] = $fr; }
}
$totalApps = $apps ? (int)$apps[0]['total_count'] : 0;
$pages     = max(1, (int)ceil($totalApps / $perPage));
if ($page > $pages) { $page = $pages; }

// Who "Submit Applications to Provider" would include (the whole scholarship, whatever the search shows):
// everyone not yet forwarded and without a document that needs correction.
$cq = db()->prepare(
    "SELECT a.full_name, CASE WHEN (a.status = 'Forwarded to Providers' OR a.forwarded_at IS NOT NULL) THEN 1 ELSE 0 END AS done,
            CASE WHEN NOT EXISTS (
                SELECT 1 FROM scholarship_requirements sr
                WHERE sr.scholarship_id = a.scholarship_id AND sr.is_active = 1
                  AND NOT EXISTS (
                    SELECT 1 FROM application_documents d
                    JOIN document_files f ON f.document_id = d.id AND f.is_current = 1
                    WHERE d.application_id = a.id AND d.requirement_id = sr.id AND d.status = 'Verified'
                  )
            ) THEN 1 ELSE 0 END AS complete
     FROM applications a WHERE a.scholarship_id = ? ORDER BY a.full_name"
);
$cq->execute([$sid]);
$everyone = $cq->fetchAll();
$done     = count(array_filter($everyone, fn($r) => (bool)$r['done']));
$held     = array_column(array_filter($everyone, fn($r) => !$r['done'] && !(bool)$r['complete']), 'full_name');
$ready    = count(array_filter($everyone, fn($r) => !$r['done'] && (bool)$r['complete']));

// Last provider address used for this scholarship, to save typing
$lq = db()->prepare('SELECT provider_email, submitted_at FROM provider_submissions WHERE scholarship_id = ? ORDER BY submitted_at DESC, id DESC LIMIT 1');
try { $lq->execute([$sid]); $lastSub = $lq->fetch() ?: null; } catch (PDOException $ex) { $lastSub = null; }

$extraScripts = '<script src="' . url('assets/js/suggest.js') . '?v=' . APP_ASSET_VERSION . '"></script>'
              . '<script src="' . url('assets/js/applicant_search.js') . '?v=' . APP_ASSET_VERSION . '"></script>'
              . '<script src="' . url('assets/js/record_export.js') . '?v=' . APP_ASSET_VERSION . '"></script>'
              . '<script src="' . url('assets/js/send_update.js') . '?v=' . APP_ASSET_VERSION . '"></script>';
$pageTitle = 'Applicants';
$area = 'staff';
$nav  = 'monitor';
require __DIR__ . '/../../includes/layout/header.php';
?>
<style>
/* Status color palette */

/* Provider submission badges */
.badge.vs-waiting  { background:#FBF0D2; color:#8A5A00; border:1px solid #EBD59A; }
.badge.vs-needs    { background:#FBE4E1; color:#9E1F1A; border:1px solid #F1B8B2; }
.badge.vs-complied { background:#E3F1E7; color:#256B3E; border:1px solid #B9DCC5; }
.badge.vs-closed   { background:#ECEAE6; color:#55504A; border:1px solid #CFCAC1; }

/* Dropdown status option colors */
select#status option { color:#2B2B2B; font-weight:600; }
select#status option[value="Submitted"] { color:#5B5547; }
select#status option[value="Under Review"] { color:#8A5A00; }
select#status option[value="Requirements Verified"],
select#status option[value="Forwarded to Providers"],
select#status option[value="Already Complied"] { color:#256B3E; }
select#status option[value="Needs Correction"] { color:#9E1F1A; }
select#status option[value="Closed Application"] { color:#6F6A63; }

/* Links & table */
.table a.fw-semibold, .breadcrumb-item a { color:#7A1313; }
.table a.fw-semibold:hover, .breadcrumb-item a:hover { color:#5E0E0E; }
.table thead th { color:#6B1A1A; }
.table-hover > tbody > tr:hover > * { --bs-table-bg-state:#F3EFE6; }

/* Alerts */
.alert.alert-warning   { background:#FBF0D2; color:#8A5A00; border-color:#EBD59A; }
.alert.alert-danger    { background:#FBE4E1; color:#9E1F1A; border-color:#F1B8B2; }
.alert.alert-success   { background:#E3F1E7; color:#256B3E; border-color:#B9DCC5; }
.alert.alert-info,
.alert.alert-secondary { background:#ECE7DA; color:#5B5547; border-color:#D8D1BF; }

/* Form, checkboxes, and pagination */
.form-control:focus, .form-select:focus, .form-check-input:focus { border-color:#E0A030; box-shadow:0 0 0 .2rem rgba(224,160,48,.25); }
.form-check-input:checked { background-color:#7A1313; border-color:#7A1313; }
.pagination .page-link { color:#7A1313; }
.pagination .page-link:hover { color:#5E0E0E; background:#F3EFE6; }
.pagination .page-item.active .page-link { background:#7A1313; border-color:#7A1313; color:#fff; }
.pagination .page-link:focus { box-shadow:0 0 0 .2rem rgba(224,160,48,.35); }

/* Font */
@import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&family=Playfair+Display:wght@700&display=swap');
.vs-page, .panel, .table { font-family:"Inter","Segoe UI",Arial,sans-serif; }
.vs-title { margin:0 0 .25rem; padding:0; border:0; font-family:"Playfair Display", Georgia, serif;
  font-size:clamp(1.6rem, 2.6vw, 2rem); font-weight:700; line-height:1.2; color:#5c1414; }
.vs-sub { font-size:.875rem; color:#5f5a55; }

/* Back button */
.back-btn { display:inline-flex; align-items:center; gap:.4rem; min-height:34px; padding:.3rem .8rem; background:#fff;
  border:1px solid #7A1313; border-radius:8px; color:#7A1313; font-weight:600; font-size:.82rem; text-decoration:none; }
.back-btn:hover, .back-btn:focus-visible, .back-btn:active { background:#7A1313; color:#fff; }

/* Compact buttons and inputs */
#record-tools .btn, form.panel .btn, .table .btn { display:inline-flex; align-items:center; justify-content:center; gap:.35rem;
  min-height:34px; height:34px; padding:0 .8rem; font-size:.82rem; font-weight:600; white-space:nowrap; }
.table .btn { height:30px; min-height:30px; font-size:.78rem; }
form.panel .form-control, form.panel .form-select { height:34px; min-height:34px; padding-top:.2rem; padding-bottom:.2rem; font-size:.84rem; }

/* Table */
.table thead th { font-size:.72rem; }
.table td { font-size:.84rem; }
.table a.fw-semibold { text-decoration:none; }
.table .badge { font-size:.72rem; font-weight:600; }
</style>
<?php
$parts = preg_split('/\s+[-–—]\s+/u', trim((string)$sch['title']), 2);
$isLgu = mb_strtolower(trim((string)$sch['provider'])) === 'local government scholarship' && count($parts) === 2;
$backUrl   = $isLgu ? url('staff/monitoring/monitor.php?program=' . urlencode($parts[0])) : url('staff/monitoring/monitor.php');
$backLabel = $isLgu ? 'Back to ' . $parts[0] : 'Back to Monitor';
?>
<a class="back-btn mb-3" href="<?= e($backUrl) ?>"><i class="bi bi-arrow-left"></i> <?= e($backLabel) ?></a>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="vs-title">Applicant List</h1>
        <div class="vs-sub"><?= e($sch['title']) ?> · <?= (int)$sch['slots'] ?> slot(s) · Deadline <?= fmt_date($sch['deadline']) ?></div>
    </div>
    <div class="d-flex flex-wrap gap-2" id="record-tools" data-prepare-url="<?= e(url('staff/exports/export_prepare.php?id=' . $sid)) ?>">
        <button type="button" class="btn btn-outline-pup" data-bs-toggle="modal" data-bs-target="#updateModal"><i class="bi bi-megaphone"></i> Send Update</button>
        <button type="button" class="btn btn-outline-pup" id="btn-export-record" data-url="<?= e(url('staff/exports/export.php?id=' . $sid)) ?>"><i class="bi bi-file-earmark-spreadsheet"></i> Export Record</button>
        <button type="button" class="btn btn-pup" data-bs-toggle="modal" data-bs-target="#providerModal" <?= $ready > 0 ? '' : 'disabled' ?> <?= $ready > 0 ? '' : 'title="No applications are ready to be submitted"' ?>><i class="bi bi-send"></i> Submit Applications to Provider</button>
    </div>
</div>
<div class="alert d-none" id="export-status" role="status"></div>

<form class="panel mb-3" method="get">
    <input type="hidden" name="id" value="<?= $sid ?>">
    <div class="row g-2 align-items-end">
        <div class="col-md-5">
            <label class="form-label small mb-1" for="q">Search</label>
            <input class="form-control" id="q" name="q" placeholder="Student name or email" value="<?= e($filters['q']) ?>"
                   data-suggest-url="<?= e(url('staff/applicants/applicant_suggest.php?id=' . $sid)) ?>">
        </div>
        <div class="col-md-3">
            <label class="form-label small mb-1" for="status">Status</label>
            <select class="form-select" id="status" name="status">
                <option value="">All status</option>
                <?php foreach (['Submitted','Under Review','Requirements Verified','Forwarded to Providers','Needs Correction','Already Complied','Closed Application'] as $statusOption): ?>
                <option value="<?= e($statusOption) ?>" <?= $filters['status'] === $statusOption ? 'selected' : '' ?>><?= e($statusOption) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small mb-1" for="sort">Sort name</label>
            <select class="form-select" id="sort" name="sort">
                <option value="newest" <?= $filters['sort'] === 'newest' ? 'selected' : '' ?>>Newest</option>
                <option value="az" <?= $filters['sort'] === 'az' ? 'selected' : '' ?>>A–Z</option>
            </select>
        </div>
        <div class="col-md-2 d-flex gap-2">
            <button class="btn btn-pup flex-fill">Filter</button>
            <a class="btn btn-outline-secondary" href="<?= url('staff/applicants/applicants.php?id=' . $sid) ?>">Reset</a>
        </div>
    </div>
</form>

<?php if (!$apps): ?>
    <div class="panel text-center text-muted py-5">No applicants found.</div>
<?php else: ?>
<div class="panel p-0">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Student Name</th><th>Program</th><th>Year and Section</th><th>Submission Date</th><th>Documents</th><th>Provider Submission</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($apps as $a): ?>
                <tr>
                    <td>
                        <a class="fw-semibold" href="<?= url('staff/applicants/application_view.php?id=' . (int)$a['id']) ?>"><?= e($a['full_name']) ?></a>
                        <div class="small text-muted"><?= e(trim((string)($a['student_no'] ?? '')) !== '' ? $a['student_no'] : 'No student number') ?></div>
                    </td>
                    <td><?= e($a['program']) ?></td>
                    <td><?= e($a['year_section']) ?></td>
                    <td class="small"><?= fmt_date($a['submitted_at'], 'M d, Y g:i A') ?></td>
                    <td class="small"><?= (int)$a['doc_ok'] ?> / <?= (int)$a['doc_total'] ?> verified</td>
                    <td class="small">
                        <?php
                            $providerState = db()->prepare("SELECT EXISTS(SELECT 1 FROM application_documents d JOIN scholarship_requirements sr ON sr.id=d.requirement_id AND sr.is_active=1 WHERE d.application_id=? AND d.status='Needs Correction')");
                            $providerState->execute([(int)$a['id']]);
                            $needsResubmit = (bool)$providerState->fetchColumn();
                        ?>
                        <?php if (!empty($forwardedAt[(int)$a['id']]['resubmission_requested_at']) && empty($forwardedAt[(int)$a['id']]['resubmission_completed_at'])): ?>
                            <span class="badge vs-needs">Needs Correction</span>
                        <?php elseif ($needsResubmit): ?>
                            <span class="badge vs-needs">Needs Correction</span>
                        <?php elseif (!empty($forwardedAt[(int)$a['id']]['resubmission_completed_at'])): ?>
                            <span class="badge vs-complied">Already Complied</span>
                        <?php elseif (!empty($forwardedAt[(int)$a['id']]['forwarded_at'])): ?>
                            <span class="badge vs-closed">Closed Application</span><div class="text-muted mt-1"><?= fmt_date($forwardedAt[(int)$a['id']]['forwarded_at'], 'M d, Y g:i A') ?></div>
                        <?php else: ?>
                            <span class="text-muted">Not yet forwarded</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end"><a class="btn btn-sm btn-pup" href="<?= url('staff/applicants/application_view.php?id=' . (int)$a['id']) ?>">View Details</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<p class="text-muted small mt-2">Showing <?= count($apps) ?> of <?= $totalApps ?> applicant(s).</p>
<?php if ($pages > 1): ?>
<nav aria-label="Applicants pagination" class="mt-3">
    <ul class="pagination justify-content-center mb-0">
        <?php for ($p = 1; $p <= $pages; $p++):
            $qs = http_build_query(['id' => $sid, 'q' => $filters['q'], 'status' => $filters['status'], 'sort' => $filters['sort'], 'page' => $p]);
        ?>
            <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                <a class="page-link" href="<?= url('staff/applicants/applicants.php?' . $qs) ?>"><?= $p ?></a>
            </li>
        <?php endfor; ?>
    </ul>
</nav>
<?php endif; ?>
<?php endif; ?>

<div class="modal fade" id="updateModal" tabindex="-1" aria-labelledby="update-title" aria-hidden="true"<?= $updErrors ? ' data-open="1"' : '' ?>>
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="post" class="modal-content" id="update-form" novalidate
              data-match-url="<?= e(url('staff/applicants/update_match.php')) ?>" data-sid="<?= $sid ?>" data-title="<?= e($sch['title']) ?>">
            <?= csrf_field() ?>
            <div class="modal-header modal-pup"><h2 class="modal-title h5" id="update-title">Send Update</h2><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?php if ($updErrors): ?>
                    <div class="alert alert-danger py-2 small"><ul class="mb-0"><?php foreach ($updErrors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
                <?php endif; ?>
                <div class="mb-3">
                    <label class="form-label" for="upd-result">Update / Result</label>
                    <select class="form-select" id="upd-result" name="result" required>
                        <option value="" <?= $upd['result'] === '' ? 'selected' : '' ?> disabled>-- Select result --</option>
                        <option value="need_resubmission" <?= $upd['result'] === 'need_resubmission' ? 'selected' : '' ?>>Need Resubmission</option>
                        <?php foreach (SEND_UPDATE_RESULTS as $k => $label): ?>
                            <option value="<?= e($k) ?>" <?= $upd['result'] === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="upd-names">List of Applicants</label>
                    <textarea class="form-control" id="upd-names" name="names" rows="6" required
                              placeholder="One name per line, e.g.&#10;Juan P. Dela Cruz&#10;Santos, Maria&#10;(an email address also works)"><?= e($upd['names']) ?></textarea>
                    <div class="form-text">Only the students listed here are notified. Names are matched with this scholarship’s applicants automatically.</div>
                    <div class="upd-preview" id="upd-preview" aria-live="polite"></div>
                </div>
                <div id="resubmission-fields" class="<?= $upd['result'] === 'need_resubmission' ? '' : 'd-none' ?>">
                    <div class="fw-semibold mb-2">Select requirements that needed to be submitted</div>
                    <?php foreach ($resubmitRequirements as $rr): ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="resubmit_requirements[]" value="<?= (int)$rr['id'] ?>" id="resub-<?= (int)$rr['id'] ?>" <?= in_array((int)$rr['id'], $resubmitReqs ?? [], true) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="resub-<?= (int)$rr['id'] ?>"><?= e($rr['name']) ?></label>
                    </div>
                    <?php endforeach; ?>
                    <label class="form-label mt-3" for="resubmit-note">Note</label>
                    <textarea class="form-control" id="resubmit-note" name="resubmit_note" rows="3" placeholder="Explain the concern"><?= e($upd['note']) ?></textarea>
                </div>
                <div class="mb-1">
                    <label class="form-label" for="upd-link">Join this link for more updates</label>
                    <input class="form-control" type="url" id="upd-link" name="gc_link" maxlength="500" inputmode="url" <?= $upd['result'] === 'qualified' ? 'required' : '' ?>
                           placeholder="https://m.me/j/..." value="<?= e($upd['link']) ?>">
                    <div class="form-text">Required when the result is Qualified. The link will be included in the notification and email.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-pup" id="upd-send"><i class="bi bi-megaphone"></i> Send Update</button>
            </div>
        </form>
    </div>
</div>
<div class="modal fade" id="providerModal" tabindex="-1" aria-labelledby="provider-title" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form method="post" action="<?= url('staff/scholarships/submit_provider.php') ?>" id="provider-form" class="modal-content"
              data-count="<?= (int)$ready ?>" data-held="<?= e(implode('; ', $held)) ?>" data-title="<?= e($sch['title']) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= $sid ?>">
            <div class="modal-header modal-pup"><h2 class="modal-title h5" id="provider-title">Submit Applications to Provider</h2><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
              <div id="provider-fields">
                <p class="small mb-2"><strong><?= $ready ?></strong> application(s) will be sent with their information and documents as an Excel file.</p>
                <?php if ($done): ?>
                <div class="alert alert-secondary small py-2"><?= $done ?> already forwarded earlier and will not be sent again.</div>
                <?php endif; ?>
                <?php if ($held): ?>
                <div class="alert alert-warning small py-2"><?= count($held) ?> not included because a document needs correction: <?= e(implode('; ', $held)) ?></div>
                <?php endif; ?>
                <div class="mb-3">
                    <label class="form-label" for="provider-email">Provider’s email address</label>
                    <input class="form-control" type="email" id="provider-email" name="email" required maxlength="190" value="<?= e($lastSub['provider_email'] ?? '') ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="provider-subject">Subject</label>
                    <input class="form-control" id="provider-subject" value="<?= e($sch['title']) ?>" readonly>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="provider-note">Note</label>
                    <textarea class="form-control" id="provider-note" name="note" rows="5" maxlength="2000" placeholder="Message to the provider (optional)"></textarea>
                    <div class="form-text">A formal greeting, your name and the OSAS signature are added automatically.</div>
                </div>
                <div class="small text-muted">Forwarding is not an approval. The provider makes the final evaluation and selection.</div>
              </div>
              <!-- Final confirmation before anything is sent -->
              <div id="confirm-panel" class="d-none">
                <div class="alert alert-warning mb-3"><i class="bi bi-exclamation-triangle-fill"></i> <strong>Please confirm</strong></div>
                <p class="mb-2" id="confirm-text"></p>
                <p class="small text-muted">The applicants will be marked as forwarded and notified in the system and by email. This cannot be undone, and they will not be sent again.</p>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary" id="confirm-cancel">Go back</button>
                    <button type="button" class="btn btn-pup" id="confirm-ok"><i class="bi bi-send-check"></i> Yes, submit</button>
                </div>
              </div>
              <div class="alert d-none mt-3" id="send-status" role="status"></div>
            </div>
            <div class="modal-footer" id="provider-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-pup" id="provider-send" <?= $ready ? '' : 'disabled' ?>><i class="bi bi-send"></i> Send</button></div>
        </form>
    </div>
</div>

<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>