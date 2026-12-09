<?php
require_once __DIR__ . '/../config/config.php';
$staff = require_staff();

$sid = (int)($_GET['id'] ?? 0);
$sch = find_or_404('scholarships', $sid, 'staff/monitor.php', 'Scholarship not found.');

/* ---------- Send a reminder to many students at once ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $msg = trim((string)($_POST['message'] ?? ''));
    $aud = ($_POST['audience'] ?? '') === 'incomplete' ? 'incomplete' : 'action';
    if ($msg === '') {
        flash('danger', 'Please write the reminder message.');
    } else {
        $statuses = $aud === 'action' ? ['Action Required'] : ['Submitted', 'Under Review', 'Action Required'];
        $in = implode(',', array_fill(0, count($statuses), '?'));
        $q = db()->prepare("SELECT id, student_id FROM applications WHERE scholarship_id = ? AND status IN ($in)");
        $q->execute([$sid, ...$statuses]);
        $n = 0;
        foreach ($q->fetchAll() as $a) {
            notify((int)$a['student_id'], (int)$a['id'], 'reminder', 'Reminder from OSAS (' . $sch['title'] . '): ' . mb_substr($msg, 0, 450));
            log_activity((int)$a['id'], 'staff', (int)$staff['id'], 'reminder_sent', 'OSAS sent a reminder: ' . mb_substr($msg, 0, 500));
            $n++;
        }
        flash($n ? 'success' : 'info', $n ? "Reminder sent to $n student(s)." : 'No applicants match that group right now.');
    }
    redirect('staff/applicants.php?id=' . $sid);
}

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$offset  = ($page - 1) * $perPage;

$q = db()->prepare('SELECT * FROM fn_search_applicants(?, ?, ?, ?, ?)');
$q->execute([
    $sid,
    $filters['q'],
    in_array($filters['status'], APPLICATION_STATUSES, true) ? $filters['status'] : '',
    $perPage,
    $offset,
]);
$apps      = $q->fetchAll();
$totalApps = $apps ? (int)$apps[0]['total_count'] : 0;
$pages     = max(1, (int)ceil($totalApps / $perPage));
if ($page > $pages) { $page = $pages; }

$pageTitle = 'Applicants';
$area = 'staff';
$nav  = 'monitor';
require __DIR__ . '/../includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= url('staff/monitor.php') ?>">Monitor</a></li>
        <li class="breadcrumb-item active"><?= e($sch['title']) ?></li>
    </ol>
</nav>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h3 page-title mb-0">Applicant List</h1>
        <div class="text-muted"><?= e($sch['title']) ?> · <?= (int)$sch['slots'] ?> slot(s) · Deadline <?= fmt_date($sch['deadline']) ?></div>
    </div>
    <div class="d-flex gap-2">
        <button class="btn btn-outline-pup" data-bs-toggle="modal" data-bs-target="#remindModal"><i class="bi bi-bell"></i> Send Reminder</button>
        <a class="btn btn-outline-pup" href="<?= url('staff/export.php?id=' . $sid . '&status=' . urlencode($filters['status'])) ?>"><i class="bi bi-download"></i> Export CSV</a>
    </div>
</div>

<form class="panel mb-3" method="get">
    <input type="hidden" name="id" value="<?= $sid ?>">
    <div class="row g-2 align-items-end">
        <div class="col-md-5">
            <label class="form-label small mb-1" for="q">Search</label>
            <input class="form-control" id="q" name="q" placeholder="Student name or number" value="<?= e($filters['q']) ?>">
        </div>
        <div class="col-md-4">
            <label class="form-label small mb-1" for="status">Status</label>
            <select class="form-select" id="status" name="status">
                <option value="">All</option>
                <?php foreach (APPLICATION_STATUSES as $s): ?><option <?= $filters['status'] === $s ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3 d-flex gap-2">
            <button class="btn btn-pup flex-fill">Filter</button>
            <a class="btn btn-outline-secondary" href="<?= url('staff/applicants.php?id=' . $sid) ?>">Reset</a>
        </div>
    </div>
</form>

<?php if (!$apps): ?>
    <div class="panel text-center text-muted py-5">No applicants found.</div>
<?php else: ?>
<div class="panel p-0">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Student Name</th><th>Program</th><th>Year and Section</th><th>Submission Date</th><th>Documents</th><th>Application Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($apps as $a): ?>
                <tr>
                    <td>
                        <a class="fw-semibold" href="<?= url('staff/application_view.php?id=' . (int)$a['id']) ?>"><?= e($a['full_name']) ?></a>
                        <div class="small text-muted"><?= e($a['student_no']) ?></div>
                    </td>
                    <td><?= e($a['program']) ?></td>
                    <td><?= e($a['year_section']) ?></td>
                    <td class="small"><?= fmt_date($a['submitted_at'], 'M d, Y g:i A') ?></td>
                    <td class="small"><?= (int)$a['doc_ok'] ?> / <?= (int)$a['doc_total'] ?> verified</td>
                    <td><?= status_badge($a['status']) ?></td>
                    <td class="text-end"><a class="btn btn-sm btn-pup" href="<?= url('staff/application_view.php?id=' . (int)$a['id']) ?>">View Details</a></td>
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
            $qs = http_build_query(['id' => $sid, 'q' => $filters['q'], 'status' => $filters['status'], 'page' => $p]);
        ?>
            <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                <a class="page-link" href="<?= url('staff/applicants.php?' . $qs) ?>"><?= $p ?></a>
            </li>
        <?php endfor; ?>
    </ul>
</nav>
<?php endif; ?>
<?php endif; ?>

<div class="modal fade" id="remindModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" class="modal-content">
            <?= csrf_field() ?>
            <div class="modal-header modal-pup"><h2 class="modal-title h5">Send Reminder</h2><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="audience">Send to</label>
                    <select class="form-select" id="audience" name="audience">
                        <option value="action">Applicants with “Action Required”</option>
                        <option value="incomplete">All applicants whose requirements are not yet complete</option>
                    </select>
                </div>
                <label class="form-label" for="message">Message</label>
                <textarea class="form-control" id="message" name="message" rows="4" maxlength="450" required>Please complete and submit your remaining scholarship requirements as soon as possible.</textarea>
                <div class="form-text">Students see this in their notifications on the My Applications page.</div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-pup">Send Reminder</button></div>
        </form>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>