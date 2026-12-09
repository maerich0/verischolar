<?php
/**
 * Sends Sign Up OTP emails and queued notification emails through Gmail SMTP using PHPMailer.
 * Requires: composer require phpmailer/phpmailer   (see composer.json)
 */

require_once __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

function email_logo(PHPMailer $mail): string
{
    $tag = static fn(string $src): string =>
        '<img src="' . htmlspecialchars($src) . '" alt="PUP Logo" width="72" height="72" style="display:block;margin:0 auto 8px;border:0;">';

    if (defined('EMAIL_LOGO_URL') && EMAIL_LOGO_URL !== '') {
        return $tag(EMAIL_LOGO_URL);
    }
    $file = __DIR__ . '/../images/PUPLogo.png';
    if (!is_file($file)) {
        return '';
    }
    try {
        $mail->addEmbeddedImage($file, 'puplogo', 'PUPLogo.png', 'base64', 'image/png');
    } catch (PHPMailerException $e) {
        return '';
    }
    return $tag('cid:puplogo');
}

function create_mailer(bool $keepAlive = false): PHPMailer
{
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host          = MAIL_HOST;
    $mail->SMTPAuth      = true;
    $mail->Username      = MAIL_USERNAME;
    $mail->Password      = MAIL_PASSWORD;
    $mail->SMTPSecure    = MAIL_ENCRYPTION;
    $mail->Port          = MAIL_PORT;
    $mail->Timeout       = 10;
    $mail->CharSet       = 'UTF-8';
    $mail->SMTPKeepAlive = $keepAlive;
    $mail->setFrom(MAIL_FROM, MAIL_FROM_NAME);
    $mail->addReplyTo(MAIL_FROM, MAIL_FROM_NAME);
    $mail->isHTML(true);
    return $mail;
}

/**
 * @return array{0: bool, 1: string} [success, error message for logging]
 */
function send_otp_email(string $toEmail, string $toName, string $otp): array
{
    $mail = create_mailer(false);
    try {
        $mail->addAddress($toEmail, $toName);
        $mail->Subject = 'Your VeriScholar verification code';
        $logo = email_logo($mail);
        $mail->Body = '<div style="font-family:Segoe UI,Arial,sans-serif;max-width:480px;margin:auto">'
            . '<div style="text-align:center">' . $logo . '<h2 style="color:#7a1f1f;margin:0 0 12px;">VeriScholar</h2></div>'
            . '<p>Hi ' . htmlspecialchars($toName) . ',</p>'
            . '<p>Use the code below to finish creating your student account:</p>'
            . '<p style="font-size:30px;font-weight:700;letter-spacing:6px;color:#7a1f1f;margin:18px 0;">' . htmlspecialchars($otp) . '</p>'
            . '<p style="color:#555;">This code expires in ' . OTP_TTL_MINUTES . ' minutes. '
            . 'If you did not request this, you can safely ignore this email.</p>'
            . '<p style="color:#777;font-size:12px;">Sent ' . date('M j, Y g:i A') . ' &middot; PUP Sto. Tomas Campus &middot; OSAS</p>'
            . '</div>';
        $mail->AltBody = "Your VeriScholar verification code is: $otp (expires in " . OTP_TTL_MINUTES . " minutes)";

        $mail->send();
        return [true, ''];
    } catch (PHPMailerException $e) {
        return [false, $mail->ErrorInfo];
    }
}

function generate_otp(): string
{
    return str_pad((string)random_int(0, 10 ** OTP_LENGTH - 1), OTP_LENGTH, '0', STR_PAD_LEFT);
}

/**
 * Builds the generic notification email subject, HTML body, and plain-text body.
 * Never falls back to untrusted HTTP_HOST headers.
 * @return array{0: string, 1: string, 2: string}
 */
function build_notification_email(string $toName): array
{
    $origin = (defined('APP_PUBLIC_URL') && APP_PUBLIC_URL !== '')
        ? rtrim(APP_PUBLIC_URL, '/')
        : 'http://localhost';
    $link   = $origin . url('student/my_applications.php');
    $sentAt = date('M j, Y g:i A');
    $subject = 'VeriScholar: You have a new notification (' . date('M j, g:i A') . ')';

    $logoHtml = (defined('EMAIL_LOGO_URL') && EMAIL_LOGO_URL !== '')
        ? '<img src="' . htmlspecialchars(EMAIL_LOGO_URL) . '" alt="PUP Logo" width="72" height="72" style="display:block;margin:0 auto 8px;border:0;">'
        : '';

    $bodyHtml = '<div style="font-family:Segoe UI,Arial,sans-serif;max-width:480px;margin:auto">'
        . '<div style="text-align:center">' . $logoHtml . '<h2 style="color:#7a1f1f;margin:0 0 12px;">VeriScholar</h2></div>'
        . '<p>Hi ' . htmlspecialchars($toName) . ',</p>'
        . '<p>You have a new notification. Please check your VeriScholar account.</p>'
        . '<p><a href="' . htmlspecialchars($link) . '" style="display:inline-block;background:#7a1f1f;color:#fff;'
        . 'padding:10px 18px;border-radius:6px;text-decoration:none;">Open My Account</a></p>'
        . '<p style="color:#777;font-size:12px;">Sent ' . htmlspecialchars($sentAt) . ' &middot; PUP Sto. Tomas Campus &middot; Office of Student Affairs and Services (OSAS)<br>'
        . 'This is an automated message. Please do not reply.</p>'
        . '</div>';
    $bodyText = "Hi $toName, you have a new notification. Please check your VeriScholar account: $link";

    return [$subject, $bodyHtml, $bodyText];
}

/**
 * Resolves the PHP CLI binary path for spawning background workers across platforms
 * (handles Apache mod_php where PHP_BINARY may point to httpd instead of php).
 */
function resolve_php_cli_binary(): string
{
    $binName = strtolower(basename(PHP_BINARY));
    if (str_starts_with($binName, 'php') && !str_contains($binName, 'fpm') && !str_contains($binName, 'cgi')) {
        return PHP_BINARY;
    }
    $candidate = PHP_BINDIR . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
    if (is_file($candidate)) {
        return $candidate;
    }
    return 'php';
}

/**
 * Schedules a non-blocking background run of scripts/process_email_queue.php
 * once at the end of the current HTTP request.
 */
function dispatch_email_queue_async(): void
{
    static $scheduled = false;
    if ($scheduled || PHP_SAPI === 'cli') {
        return;
    }
    if (!defined('EMAIL_NOTIFICATIONS_ENABLED') || !EMAIL_NOTIFICATIONS_ENABLED) {
        return;
    }
    $scheduled = true;

    register_shutdown_function(static function (): void {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
            process_email_queue(100);
            return;
        }

        $worker = realpath(__DIR__ . '/../scripts/process_email_queue.php');
        if ($worker === false) {
            return;
        }
        $php = resolve_php_cli_binary();

        if (PHP_OS_FAMILY === 'Windows') {
            if (function_exists('popen')) {
                $cmd = 'start /B "" ' . escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' > NUL 2>&1';
                $proc = @popen($cmd, 'r');
                if (is_resource($proc)) {
                    @pclose($proc);
                }
            }
        } else {
            if (function_exists('exec')) {
                $cmd = escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' > /dev/null 2>&1 &';
                @exec($cmd);
            }
        }
    });
}

/**
 * Processes pending rows in email_queue using a single persistent SMTP connection.
 * Uses a PostgreSQL advisory lock so concurrent workers never double-send the same row.
 * @return array{sent: int, failed: int}
 */
function process_email_queue(int $limit = 25): array
{
    if (!defined('EMAIL_NOTIFICATIONS_ENABLED') || !EMAIL_NOTIFICATIONS_ENABLED) {
        return ['sent' => 0, 'failed' => 0];
    }

    $pdo = db();
    $locked = (bool)$pdo->query("SELECT pg_try_advisory_lock(hashtext('verischolar_email_queue'))")->fetchColumn();
    if (!$locked) {
        return ['sent' => 0, 'failed' => 0];
    }

    try {
        $st = $pdo->prepare(
            'SELECT * FROM email_queue
             WHERE sent_at IS NULL AND attempts < 3
             ORDER BY created_at ASC, id ASC
             LIMIT ?'
        );
        $st->execute([$limit]);
        $rows = $st->fetchAll();
        if (!$rows) {
            return ['sent' => 0, 'failed' => 0];
        }

        $sent = 0;
        $failed = 0;
        $mail = create_mailer(count($rows) > 1);
        $markSent = $pdo->prepare('UPDATE email_queue SET sent_at = NOW(), last_error = NULL WHERE id = ?');
        $markFail = $pdo->prepare('UPDATE email_queue SET attempts = attempts + 1, last_error = ? WHERE id = ?');

        foreach ($rows as $row) {
            try {
                $mail->clearAddresses();
                $mail->addAddress($row['to_email'], $row['to_name']);
                $mail->Subject = $row['subject'];
                $mail->Body    = $row['body_html'];
                $mail->AltBody = $row['body_text'];
                $mail->send();
                $markSent->execute([(int)$row['id']]);
                $sent++;
            } catch (PHPMailerException $e) {
                $markFail->execute([mb_substr($mail->ErrorInfo, 0, 500), (int)$row['id']]);
                error_log('VeriScholar queued email failed (id=' . $row['id'] . '): ' . $mail->ErrorInfo);
                $failed++;
            }
        }
        if (count($rows) > 1) {
            $mail->smtpClose();
        }
        return ['sent' => $sent, 'failed' => $failed];
    } finally {
        $pdo->query("SELECT pg_advisory_unlock(hashtext('verischolar_email_queue'))");
    }
}

function send_notification_email(string $toEmail, string $toName, string $type, string $message, ?int $appId = null): array
{
    [$subject, $bodyHtml, $bodyText] = build_notification_email($toName);
    $mail = create_mailer(false);
    try {
        $mail->addAddress($toEmail, $toName);
        $mail->Subject = $subject;
        $mail->Body    = $bodyHtml;
        $mail->AltBody = $bodyText;
        $mail->send();
        return [true, ''];
    } catch (PHPMailerException $e) {
        return [false, $mail->ErrorInfo];
    }
}
