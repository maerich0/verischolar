<?php
require_once __DIR__ . '/../../config/config.php';
require_staff();

// All scholarships with their category (provider) and counts
$all = db()->query(
    "SELECT s.id, s.title, s.provider, s.slots, s.deadline,
            COALESCE(NULLIF(TRIM(p.name), ''), NULLIF(TRIM(s.provider), ''), 'Other Scholarships') AS category_name,
            (SELECT COUNT(*) FROM applications a WHERE a.scholarship_id = s.id) AS total_apps,
            (SELECT COUNT(*) FROM applications a WHERE a.scholarship_id = s.id AND a.status IN ('Submitted','Under Review')) AS to_review,
            (SELECT COUNT(*) FROM applications a WHERE a.scholarship_id = s.id AND EXISTS (SELECT 1 FROM application_documents d WHERE d.application_id = a.id AND d.status = 'Needs Correction')) AS waiting
     FROM scholarships s
     LEFT JOIN providers p ON p.id = s.provider_id
     ORDER BY category_name ASC, s.created_at DESC, s.id DESC"
)->fetchAll();

// Always group by category first, then drill down into specific scholarships
$categories = [];
foreach ($all as $s) {
    $cat = (string)$s['category_name'];
    $key = mb_strtolower($cat);
    if (!isset($categories[$key])) {
        $categories[$key] = [
            'heading'    => $cat,
            'slots'      => 0,
            'total_apps' => 0,
            'to_review'  => 0,
            'waiting'    => 0,
            'items'      => [],
        ];
    }
    foreach (['slots', 'total_apps', 'to_review', 'waiting'] as $f) {
        $categories[$key][$f] += (int)$s[$f];
    }
    $itemTitle = (string)$s['title'];
    if (mb_strtolower($cat) === 'local government scholarship') {
        $parts = preg_split('/\s+[-–—]\s+/u', trim($itemTitle), 2);
        if (count($parts) === 2) {
            $itemTitle = $parts[1];
        }
    }
    $categories[$key]['items'][] = array_merge($s, ['heading' => $itemTitle]);
}

// ?category=... (or ?program=...) shows the scholarships inside that category
$category = trim((string)($_GET['category'] ?? $_GET['program'] ?? ''));
$selected = $category !== '' ? ($categories[mb_strtolower($category)] ?? null) : null;
$list     = $selected ? $selected['items'] : array_values($categories);

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 12;
$pages   = max(1, (int)ceil(count($list) / $perPage));
if ($page > $pages) { $page = $pages; }
$rows    = array_slice($list, ($page - 1) * $perPage, $perPage);

$pageTitle = 'Monitor';
$area = 'staff';
$nav  = 'monitor';
require __DIR__ . '/../../includes/layout/header.php';
?>
<style>
@import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&family=Playfair+Display:wght@700&display=swap');
.vs-title { margin:0; padding:0 0 .75rem; font-family:"Playfair Display", Georgia, serif !important; font-size:2rem; font-weight:700; line-height:1.25; color:#5c1414; border:0; border-bottom:1px solid #ddd8cf; }
.back-btn { display:inline-flex; align-items:center; gap:.4rem; min-height:34px; padding:.3rem .8rem; background:#fff;
  border:1px solid #7A1313; border-radius:8px; color:#7A1313; font-weight:600; font-size:.82rem; text-decoration:none; }
.back-btn:hover, .back-btn:focus-visible { background:#7A1313; color:#fff; }
.mon-list { background:#fff; border:1px solid #E6E0D3; border-radius:12px; overflow:hidden; box-shadow:0 6px 20px rgba(74,20,20,.06); }
.mon-row { display:grid; grid-template-columns:minmax(0,1fr) auto 24px; gap:1.25rem; align-items:center; padding:1.05rem 1.5rem; text-decoration:none; color:inherit; border-left:4px solid transparent; }
.mon-row + .mon-row { border-top:1px solid #EFEADD; }
.mon-row:hover, .mon-row:focus-visible { background:#FBF8F1; border-left-color:#E0A030; color:inherit; }
.mon-title { display:block; font-family:"Inter","Segoe UI",Arial,sans-serif; font-weight:600; font-size:1.02rem; color:#6B1A1A; }
.mon-meta { display:flex; flex-wrap:wrap; gap:.45rem; margin-top:.4rem; }
.mon-stat { display:inline-flex; align-items:center; gap:.35rem; padding:.22rem .55rem; background:#F7F4EC; border:1px solid #E6E0D3; border-radius:6px; font-size:.78rem; color:#6D6656; line-height:1.25; }
.mon-stat strong { font-weight:700; color:#3D1919; }
.mon-badges { display:flex; flex-wrap:wrap; justify-content:flex-end; gap:.4rem; }
.badge.vs-review  { background:#FBE9E7; color:#7A1313; border:1px solid #EFC7C1; }
.badge.vs-waiting { background:#FBF0D2; color:#8A5A00; border:1px solid #EBD59A; }
.mon-go { color:#B9B29F; text-align:right; }
.mon-row:hover .mon-go { color:#7A1313; }
.pagination .page-link { color:#7A1313; }
.pagination .page-link:hover { color:#5E0E0E; background:#F3EFE6; }
.pagination .page-item.active .page-link { background:#7A1313; border-color:#7A1313; color:#fff; }
.pagination .page-link:focus { box-shadow:0 0 0 .2rem rgba(224,160,48,.35); }
@media (max-width:575.98px) { .mon-row { grid-template-columns:1fr; gap:.4rem; padding:.9rem 1rem; } .mon-badges { justify-content:flex-start; } .mon-go { display:none; } }
</style>
<?php if ($selected): ?>
    <a class="back-btn mb-3" href="<?= url('staff/monitoring/monitor.php') ?>"><i class="bi bi-arrow-left"></i> Back to Monitor</a>
<?php endif; ?>

<h1 class="vs-title mb-2"><?= $selected ? e($selected['heading']) : 'Monitor' ?></h1>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <p class="text-muted mb-0">Select a <?= $selected ? 'scholarship' : 'category' ?> to see its <?= $selected ? 'applicants' : 'scholarships' ?>.</p>
    <?php if (is_staff_admin()): ?>
    <a class="back-btn" href="<?= url('staff/monitoring/db_monitor.php') ?>"><i class="bi bi-database-check"></i> DB &amp; Trigger Monitor</a>
    <?php endif; ?>
</div>

<?php if (!$rows): ?>
    <div class="panel text-center text-muted py-5">No scholarships yet.</div>
<?php else: ?>
<div class="mon-list">
    <?php foreach ($rows as $s):
        $isCategory = isset($s['items']);
        $href = $isCategory ? url('staff/monitoring/monitor.php?category=' . urlencode($s['heading'])) : url('staff/applicants/applicants.php?id=' . (int)$s['id']);
    ?>
    <a class="mon-row" href="<?= e($href) ?>">
        <span>
            <span class="mon-title"><?= e($s['heading']) ?></span>
            <span class="mon-meta">
                <span class="mon-stat">Total Available Slots <strong><?= (int)$s['slots'] ?></strong></span>
                <span class="mon-stat">Submitted Applications <strong><?= (int)$s['total_apps'] ?></strong></span>
            </span>
        </span>
        <span class="mon-badges">
            <?php if ($s['to_review']): ?><span class="badge vs-review"><?= (int)$s['to_review'] ?> to review</span><?php endif; ?>
            <?php if ($s['waiting']): ?><span class="badge vs-waiting"><?= (int)$s['waiting'] ?> waiting on student</span><?php endif; ?>
        </span>
        <span class="mon-go"><i class="bi bi-chevron-right"></i></span>
    </a>
    <?php endforeach; ?>
</div>
<?php if ($pages > 1): ?>
<nav aria-label="Scholarships pagination" class="mt-4">
    <ul class="pagination justify-content-center mb-0">
        <?php for ($p = 1; $p <= $pages; $p++): ?>
            <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                <a class="page-link" href="<?= url('staff/monitoring/monitor.php?page=' . $p . ($selected ? '&category=' . urlencode($category) : '')) ?>"><?= $p ?></a>
            </li>
        <?php endfor; ?>
    </ul>
</nav>
<?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>