<?php
require_once __DIR__ . '/../../config/config.php';
$me = require_staff();
if (!is_staff_admin($me)) {
    flash('warning', 'Only OSAS administrators can access the DB & Trigger Monitor.');
    redirect('staff/monitoring/monitor.php');
}

$pdo = db();

// 1. Live node, role & volume metrics
$nodeInfo   = $pdo->query("SELECT pg_is_in_recovery(), current_user, COALESCE(host(inet_server_addr()), 'local'), inet_server_port()")->fetch(PDO::FETCH_NUM);
$inRecovery = (bool)$nodeInfo[0];
$dbRole     = (string)$nodeInfo[1];
$nodeAddr   = $nodeInfo[2] . ':' . $nodeInfo[3];
$logTotal   = (int)$pdo->query('SELECT COUNT(*) FROM activity_log')->fetchColumn();
$qPending   = (int)$pdo->query('SELECT COUNT(*) FROM email_queue WHERE sent_at IS NULL')->fetchColumn();
$qSent      = (int)$pdo->query('SELECT COUNT(*) FROM email_queue WHERE sent_at IS NOT NULL')->fetchColumn();

// 2. Live PostgreSQL triggers registered in public schema
$triggers = $pdo->query(
    "SELECT trigger_name,
            event_object_table AS table_name,
            action_timing AS timing,
            STRING_AGG(event_manipulation, ', ' ORDER BY event_manipulation) AS events,
            action_orientation AS orientation
     FROM information_schema.triggers
     WHERE trigger_schema = 'public'
     GROUP BY trigger_name, event_object_table, action_timing, action_orientation
     ORDER BY event_object_table, trigger_name"
)->fetchAll();

// 3. Recent audit / trigger activity feed
$actionFilter = trim((string)($_GET['action'] ?? ''));
$where = '';
$args  = [];
if ($actionFilter !== '') {
    $where = 'WHERE l.action = ?';
    $args[] = $actionFilter;
}
$logStmt = $pdo->prepare(
    "SELECT l.id, l.application_id, l.actor_type, l.action, l.detail, l.created_at,
            a.full_name AS student_name, s.title AS scholarship_title
     FROM activity_log l
     LEFT JOIN applications a ON a.id = l.application_id
     LEFT JOIN scholarships s ON s.id = a.scholarship_id
     $where
     ORDER BY l.created_at DESC, l.id DESC
     LIMIT 30"
);
$logStmt->execute($args);
$logs = $logStmt->fetchAll();

$actions = $pdo->query('SELECT DISTINCT action FROM activity_log ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);

$pageTitle = 'DB & Trigger Monitor';
$area = 'staff';
$nav  = 'monitor';
require __DIR__ . '/../../includes/layout/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= url('staff/monitoring/monitor.php') ?>">Monitor</a></li>
        <li class="breadcrumb-item active">DB &amp; Trigger Monitor</li>
    </ol>
</nav>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h3 page-title mb-0">Database &amp; Trigger Monitor</h1>
        <div class="text-muted small">Live PostgreSQL triggers, audit trail, and replication node status.</div>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= url('staff/monitoring/db_monitor.php') ?>"><i class="bi bi-arrow-clockwise"></i> Refresh</a>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3">
        <div class="stat-card">
            <div class="num fs-5"><?= $inRecovery ? 'Standby (RO)' : 'Primary (RW)' ?></div>
            <div class="text-muted small">Node: <code><?= e($nodeAddr) ?></code> &middot; Role: <code><?= e($dbRole) ?></code></div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="stat-card">
            <div class="num"><?= count($triggers) ?></div>
            <div class="text-muted small">Active Triggers</div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="stat-card gold">
            <div class="num"><?= number_format($logTotal) ?></div>
            <div class="text-muted small">Activity Log Rows</div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="stat-card">
            <div class="num"><?= $qPending ?> / <?= $qSent ?></div>
            <div class="text-muted small">Email Queue (Pending / Sent)</div>
        </div>
    </div>
</div>

<div class="panel p-0 mb-4">
    <div class="p-3 border-bottom">
        <h2 class="h5 page-title mb-0">Registered PostgreSQL Triggers</h2>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>Trigger Name</th>
                    <th>Table</th>
                    <th>Timing</th>
                    <th>Event(s)</th>
                    <th>Scope</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$triggers): ?>
                <tr><td colspan="5" class="text-center text-muted py-4">No triggers found. Run <code>sql/triggers.sql</code> to load them.</td></tr>
            <?php else: foreach ($triggers as $t): ?>
                <tr>
                    <td><code><?= e($t['trigger_name']) ?></code></td>
                    <td><code><?= e($t['table_name']) ?></code></td>
                    <td><span class="badge bg-light text-dark border"><?= e($t['timing']) ?></span></td>
                    <td><span class="badge bg-info text-dark"><?= e($t['events']) ?></span></td>
                    <td class="small text-muted"><?= e($t['orientation']) ?></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="panel p-0">
    <div class="p-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="h5 page-title mb-0">Recent Trigger &amp; Audit Events</h2>
        <form method="get" class="d-flex gap-2">
            <select class="form-select form-select-sm" name="action" aria-label="Filter by action" onchange="this.form.submit()">
                <option value="">All Actions</option>
                <?php foreach ($actions as $act): ?>
                    <option value="<?= e($act) ?>" <?= $actionFilter === $act ? 'selected' : '' ?>><?= e($act) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($actionFilter !== ''): ?>
                <a class="btn btn-sm btn-outline-secondary" href="<?= url('staff/monitoring/db_monitor.php') ?>">Reset</a>
            <?php endif; ?>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>Time</th>
                    <th>Actor</th>
                    <th>Action</th>
                    <th>Application</th>
                    <th>Detail</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$logs): ?>
                <tr><td colspan="5" class="text-center text-muted py-4">No activity events recorded yet.</td></tr>
            <?php else: foreach ($logs as $l): ?>
                <tr>
                    <td class="small text-nowrap"><?= fmt_date($l['created_at'], 'M d, Y g:i A') ?></td>
                    <td><span class="badge bg-light text-dark border"><?= e($l['actor_type']) ?></span></td>
                    <td><code><?= e($l['action']) ?></code></td>
                    <td class="small">
                        <?php if ($l['application_id']): ?>
                            <a href="<?= url('staff/applicants/application_view.php?id=' . (int)$l['application_id']) ?>">
                                #<?= (int)$l['application_id'] ?><?= $l['student_name'] ? ' · ' . e($l['student_name']) : '' ?>
                            </a>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td class="small"><?= e($l['detail'] ?? '—') ?></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>
