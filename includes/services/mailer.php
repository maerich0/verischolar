<?php
/**
 * Gmail SMTP mailer (PHPMailer) for OTPs and queued notification emails.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

const EMAIL_QUEUE_MAX_ATTEMPTS = 3;

/**
 * Logo at the top of the email.
 * - If EMAIL_LOGO_URL is set in mail_config.php (a public https link to the logo), the email uses that link.
 * - Otherwise images/PUPLogo.png is embedded in the email.
 */
function email_logo(PHPMailer $mail): string
{
    $tag = static fn(string $src): string =>
        '<img src="' . htmlspecialchars($src) . '" alt="PUP Logo" width="72" height="72" style="display:block;margin:0 auto 8px;border:0;">';

    if (defined('EMAIL_LOGO_URL') && EMAIL_LOGO_URL !== '') {
        return $tag(EMAIL_LOGO_URL);
    }
    $file = __DIR__ . '/../../images/PUPLogo.png';
    if (!is_file($file)) { return ''; }
    try {
        $mail->addEmbeddedImage($file, 'puplogo', 'PUPLogo.png', 'base64', 'image/png');
    } catch (PHPMailerException $e) {
        return '';
    }
    return $tag('cid:puplogo');
}

/**
 * Creates a PHPMailer instance with the shared Gmail SMTP settings.
 * Forces IPv4 because an unreachable IPv6 route makes PHP time out (error 10060).
 */
function create_mailer(): PHPMailer
{
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host        = MAIL_HOST;
    $mail->SMTPAuth    = true;
    $mail->Username    = MAIL_USERNAME;
    $mail->Password    = MAIL_PASSWORD;
    $mail->SMTPSecure  = MAIL_ENCRYPTION;
    $mail->Port        = MAIL_PORT;
    $mail->Timeout     = 10;
    $mail->CharSet     = 'UTF-8';
    $mail->SMTPOptions = [
        'socket' => ['bindto' => '0.0.0.0:0'],   // force IPv4
    ];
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
    $mail = create_mailer();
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
 * Builds the short "you have a new notification" email.
 * Called by notify() while handling a web request, so the link uses the correct project folder.
 * The full details stay inside the website (My Applications > Notifications).
 * $linkUrl adds a second button (e.g. "Join the Messenger group chat").
 * @return array{0: string, 1: string, 2: string} [subject, body_html, body_text]
 */
function build_notification_email(string $toName, ?string $message = null, ?string $subjectLine = null,
                                  ?string $linkUrl = null, ?string $linkLabel = null): array
{
    $origin = (defined('APP_PUBLIC_URL') && APP_PUBLIC_URL !== '')
        ? rtrim(APP_PUBLIC_URL, '/')
        : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $link = $origin . url('student/applications/my_applications.php');

    $sentAt = date('M j, Y g:i A');
    // Unique subject (with time) so Gmail does not group emails into one thread
    $subject = $subjectLine !== null
        ? 'VeriScholar: ' . preg_replace('/[\r\n]+/', ' ', $subjectLine)
        : 'VeriScholar: You have a new notification (' . date('M j, g:i A') . ')';

    // Queued emails are sent later without PHPMailer embedding, so only a public logo URL is used here
    $logo = (defined('EMAIL_LOGO_URL') && EMAIL_LOGO_URL !== '')
        ? '<img src="' . htmlspecialchars(EMAIL_LOGO_URL) . '" alt="PUP Logo" width="72" height="72" style="display:block;margin:0 auto 8px;border:0;">'
        : '';

    $isNewRequirement = $subjectLine !== null && str_starts_with($subjectLine, 'New requirement for ');
    $safeMessage = $message !== null ? nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8')) : '';

    $html = '<div style="font-family:Segoe UI,Arial,sans-serif;max-width:560px;margin:0 auto;background:#ffffff;color:#333333;line-height:1.6;">'
        . '<div style="text-align:center;padding:22px 18px 14px;border-bottom:3px solid #c9a227;">' . $logo . '<h2 style="color:#7a1f1f;margin:0;font-size:25px;">VeriScholar</h2>'
        . '<p style="margin:4px 0 0;color:#777;font-size:12px;letter-spacing:1px;">PUP STO. TOMAS CAMPUS</p></div>'
        . '<div style="padding:24px 22px;">'
        . '<p style="margin:0 0 14px;">Hello ' . htmlspecialchars($toName, ENT_QUOTES, 'UTF-8') . ',</p>'
        . ($isNewRequirement
            ? '<h2 style="color:#7a1f1f;font-size:21px;margin:0 0 14px;">A New Requirement Has Been Added</h2>'
              . '<p style="margin:0 0 14px;">Please review the new document requirement for your scholarship application:</p>'
              . '<div style="background:#fbf7ed;border-left:4px solid #c9a227;border-radius:5px;padding:15px 16px;margin:16px 0 20px;">'
              . '<p style="margin:0;">' . $safeMessage . '</p></div>'
              . '<p style="margin:0 0 8px;font-weight:600;color:#7a1f1f;">What you need to do</p>'
              . '<ol style="padding-left:21px;margin:0 0 18px;"><li>Sign in to your VeriScholar student account.</li><li>Open <strong>My Applications</strong>.</li><li>Find the scholarship application and upload the requested document under <strong>Requirements Need to Resubmit</strong>.</li></ol>'
            : ($message !== null
                ? '<p style="margin:0 0 14px;">' . $safeMessage . '</p><p>You can also view this notification in your VeriScholar account.</p>'
                : '<p>You have a new notification. Please check your VeriScholar account.</p>'))
        . ($linkUrl !== null && $linkUrl !== ''
            ? '<p style="margin:16px 0 4px;">' . htmlspecialchars($linkLabel ?? 'Join this link for more updates') . ':</p>'
              . '<p><a href="' . htmlspecialchars($linkUrl) . '" style="display:inline-block;background:#c9a227;color:#2b2100;'
              . 'padding:10px 18px;border-radius:6px;text-decoration:none;font-weight:600;">Join the Group Chat</a><br>'
              . '<span style="color:#777;font-size:12px;word-break:break-all;">' . htmlspecialchars($linkUrl) . '</span></p>'
            : '')
        . '<p><a href="' . htmlspecialchars($link) . '" style="display:inline-block;background:#7a1f1f;color:#fff;'
        . 'padding:10px 18px;border-radius:6px;text-decoration:none;">Open My Account</a></p>'
        . '<p style="color:#777;font-size:12px;">Sent ' . htmlspecialchars($sentAt) . ' &middot; PUP Sto. Tomas Campus &middot; Office of Student Affairs and Services (OSAS)<br>'
        . 'This is an automated message. Please do not reply.</p>'
        . '</div></div>';
    $text = $isNewRequirement
        ? "Hello $toName,\n\n$message\n\nWhat you need to do:\n1. Sign in to your VeriScholar student account.\n2. Open My Applications.\n3. Upload the requested document under Requirements Need to Resubmit.\n\nOpen your account: $link"
        : ($message !== null
            ? "Hi $toName,\n\n$message\n\nYou can also see this in your VeriScholar account: $link"
            : "Hi $toName, you have a new notification. Please check your VeriScholar account: $link");
    if ($linkUrl !== null && $linkUrl !== '') {
        $text .= "\n\n" . ($linkLabel ?? 'Join this link for more updates') . ": $linkUrl";
    }

    return [$subject, $html, $text];
}

/**
 * Sends a notification email right away (kept for any older code that still calls it).
 * @return array{0: bool, 1: string} [success, error message for logging]
 */
function send_notification_email(string $toEmail, string $toName, string $type, string $message, ?int $appId = null): array
{
    [$subject, $html, $text] = build_notification_email($toName);
    return send_raw_email($toEmail, $toName, $subject, $html, $text);
}

/**
 * Sends one already-built email.
 * @return array{0: bool, 1: string} [success, error message for logging]
 */
function send_raw_email(string $toEmail, string $toName, string $subject, string $html, string $text): array
{
    $mail = create_mailer();
    try {
        $mail->addAddress($toEmail, $toName);
        $mail->Subject = $subject;
        if ($html !== '') {
            $mail->Body    = $html;
            $mail->AltBody = $text !== '' ? $text : strip_tags($html);
        } else {
            $mail->isHTML(false);
            $mail->Body = $text;
        }
        $mail->send();
        return [true, ''];
    } catch (PHPMailerException $e) {
        return [false, $mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage()];
    }
}

/**
 * Starts scripts/process_email_queue.php in the background so the staff page
 * does not wait for Gmail. If it cannot start, the emails stay queued until the
 * script is run manually or by Task Scheduler.
 */
function dispatch_email_queue_async(): void
{
    static $dispatched = false;
    if ($dispatched) {
        return;
    }
    $dispatched = true;

    try {
        if (!function_exists('popen')) {
            return;
        }
        $script = realpath(__DIR__ . '/../../scripts/process_email_queue.php');
        if ($script === false) {
            return;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            // Under Apache, PHP_BINARY is httpd.exe, so use php.exe from PHP's own folder (C:\xampp\php\php.exe)
            $php = is_file(PHP_BINDIR . '\\php.exe') ? PHP_BINDIR . '\\php.exe'
                 : (is_file(dirname(PHP_BINDIR) . '\\php\\php.exe') ? dirname(PHP_BINDIR) . '\\php\\php.exe' : 'php');
            pclose(popen('start "" /B "' . $php . '" "' . $script . '" > NUL 2>&1', 'r'));
        } else {
            $php = (PHP_BINARY !== '' && str_contains(basename(PHP_BINARY), 'php') && !str_contains(PHP_BINARY, 'fpm'))
                ? PHP_BINARY : 'php';
            exec(escapeshellarg($php) . ' ' . escapeshellarg($script) . ' > /dev/null 2>&1 &');
        }
    } catch (Throwable $e) {
        error_log('VeriScholar email dispatch error: ' . $e->getMessage());
    }
}

/**
 * Sends up to $limit queued emails, one row per transaction.
 * Pending = sent_at IS NULL AND attempts < EMAIL_QUEUE_MAX_ATTEMPTS.
 * FOR UPDATE SKIP LOCKED keeps two running copies of the script from sending the same email twice.
 * @return array{sent: int, failed: int}
 */
function process_email_queue(int $limit = 100): array
{
    $db = db();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $result = ['sent' => 0, 'failed' => 0];

    $pick = $db->prepare(
        'SELECT id, to_email, to_name, subject, body_html, body_text
         FROM email_queue
         WHERE sent_at IS NULL AND attempts < ?
         ORDER BY id
         LIMIT 1
         FOR UPDATE SKIP LOCKED'
    );
    $markSent = $db->prepare('UPDATE email_queue SET sent_at = NOW(), attempts = attempts + 1, last_error = NULL WHERE id = ?');
    $markFail = $db->prepare('UPDATE email_queue SET attempts = attempts + 1, last_error = ? WHERE id = ?');

    for ($n = 0; $n < $limit; $n++) {
        $db->beginTransaction();
        try {
            $pick->execute([EMAIL_QUEUE_MAX_ATTEMPTS]);
            $row = $pick->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $db->commit();
                break;
            }

            [$ok, $err] = send_raw_email(
                (string)$row['to_email'],
                (string)($row['to_name'] ?? ''),
                (string)($row['subject'] ?? ''),
                (string)($row['body_html'] ?? ''),
                (string)($row['body_text'] ?? '')
            );

            if ($ok) {
                $markSent->execute([$row['id']]);
                $result['sent']++;
            } else {
                $markFail->execute([mb_substr($err, 0, 1000), $row['id']]);
                $result['failed']++;
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) { $db->rollBack(); }
            throw $e;
        }
    }

    return $result;
}