<?php
/**
 * OSAS Staff: add / edit a scholarship.
 *   staff/scholarship_form.php        -> add
 *   staff/scholarship_form.php?id=3   -> edit
 * The requirement rows use the builder in assets/js/app.js (#req-list, #req-template, #req-add).
 * Requirements that students already submitted documents for are never deleted; removed rows are
 * switched off (is_active = 0) so old applications keep their data.
 */
require_once __DIR__ . '/../config/config.php';
require_staff();

const COVER_DIR_REL = 'images/covers/';
const COVER_MAX     = 3 * 1024 * 1024;   // 3 MB
const COVER_POS     = [
    '50% 50%' => 'Center',
    '50% 0%'  => 'Top',
    '50% 100%' => 'Bottom',
    '0% 50%'  => 'Left',
    '100% 50%' => 'Right',
];

$id     = (int)($_GET['id'] ?? 0);
$sch    = null;
$errors = [];

if ($id > 0) {
    $st = db()->prepare('SELECT * FROM scholarships WHERE id = ?');
    $st->execute([$id]);
    $sch = $st->fetch();
    if (!$sch) {
        flash('danger', 'Scholarship not found.');
        redirect('staff/home.php');
    }
}
$isEdit = $sch !== null;

/* Values shown in the form */
$form = [
    'title'          => $sch['title']          ?? '',
    'provider'       => $sch['provider']       ?? '',
    'description'    => $sch['description']    ?? '',
    'slots'          => $sch['slots']          ?? 1,
    'deadline'       => $sch['deadline']       ?? '',
    'applicant_type' => $sch['applicant_type'] ?? 'New',
    'notes'          => $sch['notes']          ?? '',
    'cover_pos'      => $sch['cover_pos']      ?? '50% 50%',
];
$reqRows = $isEdit ? (requirements_by_scholarship($id)[$id] ?? []) : [];
$reqRows = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'file_type' => $r['file_type']], $reqRows);

/* ---------- Save ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    foreach (['title', 'provider', 'description', 'deadline', 'notes'] as $k) {
        $form[$k] = trim((string)($_POST[$k] ?? ''));
    }
    $form['slots']          = (string)($_POST['slots'] ?? '');
    $form['applicant_type'] = (string)($_POST['applicant_type'] ?? '');
    $form['cover_pos']      = (string)($_POST['cover_pos'] ?? '50% 50%');
    if (!isset(COVER_POS[$form['cover_pos']])) { $form['cover_pos'] = '50% 50%'; }

    // Requirement rows exactly as submitted (order = sort order)
    $reqRows = [];
    $ids   = (array)($_POST['req_id']   ?? []);
    $names = (array)($_POST['req_name'] ?? []);
    $types = (array)($_POST['req_type'] ?? []);
    foreach ($names as $i => $name) {
        $name = trim((string)$name);
        if ($name === '') { continue; }
        $reqRows[] = [
            'id'        => (int)($ids[$i] ?? 0),
            'name'      => mb_substr($name, 0, 150),
            'file_type' => (string)($types[$i] ?? 'pdf'),
        ];
    }

    /* Validation */
    if ($form['title'] === '' || mb_strlen($form['title']) > 150)        { $errors[] = 'Please enter the scholarship title (up to 150 characters).'; }
    if ($form['provider'] === '')                                        { $errors[] = 'Please select a scholarship category (or add a new one with the + button).'; }
    elseif (mb_strlen($form['provider']) > 150)                          { $errors[] = 'Category name is too long (150 characters max).'; }
    if (mb_strlen($form['description']) > 5000)                          { $errors[] = 'Description is too long.'; }
    if (mb_strlen($form['notes']) > 5000)                                { $errors[] = 'Additional notes are too long.'; }
    if (!ctype_digit($form['slots']) || (int)$form['slots'] < 1 || (int)$form['slots'] > 100000) { $errors[] = 'Available slots must be a whole number of at least 1.'; }
    $dt = DateTime::createFromFormat('Y-m-d', $form['deadline']);
    if (!$dt || $dt->format('Y-m-d') !== $form['deadline'])              { $errors[] = 'Please choose a valid application deadline.'; }
    if (!isset(APPLICANT_TYPES[$form['applicant_type']]))                { $errors[] = 'Please choose who the scholarship is open to.'; }
    if (!$reqRows)                                                       { $errors[] = 'Add at least one requirement.'; }
    foreach ($reqRows as $r) {
        if (!isset(FILE_TYPES[$r['file_type']])) { $errors[] = 'Choose a valid file format for "' . $r['name'] . '".'; }
    }

    /* Cover image (optional) */
    $newCover    = null;                                   // relative path of an uploaded file
    $oldCover    = (string)($sch['cover_image'] ?? '');
    $removeCover = !empty($_POST['remove_cover']);
    $file        = $_FILES['cover'] ?? null;
    if (!$errors && $file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'The cover image could not be uploaded. Please try again.';
        } elseif ($file['size'] > COVER_MAX) {
            $errors[] = 'The cover image must be 3 MB or smaller.';
        } else {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            $exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            if (!isset($exts[$mime])) {
                $errors[] = 'The cover image must be a JPG, PNG or WEBP file.';
            } else {
                $dir = __DIR__ . '/../' . COVER_DIR_REL;
                if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
                    $errors[] = 'Could not create the covers folder (images/covers).';
                } else {
                    $fname = 'cover_' . bin2hex(random_bytes(8)) . '.' . $exts[$mime];
                    if (move_uploaded_file($file['tmp_name'], $dir . $fname)) {
                        $newCover = COVER_DIR_REL . $fname;
                    } else {
                        $errors[] = 'Could not save the cover image.';
                    }
                }
            }
        }
    }

    /* Database */
    if (!$errors) {
        $pdo = db();
        try {
            $pdo->beginTransaction();

            $cover = $oldCover;
            if ($newCover !== null) { $cover = $newCover; }
            elseif ($removeCover)   { $cover = ''; }
            $coverVal = $cover !== '' ? $cover : null;

            if ($isEdit) {
                $pdo->prepare(
                    'UPDATE scholarships SET title=?, provider=?, description=?, slots=?, deadline=?, applicant_type=?, notes=?, cover_image=?, cover_pos=? WHERE id=?'
                )->execute([
                    $form['title'], $form['provider'] ?: null, $form['description'] ?: null, (int)$form['slots'], $form['deadline'],
                    $form['applicant_type'], $form['notes'] ?: null, $coverVal, $form['cover_pos'], $id,
                ]);
                $sid = $id;
            } else {
                $insSch = $pdo->prepare(
                    "INSERT INTO scholarships (title, provider, description, slots, deadline, applicant_type, notes, cover_image, cover_pos, status, reopened, created_at)
                     VALUES (?,?,?,?,?,?,?,?,?, 'open', 0, NOW()) RETURNING id"
                );
                $insSch->execute([
                    $form['title'], $form['provider'] ?: null, $form['description'] ?: null, (int)$form['slots'], $form['deadline'],
                    $form['applicant_type'], $form['notes'] ?: null, $coverVal, $form['cover_pos'],
                ]);
                $sid = (int)$insSch->fetchColumn();
            }

            /* Requirements: update kept rows, insert new rows, switch off removed rows */
            $own = $pdo->prepare('SELECT id FROM scholarship_requirements WHERE scholarship_id = ? AND is_active = 1');
            $own->execute([$sid]);
            $activeIds = array_map('intval', $own->fetchAll(PDO::FETCH_COLUMN));

            $upd = $pdo->prepare('UPDATE scholarship_requirements SET name=?, file_type=?, sort_order=? WHERE id=? AND scholarship_id=?');
            $ins = $pdo->prepare('INSERT INTO scholarship_requirements (scholarship_id, name, file_type, sort_order, is_active) VALUES (?,?,?,?,1)');
            $keep = [];
            foreach ($reqRows as $i => $r) {
                if ($r['id'] > 0 && in_array($r['id'], $activeIds, true)) {
                    $upd->execute([$r['name'], $r['file_type'], $i + 1, $r['id'], $sid]);
                    $keep[] = $r['id'];
                } else {
                    $ins->execute([$sid, $r['name'], $r['file_type'], $i + 1]);
                }
            }
            $drop = array_diff($activeIds, $keep);
            if ($drop) {
                $in = implode(',', array_fill(0, count($drop), '?'));
                $pdo->prepare("UPDATE scholarship_requirements SET is_active = 0 WHERE scholarship_id = ? AND id IN ($in)")
                    ->execute([$sid, ...array_values($drop)]);
            }

            $pdo->commit();

            // Remove the replaced / removed cover file only after the save succeeded
            if ($oldCover !== '' && $oldCover !== $cover && str_starts_with($oldCover, COVER_DIR_REL)) {
                @unlink(__DIR__ . '/../' . $oldCover);
            }
            flash('success', $isEdit ? 'Scholarship updated.' : 'Scholarship added.');
            redirect('staff/home.php');
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($newCover !== null) { @unlink(__DIR__ . '/../' . $newCover); }
            $errors[] = 'Could not save the scholarship. Please try again.';
        }
    } elseif ($newCover !== null) {
        @unlink(__DIR__ . '/../' . $newCover);
    }
}

$currentCover = (string)($sch['cover_image'] ?? '');

$pageTitle = $isEdit ? 'Edit Scholarship' : 'Add Scholarship';
$area = 'staff';
$nav  = 'home';
require __DIR__ . '/../includes/header.php';

/** One requirement row (also used for the JS template). */
function req_row_html(array $r = []): string
{
    $name = e($r['name'] ?? '');
    $type = $r['file_type'] ?? 'pdf';
    $html  = '<div class="req-row">';
    $html .= '<span class="req-handle" title="Drag to reorder" aria-label="Drag to reorder"><i class="bi bi-grip-vertical"></i></span>';
    $html .= '<span class="req-num">1</span>';
    $html .= '<input type="hidden" name="req_id[]" value="' . (int)($r['id'] ?? 0) . '">';
    $html .= '<input type="text" class="form-control" name="req_name[]" maxlength="150" placeholder="Requirement (e.g. Certificate of Registration)" value="' . $name . '">';
    $html .= '<select class="form-select req-type" name="req_type[]" aria-label="File format">';
    foreach (FILE_TYPES as $k => $ft) {
        $html .= '<option value="' . e($k) . '"' . ($k === $type ? ' selected' : '') . '>' . e($ft['label']) . '</option>';
    }
    $html .= '</select>';
    $html .= '<span class="req-actions">'
          . '<button type="button" class="btn btn-sm btn-outline-danger" data-act="remove" title="Remove" aria-label="Remove"><i class="bi bi-trash"></i></button>'
          . '</span></div>';
    return $html;
}

$providers = db()->query("SELECT DISTINCT provider FROM scholarships WHERE provider IS NOT NULL AND provider <> '' ORDER BY provider")->fetchAll(PDO::FETCH_COLUMN);
if ($form['provider'] !== '' && !in_array($form['provider'], $providers, true)) { $providers[] = $form['provider']; }
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= url('staff/home.php') ?>">Home</a></li>
        <li class="breadcrumb-item active"><?= $isEdit ? 'Edit Scholarship' : 'Add Scholarship' ?></li>
    </ol>
</nav>

<div class="panel">
    <h1 class="h4 page-title mb-3"><?= $isEdit ? 'Edit Scholarship' : 'Add Scholarship' ?></h1>

    <?php if ($errors): ?>
        <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data" novalidate>
        <?= csrf_field() ?>

        <h2 class="h6 fw-bold text-uppercase text-muted">Scholarship Details</h2>
        <div class="row g-3 mb-4">
            <div class="col-md-6">
                <label class="form-label" for="title">Title</label>
                <input class="form-control" id="title" name="title" required maxlength="150" value="<?= e($form['title']) ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="provider">Select Scholarship Category</label>
                <div class="input-group">
                    <select class="form-select" id="provider" name="provider" required>
                        <option value="">-- Select category --</option>
                        <?php foreach ($providers as $p): ?>
                            <option value="<?= e($p) ?>" <?= $form['provider'] === $p ? 'selected' : '' ?>><?= e($p) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" class="btn btn-outline-pup" id="cat-add" title="Add a new category" aria-label="Add a new category"><i class="bi bi-plus-lg"></i></button>
                </div>
                <div class="form-text">No fitting category yet? Click + to add one.</div>
            </div>
            <div class="col-12">
                <label class="form-label" for="description">Description / Benefits</label>
                <textarea class="form-control" id="description" name="description" rows="4" maxlength="5000"><?= e($form['description']) ?></textarea>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="slots">Available Slots</label>
                <input class="form-control" type="number" id="slots" name="slots" min="1" max="100000" required value="<?= e((string)$form['slots']) ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="deadline">Application Deadline</label>
                <input class="form-control" type="date" id="deadline" name="deadline" required value="<?= e($form['deadline']) ?>">
            </div>
            <div class="col-md-5">
                <label class="form-label" for="applicant_type">Open To</label>
                <select class="form-select" id="applicant_type" name="applicant_type" required>
                    <?php foreach (APPLICANT_TYPES as $k => $label): ?>
                        <option value="<?= e($k) ?>" <?= $form['applicant_type'] === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12">
                <label class="form-label" for="notes">Additional Notes</label>
                <textarea class="form-control" id="notes" name="notes" rows="3" maxlength="5000"><?= e($form['notes']) ?></textarea>
            </div>
        </div>

        <h2 class="h6 fw-bold text-uppercase text-muted">Cover Photo (optional)</h2>
        <div class="row g-3 mb-4 align-items-start">
            <?php if ($currentCover !== ''): ?>
            <div class="col-md-3">
                <img src="<?= e(url($currentCover)) ?>" alt="Current cover" class="img-fluid rounded border" style="object-fit:cover;width:100%;height:110px;object-position:<?= e($form['cover_pos']) ?>">
                <div class="form-check mt-2">
                    <input class="form-check-input" type="checkbox" id="remove_cover" name="remove_cover" value="1">
                    <label class="form-check-label small" for="remove_cover">Remove current photo</label>
                </div>
            </div>
            <?php endif; ?>
            <div class="col-md-9">
                <label class="form-label" for="cover"><?= $currentCover !== '' ? 'Replace photo' : 'Upload photo' ?></label>
                <input class="form-control" type="file" id="cover" name="cover" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                <div class="form-text">JPG, PNG or WEBP. If empty, the provider's photo is used.</div>

                <div id="cover-chosen" class="d-none mt-3 d-flex align-items-center gap-3">
                    <img id="cover-thumb" alt="Cropped cover" class="rounded border" style="width:180px;aspect-ratio:3/2;object-fit:cover">
                    <div>
                        <div class="small text-success mb-1"><i class="bi bi-check-circle"></i> Cropped and ready. It will be saved when you click Save.</div>
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="cover-adjust">Adjust again</button>
                    </div>
                </div>
            </div>
        </div>

        <h2 class="h6 fw-bold text-uppercase text-muted">Requirements</h2>
        <p class="small text-muted">Students upload one file per requirement, in the format you choose. Drag the handle (⋮⋮) to change the order.</p>
        <div id="req-list">
            <?php foreach ($reqRows as $r) { echo req_row_html($r); } ?>
        </div>
        <template id="req-template"><?= req_row_html() ?></template>
        <button type="button" class="btn btn-outline-pup btn-sm mt-1" id="req-add"><i class="bi bi-plus-lg"></i> Add requirement</button>
        <?php if ($isEdit): ?>
            <div class="form-text mt-2">Removing a requirement only hides it from new applications. Documents already submitted stay on file.</div>
        <?php endif; ?>

        <div class="d-flex gap-2 mt-4">
            <button class="btn btn-pup btn-lg px-5"><?= $isEdit ? 'SAVE CHANGES' : 'ADD SCHOLARSHIP' ?></button>
            <a class="btn btn-outline-secondary btn-lg" href="<?= url('staff/home.php') ?>">Cancel</a>
        </div>
    </form>
</div>
<!-- Cover photo cropper (floating popup) -->
<div class="modal fade" id="cropModal" tabindex="-1" aria-labelledby="crop-title" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header modal-pup">
                <h2 class="modal-title h5" id="crop-title">Adjust cover photo</h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="small text-muted mb-2">Drag the photo to position it and use the slider to zoom. Only the part inside the frame will be used.</div>
                <div id="crop-frame" style="position:relative;width:100%;aspect-ratio:3/2;overflow:hidden;background:#222;border:2px solid #7a1f1f;border-radius:6px;cursor:grab;touch-action:none;user-select:none">
                    <img id="crop-img" alt="" draggable="false" style="position:absolute;left:0;top:0;max-width:none;transform-origin:0 0;pointer-events:none">
                </div>
                <div class="d-flex align-items-center gap-2 mt-3">
                    <i class="bi bi-zoom-out"></i>
                    <input type="range" class="form-range" id="crop-zoom" min="1" max="3" step="0.01" value="1" aria-label="Zoom">
                    <i class="bi bi-zoom-in"></i>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-pup px-4" id="crop-apply">Apply</button>
            </div>
        </div>
    </div>
</div>
<script>
/* Cover photo cropper: fixed 3:2 frame, output always 1200x800 JPG */
document.addEventListener('DOMContentLoaded', function () {
    var OUT_W = 1200, OUT_H = 800;
    var input = document.getElementById('cover'), modalEl = document.getElementById('cropModal'),
        frame = document.getElementById('crop-frame'), img = document.getElementById('crop-img'),
        zoom = document.getElementById('crop-zoom'), applyBtn = document.getElementById('crop-apply'),
        chosen = document.getElementById('cover-chosen'), thumb = document.getElementById('cover-thumb'),
        adjust = document.getElementById('cover-adjust');
    if (!input || !modalEl || typeof bootstrap === 'undefined') { return; }
    var modal = new bootstrap.Modal(modalEl);

    var fw = 0, fh = 0, minScale = 1, scale = 1, x = 0, y = 0;
    var srcUrl = null, shown = false, applied = false, hasCropped = false, thumbUrl = null;

    function clamp() {
        x = Math.min(0, Math.max(fw - img.naturalWidth * scale, x));
        y = Math.min(0, Math.max(fh - img.naturalHeight * scale, y));
    }
    function render() { clamp(); img.style.transform = 'translate(' + x + 'px,' + y + 'px) scale(' + scale + ')'; }
    function setScale(next) {
        var cx = (fw / 2 - x) / scale, cy = (fh / 2 - y) / scale;
        scale = next; x = fw / 2 - cx * scale; y = fh / 2 - cy * scale; render();
    }
    function layout() {
        if (!shown || !img.naturalWidth) { return; }
        var r = frame.getBoundingClientRect();
        fw = r.width; fh = r.height;
        minScale = Math.max(fw / img.naturalWidth, fh / img.naturalHeight);   // always covers the whole frame
        scale = minScale; zoom.value = 1;
        x = (fw - img.naturalWidth * scale) / 2;
        y = (fh - img.naturalHeight * scale) / 2;
        render();
    }
    function openCrop() {
        applied = false;
        img.onload = layout;
        img.src = srcUrl;
        modal.show();
    }

    modalEl.addEventListener('shown.bs.modal', function () { shown = true; if (img.complete) { layout(); } });
    modalEl.addEventListener('hidden.bs.modal', function () {
        shown = false;
        if (!applied && !hasCropped) { input.value = ''; chosen.classList.add('d-none'); }   // cancelled the first time
    });

    input.addEventListener('change', function () {
        var f = input.files[0];
        hasCropped = false;
        chosen.classList.add('d-none');
        if (srcUrl) { URL.revokeObjectURL(srcUrl); srcUrl = null; }
        if (!f) { return; }
        if (!/^image\/(jpeg|png|webp)$/.test(f.type)) {
            alert('Please choose a JPG, PNG or WEBP image.'); input.value = ''; return;
        }
        srcUrl = URL.createObjectURL(f);
        openCrop();
    });
    adjust.addEventListener('click', function () { if (srcUrl) { openCrop(); } });

    zoom.addEventListener('input', function () { if (shown) { setScale(minScale * parseFloat(zoom.value)); } });

    var drag = null;
    frame.addEventListener('pointerdown', function (ev) {
        drag = { px: ev.clientX, py: ev.clientY, x: x, y: y };
        frame.setPointerCapture(ev.pointerId); frame.style.cursor = 'grabbing';
    });
    frame.addEventListener('pointermove', function (ev) {
        if (!drag) { return; }
        x = drag.x + (ev.clientX - drag.px); y = drag.y + (ev.clientY - drag.py); render();
    });
    function endDrag() { drag = null; frame.style.cursor = 'grab'; }
    frame.addEventListener('pointerup', endDrag);
    frame.addEventListener('pointercancel', endDrag);

    applyBtn.addEventListener('click', function () {
        var canvas = document.createElement('canvas');
        canvas.width = OUT_W; canvas.height = OUT_H;
        var ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, OUT_W, OUT_H);
        ctx.drawImage(img, -x / scale, -y / scale, fw / scale, fh / scale, 0, 0, OUT_W, OUT_H);
        canvas.toBlob(function (blob) {
            if (!blob) { alert('Could not crop the image. Please try another photo.'); return; }
            var dt = new DataTransfer();
            dt.items.add(new File([blob], 'cover.jpg', { type: 'image/jpeg' }));
            input.files = dt.files;
            if (thumbUrl) { URL.revokeObjectURL(thumbUrl); }
            thumbUrl = URL.createObjectURL(blob);
            thumb.src = thumbUrl;
            chosen.classList.remove('d-none');
            applied = true; hasCropped = true;
            modal.hide();
        }, 'image/jpeg', 0.9);
    });
});
</script>
<!-- Add a new category -->
<div class="modal fade" id="catModal" tabindex="-1" aria-labelledby="cat-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header modal-pup">
                <h2 class="modal-title h5" id="cat-title">Add Scholarship Category</h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label" for="cat-name">Category name</label>
                <input class="form-control" id="cat-name" maxlength="150" placeholder="e.g. Provincial Government of Batangas" autocomplete="off">
                <div class="form-text">Use the full name of the provider. It becomes a new tab on the home page once a scholarship is saved under it.</div>
                <div class="small text-danger mt-2 d-none" id="cat-error"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-pup px-4" id="cat-save">Add</button>
            </div>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var sel = document.getElementById('provider'), btn = document.getElementById('cat-add'),
        mEl = document.getElementById('catModal'), input = document.getElementById('cat-name'),
        err = document.getElementById('cat-error'), save = document.getElementById('cat-save');
    if (!sel || !btn || !mEl || typeof bootstrap === 'undefined') { return; }
    var modal = new bootstrap.Modal(mEl);

    btn.addEventListener('click', function () { input.value = ''; err.classList.add('d-none'); modal.show(); });
    mEl.addEventListener('shown.bs.modal', function () { input.focus(); });

    function add() {
        var name = input.value.replace(/\s+/g, ' ').trim();
        if (name === '') { err.textContent = 'Please type the category name.'; err.classList.remove('d-none'); return; }
        var found = null;
        Array.prototype.forEach.call(sel.options, function (o) { if (o.value.toLowerCase() === name.toLowerCase()) { found = o; } });
        if (!found) {
            found = document.createElement('option');
            found.value = name; found.textContent = name;
            sel.appendChild(found);
        }
        sel.value = found.value;
        modal.hide();
    }
    save.addEventListener('click', add);
    input.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); add(); } });
});
</script>
<style>
.req-row .req-handle { flex: 0 0 auto; cursor: grab; color: #8a8478; padding: .25rem .1rem; touch-action: none; user-select: none; font-size: 1.15rem; line-height: 1; }
.req-row .req-handle:hover { color: #7a1f1f; }
.req-row.dragging { position: fixed; z-index: 1080; margin: 0; background: #fff; border-color: #7a1f1f;
    box-shadow: 0 12px 28px rgba(0,0,0,.28); transform: scale(1.015); opacity: .97; cursor: grabbing; }
.req-row.dragging .req-handle { cursor: grabbing; color: #7a1f1f; }
.req-row.settling { transition: top .16s ease, left .16s ease, box-shadow .16s ease, transform .16s ease; }
.req-placeholder { margin-bottom: .5rem; border: 2px dashed #7a1f1f; border-radius: 6px; background: rgba(122,31,31,.06); }
</style>
<script>
/* Drag a requirement row by its handle: the row floats with the pointer, a dashed box shows where it will land */
document.addEventListener('DOMContentLoaded', function () {
    var list = document.getElementById('req-list');
    if (!list) { return; }
    var row = null, ph = null, offY = 0, offX = 0, handle = null, scrollTimer = null, lastY = 0;

    function renumber() {
        var n = 0;
        Array.prototype.forEach.call(list.children, function (c) {
            if (c === row) { return; }
            n++;
            var el = (c === ph ? row : c).querySelector('.req-num');
            if (el) { el.textContent = n; }
        });
    }
    function others() {
        return Array.prototype.filter.call(list.children, function (c) { return c !== row && c !== ph; });
    }
    function place(clientY) {
        // move the dashed box to the slot closest to the dragged row's centre
        var centre = clientY - offY + row.offsetHeight / 2, target = null;
        others().some(function (c) {
            var r = c.getBoundingClientRect();
            if (centre < r.top + r.height / 2) { target = c; return true; }
            return false;
        });
        if (target) { if (ph.nextElementSibling !== target) { list.insertBefore(ph, target); } }
        else if (list.lastElementChild !== ph) { list.appendChild(ph); }
        renumber();
    }
    function move(clientY) {
        lastY = clientY;
        row.style.top = (clientY - offY) + 'px';
        place(clientY);
    }
    function autoScroll() {
        scrollTimer = setInterval(function () {
            if (!row) { return; }
            var edge = 70, step = 0;
            if (lastY < edge + 80) { step = -12; }                     // 80px = sticky navbar
            else if (lastY > window.innerHeight - edge) { step = 12; }
            if (step) { window.scrollBy(0, step); move(lastY); }
        }, 16);
    }

    list.addEventListener('pointerdown', function (ev) {
        handle = ev.target.closest('.req-handle');
        if (!handle) { return; }
        row = handle.closest('.req-row');
        var r = row.getBoundingClientRect();
        offY = ev.clientY - r.top; offX = ev.clientX - r.left;

        ph = document.createElement('div');
        ph.className = 'req-placeholder';
        ph.style.height = r.height + 'px';
        list.insertBefore(ph, row);

        row.style.width = r.width + 'px';
        row.style.left = r.left + 'px';
        row.style.top = r.top + 'px';
        row.classList.add('dragging');
        handle.setPointerCapture(ev.pointerId);
        ev.preventDefault();
        lastY = ev.clientY;
        autoScroll();
    });
    list.addEventListener('pointermove', function (ev) { if (row) { move(ev.clientY); } });

    function end() {
        if (!row) { return; }
        clearInterval(scrollTimer);
        var r = ph.getBoundingClientRect(), done = row;
        row = null;
        // glide into the dashed box, then drop the row in its place
        done.classList.add('settling');
        done.style.top = r.top + 'px'; done.style.left = r.left + 'px';
        done.style.transform = 'scale(1)'; done.style.boxShadow = 'none';
        setTimeout(function () {
            list.insertBefore(done, ph);
            ph.remove(); ph = null;
            done.classList.remove('dragging', 'settling');
            done.style.cssText = '';
            row = null;
            renumber();
        }, 170);
    }
    list.addEventListener('pointerup', end);
    list.addEventListener('pointercancel', end);
});
</script>
<?php if (!$isEdit && !$reqRows): ?>
<script>document.addEventListener('DOMContentLoaded', function () { var b = document.getElementById('req-add'); if (b && !document.querySelector('#req-list .req-row')) { b.click(); document.activeElement && document.activeElement.blur(); } });</script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>