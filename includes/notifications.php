<?php
declare(strict_types=1);

/**
 * Records an in-system notification and queues an email notification.
 * Emails are delivered asynchronously by scripts/process_email_queue.php.
 */
function notify(int $studentId, ?int $appId, string $type, string $message): void
{
    // 1) In-system notification
    db()->prepare('INSERT INTO notifications (student_id, application_id, type, message) VALUES (?,?,?,?)')
        ->execute([$studentId, $appId, $type, $message]);

    // 2) Queue notification email (mail failures never break the staff/student action)
    if (!defined('EMAIL_NOTIFICATIONS_ENABLED') || !EMAIL_NOTIFICATIONS_ENABLED) {
        return;
    }
    try {
        $st = db()->prepare('SELECT full_name, email FROM students WHERE id = ?');
        $st->execute([$studentId]);
        $stu = $st->fetch();
        if (!$stu || empty($stu['email'])) {
            return;
        }
        require_once __DIR__ . '/mailer.php';
        [$subject, $bodyHtml, $bodyText] = build_notification_email($stu['full_name']);
        db()->prepare('INSERT INTO email_queue (to_email, to_name, subject, body_html, body_text) VALUES (?,?,?,?,?)')
            ->execute([$stu['email'], $stu['full_name'], $subject, $bodyHtml, $bodyText]);
        dispatch_email_queue_async();
    } catch (Throwable $ex) {
        error_log('VeriScholar notification email error: ' . $ex->getMessage());
    }
}

function unread_notification_count(int $studentId): int
{
    $st = db()->prepare('SELECT fn_unread_notification_count(?)');
    $st->execute([$studentId]);
    return (int)$st->fetchColumn();
}

function log_activity(int $appId, string $actor, ?int $actorId, string $action, ?string $detail = null): void
{
    db()->prepare('INSERT INTO activity_log (application_id, actor_type, actor_id, action, detail) VALUES (?,?,?,?,?)')
        ->execute([$appId, $actor, $actorId, $action, $detail]);
}

/** Student-facing text for each overall status change. */
function status_notification(string $status, string $title): array
{
    return match ($status) {
        'Submitted'                    => ['received', "Your application for \"$title\" has been received."],
        'Under Review'                 => ['review', "Your documents for \"$title\" are now being reviewed by OSAS."],
        'Action Required'              => ['correction', "Action required for \"$title\": please check which documents need correction or are still needed."],
        'Requirements Complete'        => ['complete', "OSAS has completed checking your requirements for \"$title\". This is not yet a scholarship approval."],
        'Forwarded to PUP Main Campus' => ['forwarded', "Your documents for \"$title\" have been forwarded to the PUP Main Campus."],
        default                        => ['info', "Your application for \"$title\" was updated."],
    };
}

function notification_icon(string $type): string
{
    return [
        'received'   => 'bi-inbox-fill text-secondary',
        'review'     => 'bi-search text-info',
        'correction' => 'bi-exclamation-triangle-fill text-warning',
        'complete'   => 'bi-check-circle-fill text-success',
        'forwarded'  => 'bi-send-check-fill text-primary',
        'reminder'   => 'bi-bell-fill text-danger',
    ][$type] ?? 'bi-info-circle-fill text-secondary';
}
