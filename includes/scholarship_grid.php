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
    ['/municipality|local government|\bsto\.? tomas\b/i', 'images/STO.TOMAS.jpg', 'images/STO.TOMAS2.jpg'],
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
            'cover' => ($dbCover !== '' && is_file(__DIR__ . '/../' . $dbCover)) ? $dbCover : '',
            'img'   => ($dbImg !== '' && is_file(__DIR__ . '/../' . $dbImg)) ? $dbImg : '',
        ];
    }
    $groups[$key]['items'][] = $s;
    if (scholarship_accepting($s)) { $groups[$key]['open']++; }
    if ($groups[$key]['cover'] === '' || $groups[$key]['img'] === '') {
        [$fbCover, $fbImg] = $groupImage($name, (string)$s['title']);
        if ($groups[$key]['cover'] === '' && $fbCover !== '' && is_file(__DIR__ . '/../' . $fbCover)) {
            $groups[$key]['cover'] = $fbCover;
        }
        if ($groups[$key]['img'] === '' && $fbImg !== '' && is_file(__DIR__ . '/../' . $fbImg)) {
            $groups[$key]['img'] = $fbImg;
        }
    }
}
?>
<?php if (!$scholarships): ?>
    <div class="panel text-center text-muted py-5">
        <?= $isStaff ? 'No scholarships yet. Click “ADD SCHOLARSHIP” to create the first one.' : 'No scholarships have been posted yet. Please check back soon.' ?>
    </div>
<?php else: ?>

<!-- Side tabs (one per provider) + the scholarships of the selected provider -->
<div class="group-layout">
    <nav class="group-tabs" aria-label="Providers">
        <div class="gt-label">Providers</div>
        <?php foreach ($groups as $t): ?>
        <a href="#<?= e($t['id']) ?>" class="group-tab" data-group="<?= e($t['id']) ?>">
            <?php if ($t['cover']): ?><img class="gt-thumb" src="<?= e(url($t['cover'])) ?>" alt="" loading="lazy"><?php else: ?><span class="gt-thumb"></span><?php endif; ?>
            <span class="gt-name"><?= e($t['name']) ?></span>
        </a>
        <?php endforeach; ?>
    </nav>

    <div class="group-main">
    <?php foreach ($groups as $g): ?>
    <section class="group-view d-none" id="group-<?= e($g['id']) ?>" aria-label="<?= e($g['name']) ?>">
        <div class="group-banner"<?= $g['img'] ? ' style="background-image:url(\'' . e(url($g['img'])) . '\')"' : '' ?>>
            <div class="gb-text">
                <h2><?= e($g['name']) ?></h2>
                <p><?= count($g['items']) ?> scholarship<?= count($g['items']) === 1 ? '' : 's' ?> &middot; <?= (int)$g['open'] ?> accepting applications</p>
            </div>
            <?php if ($isStaff): ?>
            <form method="post" action="<?= url('staff/home.php') ?>" class="gb-delete">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete_provider">
                <input type="hidden" name="provider" value="<?= e($g['name'] === 'Other Scholarships' ? '' : $g['name']) ?>">
                <button class="btn btn-sm btn-light"
                        data-confirm="Delete provider '<?= e($g['name']) ?>' and ALL <?= count($g['items']) ?> scholarship(s) under it? This cannot be undone.">
                    <i class="bi bi-trash"></i> Delete Provider
                </button>
            </form>
            <?php endif; ?>
        </div>
        <div class="row g-4">
        <?php foreach ($g['items'] as $s):
            $reqs      = $reqsBy[(int)$s['id']] ?? [];
            $first3    = array_slice($reqs, 0, 3);
            $more      = max(0, count($reqs) - 3);
            $accepting = scholarship_accepting($s);
            $desc      = optional_text($s['description']);
        ?>
            <div class="col-md-6 col-xl-4">
<?php
    $ownImg  = !empty($s['cover_image']) && is_file(__DIR__ . '/../' . $s['cover_image']) ? $s['cover_image'] : '';
    $cardImg = $ownImg !== '' ? $ownImg : ($g['img'] ?? '');
    $cardPos = $ownImg !== '' ? ($s['cover_pos'] ?? '50% 50%') : '50% 50%';
?>
<div class="card sch-card detail-card <?= $accepting ? '' : 'is-closed' ?>" data-id="<?= (int)$s['id'] ?>"<?= $cardImg ? ' data-image="' . e(url($cardImg)) . '" data-pos="' . e($cardPos) . '"' : '' ?>>
    <?php if ($cardImg): ?>
    <div class="sch-media">
        <div class="sch-cover" style="--img-pos: <?= e($cardPos) ?>;">
            <img src="<?= e(url($cardImg)) ?>" alt="" loading="lazy">
        </div>
        <div class="sch-media-caption">
            <div class="sch-flag <?= $accepting ? 'open' : 'closed' ?>"><?= $accepting ? 'Accepting applications' : 'Closed' ?></div>
            <h3 class="card-title h5"><?= e($s['title']) ?></h3>
        </div>
    </div>
    <?php endif; ?>                    <div class="sch-overlay" aria-hidden="true"><?= $isStaff ? 'View' : ($accepting ? 'Apply Now!' : 'View Details') ?></div>
                    <div class="card-body d-flex flex-column">
        <?php if (!$cardImg): ?>
            <div class="sch-flag <?= $accepting ? 'open' : 'closed' ?>"><?= $accepting ? 'Accepting applications' : 'Closed' ?></div>
            <h3 class="card-title h5"><?= e($s['title']) ?></h3>
        <?php endif; ?>
                        <?php if ($desc): ?>
                            <p class="card-text small text-secondary mb-0"><?= e(mb_strimwidth($desc, 0, 110, '…')) ?></p>
                        <?php endif; ?>
                        <dl class="sch-meta">
                            <div><dt>Available Slots</dt><dd><?= (int)$s['slots'] ?></dd></div>
                            <div><dt>Deadline</dt><dd><?= fmt_date($s['deadline'], 'M d, Y') ?></dd></div>
                        </dl>
                        <div class="sch-label">Requirements</div>
                        <ul class="req-list">
                            <?php foreach ($first3 as $r): ?><li><?= e($r['name']) ?></li><?php endforeach; ?>
                            <?php if ($more > 0): ?><li class="text-muted">and <?= $more ?> more</li><?php endif; ?>
                            <?php if (!$first3): ?><li class="text-muted">No requirements listed.</li><?php endif; ?>
                        </ul>
                        <button type="button" class="see-more mt-auto">View full details</button>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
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
                    <div class="field-label">ADDITIONAL NOTES</div>
                    <div id="m-notes" class="pre-line"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            <?php if ($isStaff): ?>
                <form method="post" action="<?= url('staff/home.php') ?>" class="d-inline">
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