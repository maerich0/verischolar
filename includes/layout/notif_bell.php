<?php
// Bell icon + dropdown of notifications (student navbar). Included from header.php.
$bellSid = (int)$_SESSION['student_id'];

$bq = db()->prepare(
    'SELECT n.* FROM notifications n
     WHERE n.student_id = ? ORDER BY n.created_at DESC, n.id DESC LIMIT 10'
);
$bq->execute([$bellSid]);
$bellNotes = $bq->fetchAll();
$bellTotal = (int)$unread;
$bellBadge = $bellTotal > 99 ? '99+' : (string)$bellTotal; # 99+ notif

$bellMeta = [
    'received'   => ['Received', ''],
    'review'     => ['Under Review', ''],
    'correction' => ['Needs Correction', 't-warn'],
    'need_resubmission' => ['New / Required Documents', 't-warn'],
    'complete'   => ['Complete', 't-ok'],
    'forwarded'  => ['Forwarded', 't-ok'],
    'reminder'   => ['Reminder', 't-remind'],
    'update'     => ['Scholarship Update', ''],
    'qualified'     => ['Qualified', 't-ok'],
    'not_qualified' => ['Not Qualified', 't-warn'],
];
?>
<style>
/* Clear All button */
#clear-all-notifications .btn-clear-all,
#clear-all-notifications .btn-clear-all:focus,
#clear-all-notifications .btn-clear-all:active {
    color: #7A1313 !important;
    font-weight: 600;
    text-decoration: none;
    box-shadow: none !important;
    outline: 0;
}
#clear-all-notifications .btn-clear-all:hover:not(:disabled) {
    color: #5C1414 !important;
    text-decoration: underline;
}
#clear-all-notifications .btn-clear-all:focus-visible { color: #C58A1C !important; }
#clear-all-notifications .btn-clear-all:disabled {
    color: #9A948A !important;
    opacity: .7;
    cursor: not-allowed;
}
</style>
<li class="nav-item dropdown" id="notif-bell" data-read-url="<?= url('student/notifications/notifications_read.php') ?>">
    <a class="nav-link icon-link bell-btn d-flex align-items-center" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Notifications">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9a6 6 0 1 1 12 0c0 5 2 6.5 2 6.5H4S6 14 6 9z"/><path d="M10 19a2 2 0 0 0 4 0"/></svg>
        <span class="d-lg-none ms-2">Notifications</span>
        <span class="bell-badge<?= $unread > 0 ? '' : ' d-none' ?>" id="bell-badge"><?= $bellBadge ?></span>
    </a>
    <div class="dropdown-menu dropdown-menu-end bell-menu">
        <div class="bell-head d-flex justify-content-between align-items-center"><span>Notifications</span>
            <form method="post" action="<?= e(url('student/notifications/notifications_read.php')) ?>" class="m-0" id="clear-all-notifications">
                <?= csrf_field() ?><input type="hidden" name="action" value="clear_all">
                <button type="submit" class="btn btn-sm btn-link btn-clear-all p-0" <?= !$bellNotes ? 'disabled' : '' ?> data-confirm="Clear all notifications? This cannot be undone.">Clear All</button>
            </form>
        </div>
        <div class="bell-scroll">
        <?php if (!$bellNotes): ?>
            <div class="bell-empty">No notifications yet.</div>
        <?php endif; ?>
        <?php foreach ($bellNotes as $n):
            [$tag, $cls] = $bellMeta[$n['type']] ?? ['Update', ''];
            $appUrl  = $n['application_id'] ? url('student/applications/application.php?id=' . (int)$n['application_id']) : '';
            $extLink = (string)($n['link_url'] ?? '');
        ?>
            <?php if ($extLink !== ''): ?>
            <div class="notif has-link <?= e($cls) ?> <?= $n['is_read'] ? '' : 'unread' ?>">
                <span class="notif-tag"><?= e($tag) ?></span>
                <span class="notif-date"><?= fmt_date($n['created_at'], 'M d, g:i A') ?></span>
                <span class="notif-msg"><?= e($n['message']) ?></span>
                <span class="notif-actions">
                    <a class="notif-gc" href="<?= e($extLink) ?>" target="_blank" rel="noopener noreferrer">Join the group chat</a>
                    <?php if ($appUrl): ?><a href="<?= $appUrl ?>">View application</a><?php endif; ?>
                </span>
            </div>
            <?php else: ?>
            <a class="notif <?= e($cls) ?> <?= $n['is_read'] ? '' : 'unread' ?>" href="<?= $appUrl ?: '#' ?>">
                <span class="notif-tag"><?= e($tag) ?></span>
                <span class="notif-date"><?= fmt_date($n['created_at'], 'M d, g:i A') ?></span>
                <span class="notif-msg"><?= e($n['message']) ?></span>
            </a>
            <?php endif; ?>
        <?php endforeach; ?>
        </div>
    </div>
</li>