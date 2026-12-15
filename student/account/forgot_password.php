<?php
// Strip stray leading backslash before headers render
ob_start(function ($buf) {
    return preg_replace('/^[ \t]*\\\\[ \t]*\R/m', '', $buf, 1);
});
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/services/mailer.php';

$errors = [];
$notice = '';
$step = isset($_SESSION['pw_reset_otp_id']) ? 'verify' : 'email';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'send_code') {
        $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid email address.';
        } else {
            $q = db()->prepare('SELECT id, full_name, email FROM students WHERE LOWER(email)=? LIMIT 1');
            $q->execute([$email]);
            $student = $q->fetch();
            // Do not reveal whether an email is registered.
            $notice = 'If the email is registered, a password reset code has been sent.';
            if ($student) {
                $recent = db()->prepare("SELECT EXTRACT(EPOCH FROM (NOW()-last_sent_at)) FROM signup_otps WHERE LOWER(email)=LOWER(?) ORDER BY last_sent_at DESC LIMIT 1");
                $recent->execute([$email]);
                $elapsed = $recent->fetchColumn();
                if ($elapsed !== false && (float)$elapsed < OTP_RESEND_COOLDOWN_SECONDS) {
                    $errors[] = 'Please wait before requesting another reset code.';
                    $notice = '';
                    $step = 'email';
                } else {
                $otp = generate_otp();
                $payload = json_encode(['purpose'=>'password_reset','student_id'=>(int)$student['id'],'email'=>$student['email']], JSON_UNESCAPED_UNICODE);
                db()->prepare('DELETE FROM signup_otps WHERE LOWER(email)=LOWER(?)')->execute([$email]);
                $ins = db()->prepare('INSERT INTO signup_otps (email,otp_hash,payload,expires_at,last_sent_at) VALUES (?,?,?,?,NOW()) RETURNING id');
                $ins->execute([$email,password_hash($otp,PASSWORD_DEFAULT),$payload,date('Y-m-d H:i:s',time()+OTP_TTL_MINUTES*60)]);
                $id = (int)$ins->fetchColumn();
                try {
                    $mail = create_mailer();
                    $mail->addAddress($student['email'], $student['full_name']);
                    $mail->Subject = 'VeriScholar password reset code';
                    $mail->Body = '<p>Use this code to reset your VeriScholar password:</p><h2 style="letter-spacing:6px">'.e($otp).'</h2><p>This code expires in '.OTP_TTL_MINUTES.' minutes. If you did not request this, ignore this email.</p>';
                    $mail->AltBody = 'Your VeriScholar password reset code is '.$otp.'. It expires in '.OTP_TTL_MINUTES.' minutes.';
                    $mail->send();
                    $_SESSION['pw_reset_otp_id'] = $id;
                    $step = 'verify';
                } catch (Throwable $ex) {
                    db()->prepare('DELETE FROM signup_otps WHERE id=?')->execute([$id]);
                    error_log('VeriScholar password reset email failed: '.$ex->getMessage());
                    $errors[] = 'The reset email could not be sent right now. Please try again later.';
                    $notice = '';
                }
                }
            }
        }
    } elseif (($_POST['action'] ?? '') === 'reset_password') {
        $id = (int)($_SESSION['pw_reset_otp_id'] ?? 0);
        $q = db()->prepare('SELECT * FROM signup_otps WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch();
        $code = trim((string)($_POST['otp'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $password2 = (string)($_POST['password2'] ?? '');
        if (!$row || strtotime($row['expires_at']) < time()) {
            $errors[] = 'The reset code expired. Please request a new one.';
            unset($_SESSION['pw_reset_otp_id']);
            $step = 'email';
        } elseif ((int)$row['attempts'] >= OTP_MAX_ATTEMPTS) {
            db()->prepare('DELETE FROM signup_otps WHERE id=?')->execute([$id]);
            unset($_SESSION['pw_reset_otp_id']);
            $errors[] = 'Too many incorrect attempts. Request a new code.';
            $step = 'email';
        } elseif (!password_verify($code, $row['otp_hash'])) {
            db()->prepare('UPDATE signup_otps SET attempts=attempts+1 WHERE id=?')->execute([$id]);
            $errors[] = 'Incorrect reset code.';
            $step = 'verify';
        } else {
            array_push($errors, ...password_errors($password));
            if ($password !== $password2) { $errors[] = 'Passwords do not match.'; }
            if (!$errors) {
                $data = json_decode($row['payload'], true);
                db()->prepare('UPDATE students SET password_hash=?, must_change_password=0 WHERE id=?')
                    ->execute([password_hash($password,PASSWORD_DEFAULT),(int)$data['student_id']]);
                db()->prepare('DELETE FROM signup_otps WHERE id=?')->execute([$id]);
                unset($_SESSION['pw_reset_otp_id']);
                flash('success','Your password has been reset. You can now log in.');
                redirect('student/account/auth.php?tab=login');
            }
            $step = 'verify';
        }
    }
}
$pageTitle = 'Forgot Password';
$area = 'student';
$nav = 'login';
require __DIR__ . '/../../includes/layout/header.php';
?>
<style>
@import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap');
/* Submit button */
.auth-card .btn-pup-sm {
    width: 220px;
    max-width: 100%;
    min-height: 38px;
    font-size: .9rem;
}

/* Auth typography */
.auth-card { max-width:420px; margin:2rem auto 0; padding:1.5rem; }
.auth-card a { color:#7A1313; }
.auth-card .form-control:focus { border-color:#E0A030; box-shadow:0 0 0 .2rem rgba(224,160,48,.25); }
.auth-card, .auth-card input, .auth-card button { font-family:"Inter","Segoe UI",Arial,sans-serif; }
.auth-card .page-title { margin:0 0 .25rem; padding:0; border:0; font-family:"Inter","Segoe UI",Arial,sans-serif !important; letter-spacing:-.01em; font-weight:700; font-size:1.25rem !important; color:#6B1A1A; }
.auth-card .form-label { margin-bottom:.35rem; font-size:.82rem; font-weight:600; color:#3D3A34; }
.auth-card input.form-control { height:38px !important; min-height:38px !important; padding-top:.3rem; padding-bottom:.3rem; font-size:.875rem !important; }
.auth-card .mb-3 { margin-bottom:.75rem !important; }
.auth-card .auth-switch { margin-top:1.25rem; text-align:center; font-size:.9rem; }
@media (max-width:576px) { .auth-card { padding:1.1rem; margin-top:1rem; } }

/* Hide native browser password reveal icon */
.auth-card input[type="password"]::-ms-reveal,
.auth-card input[type="password"]::-ms-clear { display:none !important; }
.auth-card input::-webkit-credentials-auto-fill-button,
.auth-card input::-webkit-contacts-auto-fill-button { visibility:hidden; display:none !important; pointer-events:none; }
</style>
<div class="panel auth-card">
    <h1 class="h4 page-title">Forgot Password</h1>
    <p class="text-muted small">Reset your VeriScholar student account password.</p>
    <?php if ($notice): ?><div class="alert alert-info"><?= e($notice) ?></div><?php endif; ?>
    <?php if ($errors): ?><div class="alert alert-danger"><ul class="mb-0"><?php foreach($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <?php if ($step === 'email'): ?>
    <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="send_code">
        <label class="form-label" for="email">Registered Email Address</label>
        <input class="form-control mb-3" type="email" id="email" name="email" required>
        <button class="btn btn-sm btn-pup btn-pup-sm d-block mx-auto">Send Reset Code</button>
    </form>
    <?php else: ?>
    <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="reset_password">
        <label class="form-label" for="otp">Email Reset Code</label>
        <input class="form-control mb-3" id="otp" name="otp" inputmode="numeric" maxlength="<?= OTP_LENGTH ?>" required>
        <label class="form-label" for="password">New Password</label>
        <input class="form-control mb-3" type="password" id="password" name="password" required>
        <label class="form-label" for="password2">Confirm New Password</label>
        <input class="form-control mb-3" type="password" id="password2" name="password2" required>
        <button class="btn btn-sm btn-pup btn-pup-sm d-block mx-auto">Reset Password</button>
    </form>
    <?php endif; ?>
    <div class="auth-switch"><a href="<?= url('student/account/auth.php?tab=login') ?>">Back to Log In</a></div>
</div>
<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>