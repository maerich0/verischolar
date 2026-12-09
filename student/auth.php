<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/mailer.php';

// Coming from "APPLY NOW" while logged out: remember the scholarship so the student can continue after logging in.
if (isset($_GET['apply']) && (int)$_GET['apply'] > 0) {
    $_SESSION['after_login'] = url('student/apply.php?id=' . (int)$_GET['apply']);
}
if (student_logged_in()) {
    redirect('student/home.php');
}

$tab    = ($_POST['form'] ?? $_GET['tab'] ?? 'login') === 'signup' ? 'signup' : 'login';
$errors = [];
$old    = ['full_name' => '', 'student_no' => '', 'email' => '', 'birthday' => '', 'program' => '', 'year_section' => ''];
$loginError = '';

/* ---------------------------------------------------------------------
 * Helpers for the Sign Up OTP step
 * ------------------------------------------------------------------- */
function otp_find_pending(): ?array
{
    $id = $_SESSION['signup_otp_id'] ?? null;
    if (!$id) { return null; }
    $st = db()->prepare('SELECT * FROM signup_otps WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) {
        unset($_SESSION['signup_otp_id']);
        return null;
    }
    if ($row['expires_at'] < date('Y-m-d H:i:s')) {
        db()->prepare('DELETE FROM signup_otps WHERE id = ?')->execute([$row['id']]);
        unset($_SESSION['signup_otp_id']);
        return null;
    }
    return $row;
}

function otp_clear_pending(): void
{
    $id = $_SESSION['signup_otp_id'] ?? null;
    if ($id) {
        db()->prepare('DELETE FROM signup_otps WHERE id = ?')->execute([$id]);
    }
    unset($_SESSION['signup_otp_id']);
}

$otpErrors = [];
$otpInfo   = '';
$pending   = otp_find_pending();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $formName = (string)($_POST['form'] ?? '');

    /* ---------------- Sign up (step 1: collect info, send OTP) ---------------- */
    if ($formName === 'signup') {
        foreach (['full_name', 'student_no', 'birthday', 'program', 'year_section'] as $k) {
            $old[$k] = trim((string)($_POST[$k] ?? ''));
        }
        $old['email'] = mb_strtolower(trim((string)($_POST['email'] ?? '')));
        $pwd  = (string)($_POST['password'] ?? '');
        $pwd2 = (string)($_POST['password2'] ?? '');

        if ($old['full_name'] === '' || $old['student_no'] === '' || $old['email'] === '' || $old['birthday'] === ''
            || $old['program'] === '' || $old['year_section'] === '') {
            $errors[] = 'Please fill in all fields.';
        }
        if (mb_strlen($old['full_name']) > 150 || mb_strlen($old['program']) > 100 || mb_strlen($old['year_section']) > 30) {
            $errors[] = 'One of the fields is too long.';
        }
        if ($old['student_no'] !== '' && !preg_match('/^[A-Za-z0-9\-]{4,30}$/', $old['student_no'])) {
            $errors[] = 'Student number may only contain letters, numbers and dashes (e.g. 2023-00123-ST-0).';
        }
        if ($old['email'] !== '' && (!filter_var($old['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($old['email']) > 190)) {
            $errors[] = 'Please enter a valid email address.';
        }
        $bd = DateTime::createFromFormat('Y-m-d', $old['birthday']);
        if ($old['birthday'] !== '' && (!$bd || $bd->format('Y-m-d') !== $old['birthday'] || $old['birthday'] >= date('Y-m-d'))) {
            $errors[] = 'Please enter a valid birthday.';
        }
        array_push($errors, ...password_errors($pwd));
        if ($pwd !== $pwd2) {
            $errors[] = 'Passwords do not match.';
        }
        if (!$errors) {
            $chk = db()->prepare('SELECT COUNT(*) FROM students WHERE LOWER(student_no) = LOWER(?)');
            $chk->execute([$old['student_no']]);
            if ((int)$chk->fetchColumn() > 0) {
                $errors[] = 'That student number is already registered. Please log in instead.';
            }
            $chkEmail = db()->prepare('SELECT COUNT(*) FROM students WHERE LOWER(email) = ?');
            $chkEmail->execute([$old['email']]);
            if ((int)$chkEmail->fetchColumn() > 0) {
                $errors[] = 'That email address is already registered. Please log in instead.';
            }
        }
        if (!$errors) {
            db()->exec('DELETE FROM signup_otps WHERE expires_at < NOW()');
            $recent = db()->prepare(
                "SELECT EXTRACT(EPOCH FROM (NOW() - last_sent_at)) AS elapsed
                 FROM signup_otps WHERE LOWER(email) = ? ORDER BY last_sent_at DESC LIMIT 1"
            );
            $recent->execute([$old['email']]);
            $elapsed = $recent->fetchColumn();
            if ($elapsed !== false && (float)$elapsed < OTP_RESEND_COOLDOWN_SECONDS) {
                $wait = (int)ceil(OTP_RESEND_COOLDOWN_SECONDS - (float)$elapsed);
                $errors[] = "A verification code was recently sent to this email. Please wait {$wait} second(s) before requesting another.";
            }
        }
        if (!$errors) {
            $payload = json_encode([
                'full_name'     => $old['full_name'],
                'student_no'    => $old['student_no'],
                'email'         => $old['email'],
                'birthday'      => $old['birthday'],
                'program'       => $old['program'],
                'year_section'  => $old['year_section'],
                'password_hash' => password_hash($pwd, PASSWORD_DEFAULT),
            ], JSON_UNESCAPED_UNICODE);

            $otp = generate_otp();
            otp_clear_pending(); // remove any earlier unfinished attempt tied to this browser session

            $otpStmt = db()->prepare(
                'INSERT INTO signup_otps (email, otp_hash, payload, expires_at, last_sent_at) VALUES (?,?,?,?,NOW()) RETURNING id'
            );
            $otpStmt->execute([
                $old['email'],
                password_hash($otp, PASSWORD_DEFAULT),
                $payload,
                date('Y-m-d H:i:s', time() + OTP_TTL_MINUTES * 60),
            ]);
            $_SESSION['signup_otp_id'] = (int)$otpStmt->fetchColumn();

            [$sent, $mailErr] = send_otp_email($old['email'], $old['full_name'], $otp);
            if (!$sent) {
                error_log('VeriScholar OTP mail failed: ' . $mailErr);
                $errors[] = 'We could not send the verification email right now. Please check the email address and try again.';
                otp_clear_pending();
            } else {
                flash('success', 'We sent a 6-digit verification code to ' . $old['email'] . '. Please check your inbox (and Spam folder).');
                redirect('student/auth.php?tab=signup');
            }
        }
        $tab = 'signup';

    /* ---------------- Sign up (step 2: verify the OTP) ---------------- */
    } elseif ($formName === 'verify_otp') {
        $tab  = 'signup';
        $code = trim((string)($_POST['otp'] ?? ''));
        $row  = otp_find_pending();

        if (!$row) {
            $otpErrors[] = 'Your verification code expired or was not found. Please sign up again.';
        } elseif ((int)$row['attempts'] >= OTP_MAX_ATTEMPTS) {
            otp_clear_pending();
            $otpErrors[] = 'Too many incorrect attempts. Please sign up again to receive a new code.';
        } elseif ($code === '' || !password_verify($code, $row['otp_hash'])) {
            $nextAttempts = (int)$row['attempts'] + 1;
            if ($nextAttempts >= OTP_MAX_ATTEMPTS) {
                otp_clear_pending();
                $otpErrors[] = 'Too many incorrect attempts. Please sign up again to receive a new code.';
                $pending = null;
            } else {
                db()->prepare('UPDATE signup_otps SET attempts = ? WHERE id = ?')->execute([$nextAttempts, $row['id']]);
                $left = OTP_MAX_ATTEMPTS - $nextAttempts;
                $otpErrors[] = "Incorrect code. $left attempt(s) left.";
                $pending = otp_find_pending();
            }
        } else {
            $data = json_decode($row['payload'], true);
            try {
                $chk = db()->prepare('SELECT COUNT(*) FROM students WHERE LOWER(student_no) = LOWER(?) OR LOWER(email) = LOWER(?)');
                $chk->execute([$data['student_no'], $data['email']]);
                if ((int)$chk->fetchColumn() > 0) {
                    $otpErrors[] = 'That student number or email was registered by someone else while you were verifying. Please sign up again.';
                    otp_clear_pending();
                } else {
                    db()->prepare(
                        'INSERT INTO students (student_no, full_name, email, birthday, program, year_section, password_hash) VALUES (?,?,?,?,?,?,?)'
                    )->execute([
                        $data['student_no'], $data['full_name'], $data['email'], $data['birthday'],
                        $data['program'], $data['year_section'], $data['password_hash'],
                    ]);
                    otp_clear_pending();
                    flash('success', 'Account created and email verified! Please log in with your student number and password.');
                    redirect('student/auth.php?tab=login');
                }
            } catch (PDOException $ex) {
                $otpErrors[] = 'Could not create your account. Please try again.';
            }
        }

    /* ---------------- Sign up: resend the OTP ---------------- */
    } elseif ($formName === 'resend_otp') {
        $tab = 'signup';
        $row = otp_find_pending();
        if (!$row) {
            $otpErrors[] = 'Your verification session expired. Please sign up again.';
        } else {
            $waited = time() - strtotime($row['last_sent_at']);
            if ($waited < OTP_RESEND_COOLDOWN_SECONDS) {
                $otpErrors[] = 'Please wait ' . (OTP_RESEND_COOLDOWN_SECONDS - $waited) . ' second(s) before requesting a new code.';
            } else {
                $data = json_decode($row['payload'], true);
                $otp  = generate_otp();
                db()->prepare('UPDATE signup_otps SET otp_hash = ?, attempts = 0, expires_at = ?, last_sent_at = NOW() WHERE id = ?')
                    ->execute([password_hash($otp, PASSWORD_DEFAULT), date('Y-m-d H:i:s', time() + OTP_TTL_MINUTES * 60), $row['id']]);
                [$sent, $mailErr] = send_otp_email($data['email'], $data['full_name'], $otp);
                if ($sent) {
                    $otpInfo = 'A new code was sent to ' . $data['email'] . '.';
                } else {
                    error_log('VeriScholar OTP resend failed: ' . $mailErr);
                    $otpErrors[] = 'We could not resend the code right now. Please try again shortly.';
                }
            }
        }
        $pending = otp_find_pending();

    /* ---------------- Sign up: cancel / start over ---------------- */
    } elseif ($formName === 'cancel_signup') {
        otp_clear_pending();
        $pending = null;
        $tab = 'signup';

    /* ---------------- Log in ---------------- */
    } else {
        $no  = trim((string)($_POST['student_no'] ?? ''));
        $pwd = (string)($_POST['password'] ?? '');
        if (login_locked('student', $no)) {
            $loginError = 'Too many failed attempts. Please wait ' . LOGIN_WINDOW_MINUTES . ' minutes and try again.';
        } else {
            $st = db()->prepare('SELECT * FROM students WHERE LOWER(student_no) = LOWER(?) LIMIT 1');
            $st->execute([$no]);
            $user = $st->fetch();
            if ($user && password_verify($pwd, $user['password_hash'])) {
                clear_failed_logins('student', $no);
                session_regenerate_id(true);
                unset($_SESSION['csrf']);
                $_SESSION['student_id'] = (int)$user['id'];
                $next = (string)($_SESSION['after_login'] ?? '');
                unset($_SESSION['after_login']);
                // Only follow paths inside the student area of this site
                if ($next !== '' && str_starts_with($next, BASE_URL . '/student/')) {
                    header('Location: ' . $next);
                    exit;
                }
                redirect('student/home.php');
            }
            record_failed_login('student', $no);
            $loginError = 'Incorrect student number or password.';
        }
        $tab = 'login';
    }
}

$pageTitle = $tab === 'signup' ? 'Create Account' : 'Log In';
$area = 'student';
$nav  = 'login';
require __DIR__ . '/../includes/header.php';
$pwHint    = 'At least 8 characters, with one uppercase letter and two numbers.';
$verifying = ($tab === 'signup' && $pending);
$cardClass = ($tab === 'signup' && !$pending) ? 'auth-card auth-wide' : 'auth-card';
?>
<div class="panel <?= $cardClass ?>">
    <div class="auth-head">
        <img class="logo" src="<?= url('images/PUPLogo.png') ?>" alt="PUP Logo" onerror="this.style.display='none'">
        <?php if ($verifying): ?>
            <h1 class="auth-title">Verify Your Email</h1>
            <p class="auth-sub">We sent a 6-digit code to<br><strong><?= e(json_decode($pending['payload'], true)['email'] ?? '') ?></strong></p>
        <?php elseif ($tab === 'signup'): ?>
            <h1 class="auth-title">Create Student Account</h1>
            <p class="auth-sub">Register once, then apply to any scholarship.</p>
        <?php else: ?>
            <h1 class="auth-title">Student Log In</h1>
            <p class="auth-sub"><?= !empty($_SESSION['after_login']) ? 'Log in to continue with your scholarship application.' : 'Log in with your student number and password.' ?></p>
        <?php endif; ?>
    </div>

    <?php if ($verifying): ?>
    <!-- ======================= OTP VERIFICATION STEP ======================= -->
    <?php if ($otpInfo): ?><div class="alert alert-success small"><?= e($otpInfo) ?></div><?php endif; ?>
    <?php if ($otpErrors): ?>
        <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($otpErrors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>

    <form method="post" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="verify_otp">
        <div class="mb-3">
            <label class="form-label" for="otp">Verification Code</label>
            <input class="form-control form-control-lg text-center" style="letter-spacing:.5em;font-weight:700" id="otp" name="otp"
                   inputmode="numeric" pattern="[0-9]*" maxlength="<?= OTP_LENGTH ?>" autocomplete="one-time-code" required autofocus>
            <div class="form-text">The code expires <?= OTP_TTL_MINUTES ?> minutes after it was sent.</div>
        </div>
        <button class="btn btn-pup w-100">Verify &amp; Create Account</button>
    </form>

    <div class="d-flex gap-2 mt-2">
        <form method="post" class="flex-fill">
            <?= csrf_field() ?>
            <input type="hidden" name="form" value="resend_otp">
            <button class="btn btn-outline-pup btn-sm w-100">Resend Code</button>
        </form>
        <form method="post" class="flex-fill">
            <?= csrf_field() ?>
            <input type="hidden" name="form" value="cancel_signup">
            <button class="btn btn-outline-secondary btn-sm w-100">Use a different email</button>
        </form>
    </div>

    <?php elseif ($tab === 'signup'): ?>
    <!-- ======================= SIGN UP ======================= -->
    <?php if ($errors): ?>
        <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <form method="post" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="signup">
        <div class="row g-3">
            <div class="col-12"><div class="auth-group">Student Information</div></div>
            <div class="col-12">
                <label class="form-label" for="full_name">Full Name</label>
                <input class="form-control" id="full_name" name="full_name" required maxlength="150" value="<?= e($old['full_name']) ?>" placeholder="Juan Dela Cruz">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="student_no">Student Number</label>
                <input class="form-control" id="student_no" name="student_no" required maxlength="30" value="<?= e($old['student_no']) ?>" placeholder="2023-00123-ST-0">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="birthday">Birthday</label>
                <input class="form-control" type="date" id="birthday" name="birthday" required max="<?= date('Y-m-d', strtotime('-1 day')) ?>" value="<?= e($old['birthday']) ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="program">Program</label>
                <input class="form-control" id="program" name="program" required maxlength="100" value="<?= e($old['program']) ?>" placeholder="BSIT">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="year_section">Year and Section</label>
                <input class="form-control" id="year_section" name="year_section" required maxlength="30" value="<?= e($old['year_section']) ?>" placeholder="3-2">
            </div>

            <div class="col-12 mt-4"><div class="auth-group">Account Details</div></div>
            <div class="col-12">
                <label class="form-label" for="email">Email Address</label>
                <input class="form-control" type="email" id="email" name="email" required maxlength="190" value="<?= e($old['email']) ?>" placeholder="juandelacruz@gmail.com">
                <div class="form-text">A 6-digit verification code will be sent to this email.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="password">Password</label>
                <input class="form-control" type="password" id="password" name="password" required autocomplete="new-password">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="password2">Confirm Password</label>
                <input class="form-control" type="password" id="password2" name="password2" required autocomplete="new-password">
            </div>
            <div class="col-12"><div class="form-text mt-0"><?= e($pwHint) ?></div></div>
        </div>
        <button class="btn btn-pup w-100 mt-4">Create Account</button>
    </form>
    <div class="auth-switch">Already have an account? <a href="<?= url('student/auth.php?tab=login') ?>">Log in</a></div>

    <?php else: ?>
    <!-- ======================= LOG IN ======================= -->
    <?php if ($loginError): ?><div class="alert alert-danger py-2"><?= e($loginError) ?></div><?php endif; ?>
    <form method="post" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="form" value="login">
        <div class="mb-3">
            <label class="form-label" for="l_student_no">Student Number</label>
            <input class="form-control" id="l_student_no" name="student_no" required autofocus autocomplete="username"
                   value="<?= e($_POST['student_no'] ?? '') ?>">
        </div>
        <div class="mb-3">
            <label class="form-label" for="l_password">Password</label>
            <input class="form-control" type="password" id="l_password" name="password" required autocomplete="current-password">
        </div>
        <button class="btn btn-pup w-100">Log In</button>
    </form>
    <div class="auth-switch">No account yet? <a href="<?= url('student/auth.php?tab=signup') ?>">Create an account</a></div>
    <?php endif; ?>
</div>
<p class="text-center small mt-3"><a href="<?= url('student/home.php') ?>">&larr; Back to scholarships</a></p>
<?php require __DIR__ . '/../includes/footer.php'; ?>