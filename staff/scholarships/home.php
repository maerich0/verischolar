<?php

require_once __DIR__ . '/../../config/config.php';
require_staff();

// Close / reopen a scholarship and manage categories
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'toggle') {
        $st = db()->prepare('SELECT * FROM scholarships WHERE id = ?');
        $st->execute([(int)($_POST['id'] ?? 0)]);
        if ($s = $st->fetch()) {
            if (scholarship_accepting($s)) {
                db()->prepare("UPDATE scholarships SET status = 'closed', reopened = 0 WHERE id = ?")->execute([$s['id']]);
                flash('success', 'Applications for "' . $s['title'] . '" are now closed.');
            } else {
                $reopened = $s['deadline'] < date('Y-m-d') ? 1 : 0;   // explicit reopen after the deadline
                db()->prepare("UPDATE scholarships SET status = 'open', reopened = ? WHERE id = ?")->execute([$reopened, $s['id']]);
                flash('success', 'Applications for "' . $s['title'] . '" are open again.');
            }
        }
    } elseif ($action === 'banner') {
        // Replace the wide (landscape) banner photo of a provider
        $provider = trim((string)($_POST['provider'] ?? ''));
        $gid = 'g' . substr(md5(mb_strtolower($provider !== '' ? $provider : 'Other Scholarships')), 0, 8);
        $f = $_FILES['banner'] ?? null;
        $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $info = ($f && $f['error'] === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name'])) ? @getimagesize($f['tmp_name']) : false;
        if ($provider === '') {
            flash('danger', 'This group has no provider record, so its banner cannot be changed.');
        } elseif (!$f || $f['error'] !== UPLOAD_ERR_OK) {
            flash('danger', 'No image was uploaded (maximum file size may have been exceeded).');
        } elseif (!$info || !isset($types[$info['mime']])) {
            flash('danger', 'Please upload a JPG, PNG or WEBP image.');
        } elseif ($f['size'] > 5 * 1024 * 1024) {
            flash('danger', 'The image is too large. Maximum is 5 MB.');
        } else {
            $dir = __DIR__ . '/../../images/banners';
            if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
            $rel = 'images/banners/banner_' . substr(md5(mb_strtolower($provider)), 0, 10) . '_' . time() . '.' . $types[$info['mime']];
            if (!move_uploaded_file($f['tmp_name'], __DIR__ . '/../../' . $rel)) {
                flash('danger', 'Could not save the image. Check that the images/banners folder is writable.');
            } else {
                $pdo = db();
                $old = $pdo->prepare('SELECT banner_image FROM providers WHERE lower(trim(name)) = lower(?)');
                $old->execute([$provider]);
                $oldPath = (string)($old->fetchColumn() ?: '');
                $up = $pdo->prepare('UPDATE providers SET banner_image = ? WHERE lower(trim(name)) = lower(?)');
                $up->execute([$rel, $provider]);
                if ($up->rowCount() > 0) {
                    if (str_starts_with($oldPath, 'images/banners/')) { @unlink(__DIR__ . '/../../' . $oldPath); }
                    flash('success', 'Banner for "' . $provider . '" was updated.');
                } else {
                    @unlink(__DIR__ . '/../../' . $rel);
                    flash('danger', 'Provider "' . $provider . '" was not found in the providers table.');
                }
            }
        }
        redirect('staff/scholarships/home.php#' . $gid);
    } elseif ($action === 'delete_provider_category') {
        if (!is_staff_admin()) {
            flash('danger', 'Only administrators can delete scholarship categories.');
            redirect('staff/scholarships/home.php');
        }
        $providerId = (int)($_POST['provider_id'] ?? 0);
        $providerQ = db()->prepare('SELECT id, name, cover_image, banner_image FROM providers WHERE id=?');
        $providerQ->execute([$providerId]);
        $providerToDelete = $providerQ->fetch();
        if (!$providerToDelete) {
            flash('danger', 'Provider was not found.');
        } else {
            try {
                $pdo = db();
                $pdo->beginTransaction();
                // Keep the project's existing database procedure and its safety rule:
                // delete this provider's scholarships only when none has applications.
                $pathsQ = $pdo->prepare('SELECT cover_image FROM scholarships WHERE provider = ? AND cover_image IS NOT NULL');
                $pathsQ->execute([$providerToDelete['name']]);
                $imagePaths = $pathsQ->fetchAll(PDO::FETCH_COLUMN);
                $call = $pdo->prepare('CALL sp_delete_provider(?, NULL, NULL)');
                $call->execute([$providerToDelete['name']]);
                $call->closeCursor();
                $pdo->commit();

                foreach (array_merge($imagePaths, [$providerToDelete['cover_image'], $providerToDelete['banner_image']]) as $imagePath) {
                    $imagePath = (string)$imagePath;
                    if ($imagePath !== '' && (str_starts_with($imagePath, 'images/providers/') || str_starts_with($imagePath, 'images/banners/') || str_starts_with($imagePath, 'images/covers/'))) {
                        @unlink(__DIR__ . '/../../' . $imagePath);
                    }
                }
                flash('success', 'Provider and its scholarships were deleted.');
            } catch (Throwable $ex) {
                if (db()->inTransaction()) { db()->rollBack(); }
                error_log('VeriScholar provider deletion failed: ' . $ex->getMessage());
                $detail = stripos($ex->getMessage(), 'already have') !== false
                    ? 'This provider cannot be deleted because one or more of its scholarships already have applications.'
                    : 'Could not delete this provider. Make sure the provider deletion procedure is installed, then try again.';
                flash('danger', $detail);
            }
        }
    } elseif ($action === 'edit_provider_category') {
        $providerId = (int)($_POST['provider_id'] ?? 0);
        $newName = trim((string)($_POST['name'] ?? ''));
        $oldQ = db()->prepare('SELECT name, cover_image FROM providers WHERE id=?');
        $oldQ->execute([$providerId]);
        $oldProvider = $oldQ->fetch();
        if (!$oldProvider || $newName === '' || mb_strlen($newName) > 150) {
            flash('danger', 'Enter a valid scholarship category name.');
        } else {
            $coverPath = (string)($oldProvider['cover_image'] ?? '');
            $file = $_FILES['cover_image'] ?? null;
            if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $types = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
                $info = ($file['error'] === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name'])) ? @getimagesize($file['tmp_name']) : false;
                if (!$info || !isset($types[$info['mime']]) || $file['size'] > 5*1024*1024) {
                    flash('danger', 'Upload a JPG, PNG, or WEBP image up to 5 MB.');
                    redirect('staff/scholarships/home.php');
                }
                $dir = __DIR__ . '/../../images/providers';
                if (!is_dir($dir)) { @mkdir($dir,0775,true); }
                $coverPath = 'images/providers/provider_' . $providerId . '_' . time() . '.' . $types[$info['mime']];
                if (!move_uploaded_file($file['tmp_name'], __DIR__ . '/../../' . $coverPath)) {
                    flash('danger', 'Could not save the category image.');
                    redirect('staff/scholarships/home.php');
                }
            }
            try {
                $pdo = db();
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE providers SET name=?, cover_image=? WHERE id=?')->execute([$newName,$coverPath,$providerId]);
                $pdo->prepare('UPDATE scholarships SET provider=? WHERE provider_id=?')->execute([$newName,$providerId]);
                $pdo->commit();
                flash('success', 'Scholarship category updated.');
            } catch (Throwable $ex) {
                if (db()->inTransaction()) { db()->rollBack(); }
                error_log('VeriScholar category update failed: '.$ex->getMessage());
                flash('danger', 'Could not update the scholarship category.');
            }
        }

    }
    redirect('staff/scholarships/home.php');
}

$pdo = db();
$scholarships = $pdo->query('SELECT * FROM scholarships ORDER BY created_at DESC, id DESC')->fetchAll();
$reqsBy = requirements_by_scholarship();
$categoryRows = $pdo->query('SELECT id,name,cover_image FROM providers ORDER BY name')->fetchAll();

$statRow = $pdo->query('SELECT * FROM fn_get_scholarship_stats()')->fetch() ?: [];
$stats = [
    'open'   => (int)($statRow['open_count'] ?? 0),
    'apps'   => (int)($statRow['total_apps'] ?? 0),
    'review' => (int)($statRow['awaiting_review'] ?? 0),
    'action' => (int)($statRow['waiting_students'] ?? 0),
];
$payload = [];
foreach ($scholarships as $s) {
    $payload[(int)$s['id']] = scholarship_payload($s, $reqsBy[(int)$s['id']] ?? []);
}
$vs = ['mode' => 'staff', 'scholarships' => $payload];
$extraScripts = '<script>window.VS = '
    . json_encode($vs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)
    . ';</script>';

$mode = 'staff';
$pageTitle = 'Home';
$area = 'staff';
$nav  = 'home';
require __DIR__ . '/../../includes/layout/header.php';
?>
<style>
@import url('https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700&display=swap');
/* Title: kapareho ng student side */
.vs-heading { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:1rem;
  margin-bottom:1.5rem; padding:.5rem 0 1.25rem; border-bottom:1px solid #ddd8cf; }
.vs-heading h1 { margin:0 0 .35rem; padding:0; border:0; font-family:"Playfair Display", Georgia, serif;
  font-size:clamp(1.75rem, 3vw, 2.25rem); font-weight:700; line-height:1.15; color:#5c1414; }
.vs-heading p { margin:0; font-size:1rem; line-height:1.6; color:#5f5a55; }

/* Add Scholarship: kapareho ng "Back to My Applications" */
.vs-add-btn { display:inline-flex; align-items:center; gap:.5rem; min-height:40px; padding:.45rem 1rem; background:#fff;
  border:1px solid #7A1313; border-radius:8px; color:#7A1313; font-weight:600; font-size:.92rem; text-decoration:none; }
.vs-add-btn:hover, .vs-add-btn:focus-visible, .vs-add-btn:active { background:#7A1313; color:#fff; }

/* Edit icon sa tabi ng Scholarship Categories */
.cat-head { display:flex; justify-content:space-between; align-items:center; gap:.5rem; margin-bottom:.6rem; }
.cat-head > :first-child { margin:0 !important; padding-top:0 !important; padding-bottom:0 !important; line-height:22px !important; }
.cat-head .cat-edit-btn { flex:0 0 22px; width:22px; height:22px; min-height:0; margin:0; padding:0; display:inline-flex; align-items:center;
  justify-content:center; background:transparent; border:0; border-radius:5px; color:#7A1313; font-size:.85rem; line-height:1; cursor:pointer; }
.cat-head .cat-edit-btn i { display:block; line-height:1; }
.cat-head .cat-edit-btn:hover, .cat-head .cat-edit-btn:focus-visible, .cat-head .cat-edit-btn:active { background:#7A1313; color:#fff; }
</style>
<div class="vs-heading">
    <div>
        <h1>Scholarships</h1>
        <p>Welcome, <?= e($_SESSION['staff_name'] ?? 'OSAS Staff') ?>.</p>
    </div>
    <a class="vs-add-btn" href="<?= url('staff/scholarships/scholarship_form.php') ?>"><i class="bi bi-plus-lg"></i> Add Scholarship</a>
</div>

<style>
/* Stat cards: puti lahat; ang guhit sa itaas ang nagsasabi kung alin ang kailangang pansinin */
.stat-card, .stat-card.gold { background:#fff; border-color:#E6E0D3; border-top:3px solid #7A1313; }
.stat-card.gold { border-top-color:#E0A030; }
.stat-card .num { color:#6B1A1A; }
/* Numero: pantay ang taas, kapareho ng font ng ibang text */
.stat-card .num { font-family:"Segoe UI", system-ui, -apple-system, Roboto, Arial, sans-serif !important;
  font-variant-numeric:lining-nums tabular-nums; font-weight:600; color:#6B1A1A; }
</style>
<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3"><div class="stat-card"><div class="num"><?= $stats['open'] ?></div><div class="text-muted small">Open Scholarships</div></div></div>
    <div class="col-6 col-lg-3"><div class="stat-card"><div class="num"><?= $stats['apps'] ?></div><div class="text-muted small">Total Applications</div></div></div>
    <div class="col-6 col-lg-3"><div class="stat-card gold"><div class="num"><?= $stats['review'] ?></div><div class="text-muted small">Awaiting Review</div></div></div>
    <div class="col-6 col-lg-3"><div class="stat-card gold"><div class="num"><?= $stats['action'] ?></div><div class="text-muted small">Waiting on Students</div></div></div>
</div>

<?php require __DIR__ . '/../../includes/scholarships/grid.php'; ?>
<div class="category-editor-backdrop" id="categoryEditor" hidden onclick="if(event.target===this) closeCategoryEditor()">
    <section class="category-editor-dialog" role="dialog" aria-modal="true" aria-labelledby="categoryEditorTitle">
        <div class="d-flex align-items-center justify-content-between gap-3 mb-3">
            <h2 class="h5 page-title mb-0" id="categoryEditorTitle">Edit Scholarship Categories</h2>
            <button type="button" class="btn-close" aria-label="Close" onclick="closeCategoryEditor()"></button>
        </div>
        <?php foreach ($categoryRows as $cat): ?>
        <form method="post" enctype="multipart/form-data" class="row g-2 align-items-end border-bottom pb-3 mb-3 cat-row">
            <?= csrf_field() ?>
            <input type="hidden" name="provider_id" value="<?= (int)$cat['id'] ?>">
            <div class="col-md-5"><label class="form-label">Category Name</label><input class="form-control form-control-sm" name="name" required maxlength="150" value="<?= e($cat['name']) ?>"></div>
            <div class="col-md-4"><label class="form-label">Category Image</label><input class="form-control form-control-sm" type="file" name="cover_image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"></div>
            <div class="col-md-3 d-flex gap-2 justify-content-end">
                <button class="btn btn-sm btn-outline-pup" name="action" value="edit_provider_category"><i class="bi bi-save"></i> Save</button>
                <?php if (is_staff_admin()): ?>
                <button class="btn btn-sm btn-outline-danger" type="submit" name="action" value="delete_provider_category"
                        formnovalidate data-confirm="Delete provider ‘<?= e($cat['name']) ?>’ and its scholarships? This is allowed only when none of those scholarships has student applications.">
                    <i class="bi bi-trash"></i> Delete
                </button>
                <?php endif; ?>
            </div>
            <?php if (!empty($cat['cover_image'])): ?><div class="col-12"><small class="text-muted">Current image: <?= e(basename($cat['cover_image'])) ?></small></div><?php endif; ?>
        </form>
        <?php endforeach; ?>
        <div class="d-flex justify-content-end pt-2"><button type="button" class="btn btn-sm btn-outline-pup px-3" onclick="closeCategoryEditor(); document.querySelector('.gt-label')?.scrollIntoView({behavior:'smooth',block:'center'});"><i class="bi bi-check2"></i> Done</button></div>
    </section>
</div>
<style>
.category-editor-backdrop { position:fixed; inset:0; z-index:2050; display:flex; align-items:center; justify-content:center; padding:1rem; background:rgba(20,12,12,.58); }
.category-editor-dialog #categoryEditorTitle { font-size:1.1rem; padding:0; border:0; }
.category-editor-dialog .btn-close { font-size:.75rem; }
.category-editor-dialog .form-label { margin-bottom:.25rem; font-size:.78rem; font-weight:600; }
.category-editor-dialog .cat-row input.form-control { height:34px; min-height:34px; font-size:.82rem; }
.category-editor-dialog .btn { display:inline-flex; align-items:center; justify-content:center; gap:.35rem; height:34px; min-height:34px; padding:0 .75rem; font-size:.8rem; white-space:nowrap; }
.category-editor-dialog small { font-size:.75rem; }
/* Kulay ng edit window */
.category-editor-dialog { background:#FAF6EF !important; }
.category-editor-dialog > div:first-child { margin:-1.25rem -1.5rem 1.1rem !important; padding:.9rem 1.5rem;
  background:#7A1F1F; border-bottom:3px solid #C9A24B; }
.category-editor-dialog #categoryEditorTitle { margin:0; color:#fff !important; font-family:"Playfair Display", Georgia, serif; }
.category-editor-dialog .btn-close { filter:invert(1) grayscale(1) brightness(2); opacity:.85; }
.category-editor-dialog .cat-row { border-bottom-color:#E4DACA !important; }
.category-editor-dialog .form-label { color:#5C1414; }
.category-editor-dialog input.form-control { background:#fff; border-color:#DDD3C0; }
.category-editor-dialog input.form-control:focus { border-color:#C9A24B; box-shadow:0 0 0 .2rem rgba(201,162,75,.25); }
.category-editor-dialog .btn[value="edit_provider_category"] { background:#7A1313 !important; border:1px solid #7A1313 !important; color:#fff !important; }
.category-editor-dialog .btn[value="edit_provider_category"]:hover { background:#5E0E0E !important; }
.category-editor-dialog .btn[value="delete_provider_category"]:not(:hover) { background:#fff; }
.category-editor-backdrop[hidden] { display:none !important; }
.category-editor-dialog { width:min(760px,96vw); max-height:85vh; overflow:auto; background:#fff; border-radius:14px; padding:1.25rem 1.5rem; box-shadow:0 20px 55px rgba(0,0,0,.3); }
</style>
<script>
function openCategoryEditor(){const el=document.getElementById('categoryEditor');if(el){el.hidden=false;document.body.style.overflow='hidden';}}
function closeCategoryEditor(){const el=document.getElementById('categoryEditor');if(el){el.hidden=true;document.body.style.overflow='';}}
document.addEventListener('keydown',function(e){if(e.key==='Escape')closeCategoryEditor();});

// Ilipat ang "Edit Scholarship Categories" sa itaas bilang icon
(function(){
    function find(selector, text){
        return Array.from(document.querySelectorAll(selector)).filter(function(el){
            return !el.closest('#categoryEditor') && el.textContent.trim().toLowerCase() === text;
        }).pop();
    }
    function move(){
        const btn = find('button, a', 'edit scholarship categories');
        const title = find('body *', 'scholarship categories');
        if (!btn || !title) return false;
        const oldParent = btn.parentElement;
        const head = document.createElement('div');
        head.className = 'cat-head';
        title.before(head);
        head.append(title, btn);
        Array.from(btn.classList).forEach(function(c){ if (/^(btn|w-100|m[tb]-)/.test(c)) btn.classList.remove(c); });
        btn.classList.add('cat-edit-btn');
        btn.title = 'Edit Scholarship Categories';
        btn.setAttribute('aria-label', btn.title);
        btn.innerHTML = '<i class="bi bi-pencil-square" aria-hidden="true"></i>';
        if (oldParent && !oldParent.children.length && !oldParent.textContent.trim()) oldParent.remove();
        return true;
    }
    function start(){
        if (move()) return;
        const watcher = new MutationObserver(function(){ if (move()) watcher.disconnect(); });
        watcher.observe(document.body, { childList:true, subtree:true });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
</script>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>