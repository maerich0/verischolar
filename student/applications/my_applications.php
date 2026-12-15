<?php
require_once __DIR__ . '/../../config/config.php';
$me  = require_student();
$sid = (int)$me['id'];

$st = db()->prepare('SELECT * FROM fn_get_student_applications(?)');
$st->execute([$sid]);
$apps = $st->fetchAll();

$pageTitle = 'My Applications';
$area = 'student';
$nav  = 'applications';
require __DIR__ . '/../../includes/layout/header.php';
?>
<style>
@import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&family=Playfair+Display:wght@700&display=swap');
.vs-title { margin:0; padding:0 0 .75rem; font-family:"Playfair Display", Georgia, serif !important; font-size:2rem; font-weight:700; line-height:1.25; color:#5c1414; border:0; border-bottom:1px solid #ddd8cf; }
.apps-bar { display:flex; flex-wrap:wrap; gap:1.5rem; border-bottom:1px solid #E0D9C9; margin-bottom:1.25rem; }
.apps-tab { background:none; border:0; border-bottom:3px solid transparent; padding:.5rem 0; margin-bottom:-1px; font-size:.9rem; color:#5B5547; }
.apps-tab span { margin-left:.35rem; font-size:.75rem; color:#8A857A; }
.apps-tab.active { color:#6B1A1A; font-weight:700; border-bottom-color:#E0A030; }
.apps-list { background:#fff; border:1px solid #E6E0D3; border-radius:12px; overflow:hidden; box-shadow:0 6px 20px rgba(74,20,20,.06); }
.app-row { display:grid; grid-template-columns:minmax(0,1fr) auto 24px; gap:1.25rem; align-items:center; padding:1.05rem 1.5rem; text-decoration:none; color:inherit; border-left:4px solid transparent; }
.app-row + .app-row { border-top:1px solid #EFEADD; }
.app-row:hover, .app-row:focus-visible { background:#FBF8F1; border-left-color:#E0A030; color:inherit; }
.app-row[hidden] { display:none; }
.app-title { display:block; font-family:"Inter","Segoe UI",Arial,sans-serif; font-weight:600; font-size:1.02rem; color:#6B1A1A; }
.app-meta { display:block; margin-top:.15rem; font-size:.8rem; color:#77715F; }
.app-meta b { color:#9E1F1A; font-weight:600; }
.app-status { display:flex; align-items:center; gap:.5rem; font-size:.82rem; font-weight:600; white-space:nowrap; }
.app-status::before { content:""; width:8px; height:8px; border-radius:50%; background:currentColor; }
.s-submitted { color:#5B5547; } .s-review { color:#8A5A00; } .s-done { color:#256B3E; } .s-fix { color:#9E1F1A; }
.app-go { color:#B9B29F; text-align:right; }
.app-row:hover .app-go { color:#7A1313; }
.apps-foot { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:.5rem; margin-top:1rem; font-size:.82rem; color:#5B5547; }
.apps-foot button { background:#fff; border:1px solid #D8D1BF; border-radius:6px; padding:.3rem .8rem; margin-left:.35rem; color:#7A1313; }
.apps-foot button:disabled { color:#B9B29F; }
@media (max-width:575.98px) { .app-row { grid-template-columns:1fr; gap:.4rem; padding:.9rem 1rem; } .app-go { display:none; } }
</style>
<h1 class="vs-title mb-3">My Applications</h1>

<?php if (!$apps): ?>
    <div class="panel text-center text-muted py-5">
        You haven't applied for any scholarship yet.
        <div class="mt-3"><a class="btn btn-pup" href="<?= url('student/applications/home.php') ?>">Browse Scholarships</a></div>
    </div>
<?php else: ?>
<?php
    // Group applications by action needed: fix = needs correction, review = pending, done = verified/forwarded
    $rows = [];
    $count = ['all' => count($apps), 'fix' => 0, 'review' => 0, 'done' => 0];
    foreach ($apps as $a) {
        $fix = (int)$a['needs_fix'] > 0;
        $done = in_array($a['status'], ['Requirements Verified', 'Forwarded to Providers'], true);
        $group = $fix ? 'fix' : ($done ? 'done' : 'review');
        $count[$group]++;
        $color = $fix ? 's-fix' : ($done ? 's-done' : ($a['status'] === 'Submitted' ? 's-submitted' : 's-review'));
        $rows[] = $a + ['group' => $group, 'color' => $color, 'label' => $fix ? 'Needs Correction' : $a['status']];
    }
    usort($rows, static fn($x, $y) => ($y['group'] === 'fix') <=> ($x['group'] === 'fix'));   // unahin ang may aayusin
?>
<div class="apps-bar" role="group" aria-label="Filter applications">
    <?php foreach (['all' => 'All', 'fix' => 'Action Needed', 'review' => 'In Review', 'done' => 'Completed'] as $k => $label): ?>
    <button type="button" class="apps-tab <?= $k === 'all' ? 'active' : '' ?>" data-filter="<?= $k ?>"><?= $label ?><span><?= $count[$k] ?></span></button>
    <?php endforeach; ?>
</div>
<div class="apps-list">
    <?php foreach ($rows as $a): ?>
    <a class="app-row" data-group="<?= $a['group'] ?>" href="<?= url('student/applications/application.php?id=' . (int)$a['id']) ?>">
        <span>
            <span class="app-title"><?= e($a['title']) ?></span>
            <span class="app-meta">Submitted <?= fmt_date($a['submitted_at'], 'M d, Y') ?><?php if ($a['group'] === 'fix'): ?> · <b><?= (int)$a['needs_fix'] ?> document(s) to correct</b><?php endif; ?></span>
        </span>
        <span class="app-status <?= $a['color'] ?>"><?= e($a['label']) ?></span>
        <span class="app-go"><i class="bi bi-chevron-right"></i></span>
    </a>
    <?php endforeach; ?>
    <div class="text-center text-muted py-4" id="appsEmpty" hidden>No applications here.</div>
</div>
<div class="apps-foot">
    <span id="appsInfo"></span>
    <span id="appsNav"><button type="button" id="appsPrev">Previous</button><button type="button" id="appsNext">Next</button></span>
</div>
<script>
(function () {
    var rows = Array.from(document.querySelectorAll('.app-row'));
    var tabs = Array.from(document.querySelectorAll('.apps-tab'));
    var perPage = 10, page = 1, filter = 'all';
    function draw() {
        var list = rows.filter(function (r) { return filter === 'all' || r.dataset.group === filter; });
        var pages = Math.max(1, Math.ceil(list.length / perPage));
        page = Math.min(page, pages);
        var start = (page - 1) * perPage;
        rows.forEach(function (r) { r.hidden = true; });
        list.slice(start, start + perPage).forEach(function (r) { r.hidden = false; });
        document.getElementById('appsEmpty').hidden = list.length > 0;
        document.getElementById('appsInfo').textContent = list.length ? 'Showing ' + (start + 1) + '–' + Math.min(start + perPage, list.length) + ' of ' + list.length : '';
        document.getElementById('appsNav').hidden = pages < 2;
        document.getElementById('appsPrev').disabled = page === 1;
        document.getElementById('appsNext').disabled = page === pages;
    }
    tabs.forEach(function (t) {
        t.addEventListener('click', function () {
            tabs.forEach(function (x) { x.classList.toggle('active', x === t); });
            filter = t.dataset.filter; page = 1; draw();
        });
    });
    document.getElementById('appsPrev').addEventListener('click', function () { page--; draw(); });
    document.getElementById('appsNext').addEventListener('click', function () { page++; draw(); });
    draw();
})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>