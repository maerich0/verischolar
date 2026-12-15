<?php
declare(strict_types=1);

/**
 * Email queue for VeriScholar (matches the existing public.email_queue table):
 *   id, to_email, to_name, subject, body_html, body_text, attempts, last_error, sent_at, created_at
 *
 * Pending  = sent_at IS NULL AND attempts < EMAIL_QUEUE_MAX_ATTEMPTS
 * Sent     = sent_at IS NOT NULL
 * Failed   = sent_at IS NULL AND attempts >= EMAIL_QUEUE_MAX_ATTEMPTS
 *
 * Requires config/config.php to be loaded first (DB_* and MAIL_* constants).
 */

require_once __DIR__ . '/mailer.php';

if (!defined('EMAIL_QUEUE_MAX_ATTEMPTS')) {
    define('EMAIL_QUEUE_MAX_ATTEMPTS', 3);
}

if (!function_exists('email_queue_db')) {
    /** Shared PDO connection (PostgreSQL). */
    function email_queue_db(): PDO
    {
        if (function_exists('db')) {
            return db();
        }
        static $pdo = null;
        if ($pdo === null) {
            $dsn = function_exists('db_dsn')
                ? db_dsn()
                : sprintf('pgsql:host=%s;port=%s;dbname=%s', DB_HOST, DB_PORT, DB_NAME)
                  . ((str_contains(DB_HOST, ',') || str_contains((string)DB_PORT, ',')) ? ';target_session_attrs=read-write;connect_timeout=4' : '');
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        }
        return $pdo;
    }
}

if (!function_exists('enqueue_email')) {
    /** Saves one email to the queue. Returns the new row id. */
    function enqueue_email(string $toEmail, string $toName, string $subject, string $bodyHtml, string $bodyText = ''): int
    {
        $stmt = email_queue_db()->prepare(
            'INSERT INTO email_queue (to_email, to_name, subject, body_html, body_text, attempts, created_at)
             VALUES (:to_email, :to_name, :subject, :body_html, :body_text, 0, NOW())
             RETURNING id'
        );
        $stmt->execute([
            ':to_email'  => $toEmail,
            ':to_name'   => $toName,
            ':subject'   => $subject,
            ':body_html' => $bodyHtml,
            ':body_text' => $bodyText,
        ]);
        return (int)$stmt->fetchColumn();
    }
}

/**
 * Sends up to $limit pending emails, one row per transaction.
 * FOR UPDATE SKIP LOCKED keeps two running copies of the script from sending the same email twice.
 * @return array{sent: int, failed: int}
 */
function process_email_queue(int $limit = 100): array
{
    $db = email_queue_db();
    $result = ['sent' => 0, 'failed' => 0];

    $pick = $db->prepare(
        'SELECT id, to_email, to_name, subject, body_html, body_text, attempts
         FROM email_queue
         WHERE sent_at IS NULL AND attempts < :max
         ORDER BY id
         LIMIT 1
         FOR UPDATE SKIP LOCKED'
    );
    $markSent = $db->prepare(
        'UPDATE email_queue SET sent_at = NOW(), attempts = attempts + 1, last_error = NULL WHERE id = :id'
    );
    $markFail = $db->prepare(
        'UPDATE email_queue SET attempts = attempts + 1, last_error = :err WHERE id = :id'
    );

    for ($n = 0; $n < $limit; $n++) {
        $db->beginTransaction();
        $pick->execute([':max' => EMAIL_QUEUE_MAX_ATTEMPTS]);
        $row = $pick->fetch();
        if (!$row) {
            $db->commit();
            break;
        }

        $err = '';
        try {
            $mail = create_mailer();
            $mail->addAddress($row['to_email'], (string)$row['to_name']);
            $mail->Subject = (string)$row['subject'];
            $html = (string)($row['body_html'] ?? '');
            $text = (string)($row['body_text'] ?? '');
            if ($html !== '') {
                $mail->Body    = $html;
                $mail->AltBody = $text !== '' ? $text : strip_tags($html);
            } else {
                $mail->isHTML(false);
                $mail->Body = $text;
            }
            $ok = $mail->send();
        } catch (Throwable $e) {
            $ok  = false;
            $err = isset($mail) && $mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage();
        }

        if ($ok) {
            $markSent->execute([':id' => $row['id']]);
            $result['sent']++;
        } else {
            $markFail->execute([':err' => mb_substr($err, 0, 1000), ':id' => $row['id']]);
            $result['failed']++;
        }
        $db->commit();
        unset($mail);
    }

    return $result;
}
