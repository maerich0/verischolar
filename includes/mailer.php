<?php
/**
 * Sends the Sign Up OTP email through Gmail SMTP using PHPMailer.
 * Requires: composer require phpmailer/phpmailer   (see composer.json)
 */

require_once __DIR__ . '/../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

/**
 * Logo at the top of the email.
 * - If EMAIL_LOGO_URL is set in mail_config.php (a public https link to the logo), the email uses that link.
 *   This looks the same on every Gmail app (Android, iPhone, web).
 * - Otherwise images/PUPLogo.png is embedded in the email. Works on localhost, but some Gmail Android versions
 *   show it as a broken image plus an attachment.
 */
function email_logo(PHPMailer $mail): string
{
    $tag = static fn(string $src): string =>
        '<img src="' . htmlspecialchars($src) . '" alt="PUP Logo" width="72" height="72" style="display:block;margin:0 auto 8px;border:0;">';

    if (defined('EMAIL_LOGO_URL') && EMAIL_LOGO_URL !== '') {
        return $tag(EMAIL_LOGO_URL);
    }
    $file = __DIR__ . '/../images/PUPLogo.png';
    if (!is_file($file)) { return ''; }
    try {
        $mail->addEmbeddedImage($file, 'puplogo', 'PUPLogo.png', 'base64', 'image/png');
    } catch (PHPMailerException $e) {
        return '';
    }
    return $tag('cid:puplogo');
}

/**
 * @return array{0: bool, 1: string} [success, error message for logging]
 */
function send_otp_email(string $toEmail, string $toName, string $otp): array
{
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = MAIL_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = MAIL_USERNAME;
        $mail->Password   = MAIL_PASSWORD;
        $mail->SMTPSecure = MAIL_ENCRYPTION;
        $mail->Port       = MAIL_PORT;

        $mail->setFrom(MAIL_FROM, MAIL_FROM_NAME);
        $mail->addAddress($toEmail, $toName);
        $mail->addReplyTo(MAIL_FROM, MAIL_FROM_NAME);

        $mail->isHTML(true);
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
 * Short email that only tells the student to check their account.
 * The full details stay inside the website (My Applications > Notifications).
 * $type and $message are accepted so notify() can call it, but they are NOT put in the email.
 * @return array{0: bool, 1: string} [success, error message for logging]
 */
function send_notification_email(string $toEmail, string $toName, string $type, string $message, ?int $appId = null): array
{
    // Link to the student's My Applications page (set APP_PUBLIC_URL in mail_config.php once the site is online)
    $origin = (defined('APP_PUBLIC_URL') && APP_PUBLIC_URL !== '')
        ? rtrim(APP_PUBLIC_URL, '/')
        : ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $link = $origin . url('student/my_applications.php');

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = MAIL_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = MAIL_USERNAME;
        $mail->Password   = MAIL_PASSWORD;
        $mail->SMTPSecure = MAIL_ENCRYPTION;
        $mail->Port       = MAIL_PORT;
        $mail->Timeout    = 10;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom(MAIL_FROM, MAIL_FROM_NAME);
        $mail->addAddress($toEmail, $toName);
        $mail->addReplyTo(MAIL_FROM, MAIL_FROM_NAME);

        $mail->isHTML(true);
        // Unique subject (with time) so Gmail does not group emails into one thread and hide repeated text as "quoted text"
        $sentAt = date('M j, Y g:i A');
        $mail->Subject = 'VeriScholar: You have a new notification (' . date('M j, g:i A') . ')';
        $logo = email_logo($mail);
        $mail->Body = '<div style="font-family:Segoe UI,Arial,sans-serif;max-width:480px;margin:auto">'
            . '<div style="text-align:center">' . $logo . '<h2 style="color:#7a1f1f;margin:0 0 12px;">VeriScholar</h2></div>'
            . '<p>Hi ' . htmlspecialchars($toName) . ',</p>'
            . '<p>You have a new notification. Please check your VeriScholar account.</p>'
            . '<p><a href="' . htmlspecialchars($link) . '" style="display:inline-block;background:#7a1f1f;color:#fff;'
            . 'padding:10px 18px;border-radius:6px;text-decoration:none;">Open My Account</a></p>'
            . '<p style="color:#777;font-size:12px;">Sent ' . htmlspecialchars($sentAt) . ' &middot; PUP Sto. Tomas Campus &middot; Office of Student Affairs and Services (OSAS)<br>'
            . 'This is an automated message. Please do not reply.</p>'
            . '</div>';
        $mail->AltBody = "Hi $toName, you have a new notification. Please check your VeriScholar account: $link";

        $mail->send();
        return [true, ''];
    } catch (PHPMailerException $e) {
        return [false, $mail->ErrorInfo];
    }
}