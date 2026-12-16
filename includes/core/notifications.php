<?php
declare(strict_types=1);

/**
 * Records an in-system notification and queues an email (sent asynchronously by scripts/process_email_queue.php).
 */
function notify(int $studentId, ?int $appId, string $type, string $message, ?string $emailSubject = null,
                ?string $linkUrl = null, ?string $linkLabel = null, ?string $emailMessage = null): void
{
    // 1) In-system notification
    if ($linkUrl !== null && $linkUrl !== '') {
        db()->prepare('INSERT INTO notifications (student_id, application_id, type, message, link_url) VALUES (?,?,?,?,?)')
            ->execute([$studentId, $appId, $type, $message, $linkUrl]);
    } else {
        $linkUrl = null;
        db()->prepare('INSERT INTO notifications (student_id, application_id, type, message) VALUES (?,?,?,?)')
            ->execute([$studentId, $appId, $type, $message]);
    }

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
        require_once __DIR__ . '/../services/mailer.php';
        [$subject, $bodyHtml, $bodyText] = build_notification_email($stu['full_name'], $emailSubject !== null ? ($emailMessage ?? $message) : null, $emailSubject, $linkUrl, $linkLabel);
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
        'Requirements Verified'        => ['complete', "OSAS has verified your requirements for \"$title\". This is not yet a scholarship approval."],
        'Forwarded to Providers'       => ['forwarded', forwarded_message($title)],
        default                        => ['info', "Your application for \"$title\" was updated."],
    };
}

/** Shown in the system and emailed when OSAS forwards the student's documents to the provider. */
function forwarded_message(string $title): string
{
    return "Your documents for $title have been forwarded to the provider. Please check your email for updates.";
}

/**
 * Tells every student who applied for a scholarship that OSAS changed its details or requirements.
 * Only students with an application for THIS scholarship are notified.
 * return int number of students notified
 */
function notify_scholarship_update(int $scholarshipId, string $title, array $requirementChanges = []): int
{
    $pdo = db();
    $q = $pdo->prepare('SELECT id, student_id FROM applications WHERE scholarship_id = ? ORDER BY id');
    $q->execute([$scholarshipId]);
    $rows = $q->fetchAll();
    if (!$rows) {
        return 0;
    }
    $n = 0;
    $details = $requirementChanges ? "\n\nRequirement changes:\n- " . implode("\n- ", $requirementChanges) : '';
    $startedTx = !$pdo->inTransaction();
    if ($startedTx) { $pdo->beginTransaction(); }
    try {
        foreach ($rows as $a) {
            try {
                $message = "The requirements or details for the scholarship ‘{$title}’ have been updated. Please review your application in My Applications." . $details;
                notify((int)$a['student_id'], (int)$a['id'], 'update', $message, 'Scholarship update: ' . $title, null, null, $message);
                $n++;
            } catch (Throwable $ex) {
                error_log('VeriScholar scholarship update notification failed: ' . $ex->getMessage());
            }
        }
        if ($startedTx && $pdo->inTransaction()) { $pdo->commit(); }
    } catch (Throwable $ex) {
        if ($startedTx && $pdo->inTransaction()) { $pdo->rollBack(); }
        throw $ex;
    }
    return $n;
}

function notification_icon(string $type): string
{
    return [
        'received'   => 'bi-inbox-fill text-secondary',
        'review'     => 'bi-search text-info',
        'correction' => 'bi-exclamation-triangle-fill text-warning',
        'need_resubmission' => 'bi-exclamation-triangle-fill text-danger',
        'complete'   => 'bi-check-circle-fill text-success',
        'forwarded'  => 'bi-send-check-fill text-primary',
        'reminder'   => 'bi-bell-fill text-danger',
        'update'     => 'bi-megaphone-fill text-primary',
        'qualified'     => 'bi-award-fill text-success',
        'not_qualified' => 'bi-x-circle-fill text-secondary',
    ][$type] ?? 'bi-info-circle-fill text-secondary';
}
