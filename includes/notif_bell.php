<?php
// Bell icon + dropdown of notifications (student navbar). Included from header.php.
$bellSid = (int)$_SESSION['student_id'];

$bq = db()->prepare(
    'SELECT n.* FROM notifications n
     WHERE n.student_id = ? ORDER BY n.created_at DESC, n.id DESC LIMIT 10'
);
$bq->execute([$bellSid]);
$bellNotes = $bq->fetchAll();

$bellMeta = [
    'received'   => ['Received', ''],
    'review'     => ['Under Review', ''],
    'correction' => ['Action Required', 't-warn'],
    'complete'   => ['Complete', 't-ok'],
    'forwarded'  => ['Forwarded', 't-ok'],
    'reminder'   => ['Reminder', 't-remind'],
];
?>
<li class="nav-item dropdown" id="notif-bell" data-read-url="<?= url('student/notifications_read.php') ?>">
    <a class="nav-link icon-link bell-btn" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Notifications">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9a6 6 0 1 1 12 0c0 5 2 6.5 2 6.5H4S6 14 6 9z"/><path d="M10 19a2 2 0 0 0 4 0"/></svg>
        <span class="bell-badge<?= $unread > 0 ? '' : ' d-none' ?>" id="bell-badge"><?= $unread > 9 ? '9+' : $unread ?></span>
    </a>
    <div class="dropdown-menu dropdown-menu-end bell-menu">
        <div class="bell-head">Notifications</div>
        <div class="bell-scroll">
        <?php if (!$bellNotes): ?>
            <div class="bell-empty">No notifications yet.</div>
        <?php endif; ?>
        <?php foreach ($bellNotes as $n): [$tag, $cls] = $bellMeta[$n['type']] ?? ['Update', '']; ?>
            <a class="notif <?= e($cls) ?> <?= $n['is_read'] ? '' : 'unread' ?>"
               href="<?= $n['application_id'] ? url('student/application.php?id=' . (int)$n['application_id']) : '#' ?>">
                <span class="notif-tag"><?= e($tag) ?></span>
                <span class="notif-date"><?= fmt_date($n['created_at'], 'M d, g:i A') ?></span>
                <span class="notif-msg"><?= e($n['message']) ?></span>
            </a>
        <?php endforeach; ?>
        </div>
    </div>
</li>