<?php
/**
 * Scholarship cards + detail modal, shared by the Student Home and the OSAS Staff Home.
 * Expects: $mode ('student'|'staff'), $scholarships (rows), $reqsBy (requirements grouped by scholarship id).
 * The modal is filled by assets/js/app.js from window.VS (set by the calling page).
 *
 * Two levels on the same screen:
 *   1. Side tabs on the left: one per provider (CHED, PUP, Local Government, ...).
 *   2. Picking a tab shows only that provider's scholarships on the right (no popup).
 *      "View full details" / "Apply Now!" on a scholarship opens the detail modal.
 * Scholarships are grouped by their Provider text, so adding a new scholarship under an existing provider
 * puts it in that provider's list automatically.
 */
$isStaff = $mode === 'staff';

// Load provider metadata (cover_image, banner_image) from the database
$providersById = [];
$providersByName = [];
foreach (db()->query('SELECT id, name, cover_image, banner_image FROM providers') as $pr) {
    $providersById[(int)$pr['id']] = $pr;
    $providersByName[mb_strtolower(trim($pr['name']))] = $pr;
}

// Default photos per provider when providers.cover_image / banner_image are not set in DB
$groupImages = [
    ['/\bched\b|commission on higher education/i',       'images/CHED.jpg',      'images/CHED2.jpg'],
    ['/\bpup\b|polytechnic|academic excellence/i',       'images/PUP2.jpg',      'images/PUP3.jpg'],
    ['/municipality|local government|\bsto\.? tomas\b/i', 'images/BATANGAS.jpg', 'images/STO.TOMAS2.jpg'],
];
$groupImage = static function (string $provider, string $title) use ($groupImages): array {
    $subject = $provider . ' ' . $title;
    foreach ($groupImages as [$pattern, $cover, $banner]) {
        if (preg_match($pattern, $subject)) {
            return [$cover, $banner];
        }
    }
    return ['', ''];
};

// Group the scholarships by provider (keeps the existing order: open ones first)
$groups = [];
foreach ($scholarships as $s) {
    $provRow  = !empty($s['provider_id']) ? ($providersById[(int)$s['provider_id']] ?? null) : null;
    $provName = $provRow ? $provRow['name'] : trim((string)optional_text($s['provider']));
    if (!$provRow && $provName !== '') {
        $provRow = $providersByName[mb_strtolower($provName)] ?? null;
    }
    $name = $provName !== '' ? $provName : 'Other Scholarships';
    $key  = mb_strtolower($name);
    if (!isset($groups[$key])) {
        $dbCover = (string)($provRow['cover_image'] ?? '');
        $dbImg   = (string)($provRow['banner_image'] ?? '');
        $groups[$key] = [
            'id'    => 'g' . substr(md5($key), 0, 8),
            'name'  => $name,
            'items' => [],
            'open'  => 0,
            'cover' => ($dbCover !== '' && is_file(__DIR__ . '/../../' . $dbCover)) ? $dbCover : '',
            'img'   => ($dbImg !== '' && is_file(__DIR__ . '/../../' . $dbImg)) ? $dbImg : '',
        ];
    }
    $groups[$key]['items'][] = $s;
    if (scholarship_accepting($s)) { $groups[$key]['open']++; }
    if ($groups[$key]['cover'] === '' || $groups[$key]['img'] === '') {
        [$fbCover, $fbImg] = $groupImage($name, (string)$s['title']);
        if ($groups[$key]['cover'] === '' && $fbCover !== '' && is_file(__DIR__ . '/../../' . $fbCover)) {
            $groups[$key]['cover'] = $fbCover;
        }
        if ($groups[$key]['img'] === '' && $fbImg !== '' && is_file(__DIR__ . '/../../' . $fbImg)) {
            $groups[$key]['img'] = $fbImg;
        }
    }
}

// One scholarship card ($heading is the title, or just the municipality name)
$renderCard = static function (array $s, string $heading, string $fallbackImg) use ($reqsBy, $isStaff): void {
    $reqs      = $reqsBy[(int)$s['id']] ?? [];
    $first3    = array_slice($reqs, 0, 2);
    $more      = max(0, count($reqs) - 2);
    $accepting = scholarship_accepting($s);
    $usedQ = db()->prepare("SELECT COUNT(*) FROM applications WHERE scholarship_id=? AND status IN ('Requirements Verified', 'Forwarded to Providers')");
    $usedQ->execute([(int)$s['id']]);
    $availableSlots = max(0, (int)$s['slots'] - (int)$usedQ->fetchColumn());
    $desc      = optional_text($s['description']);
?>
            <div class="col-md-6 col-xl-4">
<?php
    $ownImg  = !empty($s['cover_image']) && is_file(__DIR__ . '/../../' . $s['cover_image']) ? $s['cover_image'] : '';
    $cardImg = $ownImg !== '' ? $ownImg : $fallbackImg;
    $cardPos = $ownImg !== '' ? ($s['cover_pos'] ?? '50% 50%') : '50% 50%';
?>
<div class="card sch-card detail-card <?= $accepting ? '' : 'is-closed' ?>" data-id="<?= (int)$s['id'] ?>"<?= $cardImg ? ' data-image="' . e(url($cardImg)) . '" data-pos="' . e($cardPos) . '"' : '' ?>>
    <div class="sch-media">
        <?php if ($cardImg): ?>
        <div class="sch-cover" style="--img-pos: <?= e($cardPos) ?>;">
            <img src="<?= e(url($cardImg)) ?>" alt="" loading="lazy">
        </div>
        <?php else: ?>
        <div class="sch-cover is-empty" aria-hidden="true"><i class="bi bi-mortarboard"></i></div>
        <?php endif; ?>
        <div class="sch-media-caption">
            <div class="sch-flag <?= $accepting ? 'open' : 'closed' ?>"><?= $accepting ? 'Accepting applications' : 'Closed' ?></div>
            <h3 class="card-title h5"><?= e($heading) ?></h3>
        </div>
    </div>
                    <div class="sch-overlay" aria-hidden="true"><?= $isStaff ? 'View' : ($accepting ? 'Apply Now!' : 'View Details') ?></div>
                    <div class="card-body d-flex flex-column">
                        <p class="card-text small text-secondary mb-0"><?= $desc ? e(mb_strimwidth($desc, 0, 110, '…')) : '' ?></p>
                        <dl class="sch-meta">
                            <div><dt>Available Slots</dt><dd><?= $availableSlots ?></dd></div>
                            <div><dt>Deadline</dt><dd><?= fmt_date($s['deadline'], 'M d, Y') ?></dd></div>
                        </dl>
                        <div class="sch-label">Requirements</div>
                        <ul class="req-list">
                            <?php foreach ($first3 as $r): ?><li><?= e($r['name']) ?></li><?php endforeach; ?>
                            <?php if ($more > 0): ?><li class="text-muted">and <?= $more ?> more</li><?php endif; ?>
                            <?php if (!$first3): ?><li class="text-muted">No requirements listed.</li><?php endif; ?>
                        </ul>
                        <button type="button" class="see-more mt-auto pt-2">View full details</button>
                    </div>
                </div>
            </div>
<?php
};
?>
<style>
.gt-heading-row { display:flex; align-items:center; justify-content:space-between; gap:.5rem; padding:0 .75rem .55rem; }
.gt-heading-row .gt-label { padding:0; margin:0; }
.gt-edit-btn { flex:0 0 auto; width:30px; height:30px; display:inline-flex; align-items:center; justify-content:center; border:1px solid #d9c7c2; border-radius:7px; background:#fff; color:var(--pup-maroon); cursor:pointer; }
.gt-edit-btn:hover { background:var(--pup-maroon); color:#fff; }
/* Cards without a photo (kept here so an old cached style.css cannot break them) */
.sch-cover.is-empty {
    display: flex; justify-content: center; align-items: flex-start; padding-top: 2.5rem;
    background: linear-gradient(135deg, var(--pup-maroon-dark), var(--pup-maroon));
}
.sch-cover.is-empty i { font-size: 4rem; line-height: 1; color: #e3c565; }
.sch-card.is-closed .sch-cover.is-empty { filter: grayscale(.85); opacity: .85; }
.group-banner .gb-actions { position: absolute; top: 12px; right: 12px; display: flex; gap: .5rem; z-index: 3; }
.group-banner .gb-actions .gb-delete { position: static; }
/* provider banner: fixed 5:1 ratio on desktop, bounded height on mobile/tablet */
.group-banner { width: 100%; max-width: 100%; height: auto !important; aspect-ratio: 5 / 1; min-height: 150px; }
@media (max-width: 991.98px) {
    .group-banner { aspect-ratio: auto !important; height: 140px !important; min-height: 0 !important; }
    .gt-heading-row { display: flex !important; padding: .1rem .35rem .35rem !important; width: 100%; }
    .gt-heading-row .gt-label { display: block !important; font-size: .65rem; }
    .group-tabs { flex-wrap: wrap; overflow-x: visible; gap: .45rem; padding: .65rem; }
    .group-tab {
        flex: 0 1 auto; max-width: 100%; white-space: normal; font-size: .84rem;
        padding: .5rem .8rem; background: #faf8f5; border: 1px solid var(--line);
        border-left: 3px solid transparent; border-bottom: 1px solid var(--line);
    }
    .group-tab.active {
        background: var(--pup-maroon); border-color: var(--pup-maroon);
        border-left: 3px solid var(--pup-gold); color: #fff;
        box-shadow: 0 2px 6px rgba(107, 15, 15, .18);
    }
    .group-tabs > button { flex: 0 0 100%; width: 100% !important; margin-top: .25rem !important; white-space: normal; padding: .48rem .75rem; }
}
@media (max-width: 575.98px) {
    .group-tab { flex: 1 1 100%; padding: .55rem .75rem; }
    .gt-thumb { display: block !important; width: 32px !important; height: 32px !important; }
}
.bc-backdrop { position: fixed; inset: 0; z-index: 2000; display: flex; align-items: center; justify-content: center; background: rgba(0,0,0,.55); padding: 1rem; }
.bc-backdrop[hidden] { display: none; }
.bc-dialog { background: #fff; border-radius: 14px; padding: 1.25rem; width: min(860px, 94vw); box-shadow: 0 20px 50px rgba(0,0,0,.35); }
.bc-frame { position: relative; width: 100%; aspect-ratio: 5 / 1; overflow: hidden; background: #222; border-radius: 8px; cursor: grab; touch-action: none; user-select: none; outline: 2px solid var(--pup-maroon); }
.bc-frame img { position: absolute; max-width: none; user-select: none; -webkit-user-drag: none; pointer-events: none; }
/* no photo inside the scholarship detail modal */
#m-cover-wrap { display: none !important; }
</style>
<?php if (!$scholarships): ?>
    <div class="panel text-center text-muted py-5">
        <?= $isStaff ? 'No scholarships yet. Click “ADD SCHOLARSHIP” to create the first one.' : 'No scholarships have been posted yet. Please check back soon.' ?>
    </div>
<?php else: ?>

<!-- Side tabs (one per provider) + the scholarships of the selected provider -->
<div class="group-layout">
    <nav class="group-tabs" aria-label="Scholarship categories">
        <div class="gt-heading-row">
            <div class="gt-label">Scholarship Categories</div>

        </div>
        <?php foreach ($groups as $t): ?>
        <a href="#<?= e($t['id']) ?>" class="group-tab" data-group="<?= e($t['id']) ?>">
            <?php if ($t['cover']): ?><img class="gt-thumb" src="<?= e(url($t['cover'])) ?>" alt="" loading="lazy"><?php else: ?><span class="gt-thumb"></span><?php endif; ?>
            <span class="gt-name"><?= e($t['name']) ?></span>
        </a>
        <?php endforeach; ?>
        <?php if ($isStaff): ?><button type="button" class="btn btn-sm btn-outline-pup w-100 mt-3" onclick="openCategoryEditor()"><i class="bi bi-pencil-square"></i> Edit Scholarship Categories</button><?php endif; ?>
    </nav>

    <div class="group-main">
    <?php foreach ($groups as $g): ?>
    <section class="group-view d-none" id="group-<?= e($g['id']) ?>" aria-label="<?= e($g['name']) ?>">
        <div class="group-banner"<?= $g['img'] ? ' style="background-image:url(\'' . e(url($g['img'])) . '\')"' : '' ?>>
            <div class="gb-text">
                <h2><?= e($g['name']) ?></h2>
                <?php $n = count($g['items']); $unit = mb_strtolower($g['name']) === 'local government scholarship' ? ['municipality', 'municipalities'] : ['scholarship', 'scholarships']; ?>
                <p><?= $n ?> <?= $unit[$n === 1 ? 0 : 1] ?> &middot; <?= (int)$g['open'] ?> accepting applications</p>
            </div>
            <?php if ($isStaff): ?>
            <div class="gb-actions">
                <?php if ($g['name'] !== 'Other Scholarships'): ?>
                <form method="post" action="<?= url('staff/scholarships/home.php') ?>" enctype="multipart/form-data" class="gb-change">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="banner">
                    <input type="hidden" name="provider" value="<?= e($g['name']) ?>">
                    <label class="btn btn-sm btn-light mb-0" title="Landscape photo recommended (about 1600 x 500)">
                        <i class="bi bi-image"></i> Change Cover
                        <input type="file" name="banner" accept="image/jpeg,image/png,image/webp" hidden onchange="openBannerCropper(this)">
                    </label>
                </form>
                <?php endif; ?>

            </div>
            <?php endif; ?>
        </div>
        <div class="row g-4">
        <?php foreach ($g['items'] as $s) {
            // Under "Local Government Scholarship" each card is just the municipality name
            $parts = preg_split('/\s+[-–—]\s+/u', trim((string)$s['title']), 2);
            $isLgu = mb_strtolower($g['name']) === 'local government scholarship';
            // A municipality without its own photo gets none, not another town's banner
            $renderCard($s, $isLgu ? end($parts) : (string)$s['title'], $isLgu && stripos((string)end($parts), 'Sto. Tomas') === false ? '' : (string)$g['img']);
        } ?>
        </div>
    </section>
    <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<!-- Scholarship information modal -->
<div class="modal fade" id="scholarshipModal" tabindex="-1" aria-labelledby="m-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header modal-pup">
                <h2 class="modal-title h5" id="m-title"></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="m-cover-wrap" class="m-cover d-none"><img id="m-image" alt=""></div>
                <div id="m-provider-wrap" class="mb-3">
                    <div class="field-label">PROVIDER</div>
                    <div id="m-provider"></div>
                </div>
                <div id="m-desc-wrap" class="mb-3">
                    <div class="field-label">DESCRIPTION / BENEFITS</div>
                    <div id="m-desc" class="pre-line"></div>
                </div>
                <div class="row mb-3 g-3">
                    <div class="col-sm-4"><div class="field-label">AVAILABLE SLOTS</div><div id="m-slots"></div></div>
                    <div class="col-sm-4"><div class="field-label">APPLICATION DEADLINE</div><div id="m-deadline"></div></div>
                    <div class="col-sm-4"><div class="field-label">OPEN TO</div><div id="m-type"></div></div>
                </div>
                <div class="mb-3">
                    <div class="field-label">REQUIREMENTS</div>
                    <ol id="m-reqs" class="mb-0"></ol>
                </div>
                <div id="m-notes-wrap" class="mb-1">
                    <div class="field-label">NOTES:</div>
                    <div id="m-notes" class="pre-line"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            <?php if ($isStaff): ?>
                <form method="post" action="<?= url('staff/scholarships/home.php') ?>" class="d-inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="id" id="m-toggle-id" value="">
                    <button class="btn btn-outline-secondary" id="m-toggle-btn" data-confirm="Change whether students can apply to this scholarship?">Close Applications</button>
                </form>
                <a id="m-edit" class="btn btn-pup px-4" href="#">Edit</a>
            <?php else: ?>
                <button type="button" id="m-apply" class="btn btn-pup px-4">APPLY NOW</button>
            <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php if (!$isStaff): ?>
<!-- Shown when a visitor clicks APPLY NOW without being logged in -->
<div class="modal fade" id="authPromptModal" tabindex="-1" aria-labelledby="auth-prompt-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header modal-pup">
                <h2 class="modal-title h5" id="auth-prompt-title">Log in to continue</h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="mb-0">Please log in to your student account to apply for this scholarship. If you do not have an account yet, you can create one first and continue right after.</p>
            </div>
            <div class="modal-footer">
                <a id="m-auth-signup" class="btn btn-outline-pup" href="#">Create an Account</a>
                <a id="m-auth-login" class="btn btn-pup px-4" href="#">Log In</a>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($isStaff): ?>
<!-- Cover photo cropper: fixed 5:1 frame, drag to move, slider to zoom -->
<div id="bannerCropper" class="bc-backdrop" hidden>
    <div class="bc-dialog" role="dialog" aria-modal="true" aria-labelledby="bc-title">
        <h2 id="bc-title" class="h5 mb-1">Adjust cover photo</h2>
        <p class="small text-muted mb-2">Drag the photo to move it and use the slider to zoom. The frame shows exactly how the cover will look.</p>
        <div class="bc-frame" id="bc-frame"><img id="bc-img" alt="" draggable="false"></div>
        <input type="range" id="bc-zoom" min="1" max="3" step="0.01" value="1" class="form-range mt-3" aria-label="Zoom">
        <div class="d-flex justify-content-end gap-2 mt-2">
            <button type="button" class="btn btn-outline-secondary" id="bc-cancel">Cancel</button>
            <button type="button" class="btn btn-pup px-4" id="bc-save">Save cover</button>
        </div>
    </div>
</div>
<script>
(function () {
    var OUT_W = 1600, OUT_H = 320;                     // 5:1, same as the banner on the page
    var box = document.getElementById('bannerCropper');
    if (!box) { return; }
    var frame = document.getElementById('bc-frame'), img = document.getElementById('bc-img'),
        zoom = document.getElementById('bc-zoom');
    var cur = null, nw, nh, fw, fh, minS, s, x, y, drag = null;

    function clamp() { x = Math.min(0, Math.max(fw - nw * s, x)); y = Math.min(0, Math.max(fh - nh * s, y)); }
    function paint() { img.style.width = nw * s + 'px'; img.style.height = nh * s + 'px'; img.style.left = x + 'px'; img.style.top = y + 'px'; }
    function setScale(ns) {
        var cx = (fw / 2 - x) / s, cy = (fh / 2 - y) / s;
        s = ns; x = fw / 2 - cx * s; y = fh / 2 - cy * s; clamp(); paint();
    }
    function close() {
        box.hidden = true;
        if (cur) { URL.revokeObjectURL(cur.url); cur.input.value = ''; cur = null; }
        img.removeAttribute('src');
    }

    window.openBannerCropper = function (input) {
        var f = input.files && input.files[0];
        if (!f) { return; }
        cur = { input: input, form: input.form, url: URL.createObjectURL(f) };
        img.onload = function () {
            nw = img.naturalWidth; nh = img.naturalHeight;
            box.hidden = false;
            fw = frame.clientWidth; fh = frame.clientHeight;
            minS = Math.max(fw / nw, fh / nh); s = minS; zoom.value = 1;
            x = (fw - nw * s) / 2; y = (fh - nh * s) / 2; clamp(); paint();
        };
        img.src = cur.url;
    };

    frame.addEventListener('pointerdown', function (e) {
        drag = { px: e.clientX, py: e.clientY, x: x, y: y };
        frame.setPointerCapture(e.pointerId); frame.style.cursor = 'grabbing';
    });
    frame.addEventListener('pointermove', function (e) {
        if (!drag) { return; }
        x = drag.x + e.clientX - drag.px; y = drag.y + e.clientY - drag.py; clamp(); paint();
    });
    function endDrag() { drag = null; frame.style.cursor = ''; }
    frame.addEventListener('pointerup', endDrag);
    frame.addEventListener('pointercancel', endDrag);
    frame.addEventListener('wheel', function (e) {
        e.preventDefault();
        var z = Math.min(3, Math.max(1, parseFloat(zoom.value) * (e.deltaY < 0 ? 1.08 : 1 / 1.08)));
        zoom.value = z; setScale(minS * z);
    }, { passive: false });
    zoom.addEventListener('input', function () { setScale(minS * parseFloat(zoom.value)); });

    document.getElementById('bc-cancel').addEventListener('click', close);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !box.hidden) { close(); } });
    document.getElementById('bc-save').addEventListener('click', function () {
        if (!cur) { return; }
        var c = document.createElement('canvas'); c.width = OUT_W; c.height = OUT_H;
        var ctx = c.getContext('2d');
        ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, OUT_W, OUT_H);
        ctx.drawImage(img, -x / s, -y / s, fw / s, fh / s, 0, 0, OUT_W, OUT_H);
        c.toBlob(function (b) {
            if (!b) { return; }
            var dt = new DataTransfer();
            dt.items.add(new File([b], 'banner.jpg', { type: 'image/jpeg' }));
            cur.input.files = dt.files;
            cur.form.submit();
        }, 'image/jpeg', 0.9);
    });
})();
</script>
<?php endif; ?>