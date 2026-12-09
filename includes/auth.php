<?php
declare(strict_types=1);

/* ---------- CSRF ---------- */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $sent = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || !hash_equals($_SESSION['csrf'] ?? '', $sent)) {
        http_response_code(400);
        exit('Invalid or expired form. Please go back, refresh the page and try again.');
    }
}

/* =====================================================================
 * Authentication and role separation
 * ===================================================================== */
function student_logged_in(): bool
{
    return !empty($_SESSION['student_id']);
}

function staff_logged_in(): bool
{
    return !empty($_SESSION['staff_id']);
}

function current_student(): ?array
{
    if (!student_logged_in()) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM students WHERE id = ?');
    $st->execute([$_SESSION['student_id']]);
    $row = $st->fetch();
    if (!$row) {
        unset($_SESSION['student_id']);
        return null;
    }
    return $row;
}

function current_staff(): ?array
{
    if (!staff_logged_in()) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM staff WHERE id = ?');
    $st->execute([$_SESSION['staff_id']]);
    $row = $st->fetch();
    if (!$row || !(int)$row['is_active']) {
        unset($_SESSION['staff_id'], $_SESSION['staff_name']);
        return null;
    }
    return $row;
}

function is_staff_admin(?array $staff = null): bool
{
    $staff ??= current_staff();
    return $staff !== null && ($staff['role'] ?? 'staff') === 'admin';
}

/** Students only. Remembers the page so the student can continue after logging in. */
function require_student(bool $allowPasswordChange = false): array
{
    $me = current_student();
    if (!$me) {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $_SESSION['after_login'] = $_SERVER['REQUEST_URI'] ?? '';
        }
        flash('warning', 'Please log in to continue.');
        redirect('student/auth.php?tab=login');
    }
    if ((int)($me['must_change_password'] ?? 0) === 1 && !$allowPasswordChange) {
        flash('warning', 'For security, please change your temporary password before continuing.');
        redirect('student/profile.php');
    }
    return $me;
}

/** OSAS staff only. $allowPasswordChange lets the account page load while a password change is still pending. */
function require_staff(bool $allowPasswordChange = false): array
{
    $me = current_staff();
    if (!$me) {
        flash('warning', 'Please log in as OSAS staff to continue.');
        redirect('staff/login.php');
    }
    if ((int)$me['must_change_password'] === 1 && !$allowPasswordChange) {
        flash('warning', 'For security, please change the default password before continuing.');
        redirect('staff/account.php');
    }
    return $me;
}

/* ---------- Login throttling ---------- */
function login_locked(string $kind, string $identifier): bool
{
    $idNorm = mb_strtolower(mb_substr(trim($identifier), 0, 100));
    $ip     = $_SERVER['REMOTE_ADDR'] ?? '';
    $win    = (int)LOGIN_WINDOW_MINUTES;

    // Lock per account across IPs (prevents IP-rotation brute force) OR high-volume abuse from one IP
    $st = db()->prepare(
        "SELECT
            SUM(CASE WHEN LOWER(identifier) = ? THEN 1 ELSE 0 END) AS acct_hits,
            SUM(CASE WHEN ip = ? THEN 1 ELSE 0 END) AS ip_hits
         FROM login_attempts
         WHERE kind = ? AND attempted_at > (NOW() - INTERVAL '$win minutes')"
    );
    $st->execute([$idNorm, $ip, $kind]);
    $row = $st->fetch() ?: ['acct_hits' => 0, 'ip_hits' => 0];
    return (int)$row['acct_hits'] >= MAX_LOGIN_ATTEMPTS || (int)$row['ip_hits'] >= (MAX_LOGIN_ATTEMPTS * 4);
}

function record_failed_login(string $kind, string $identifier): void
{
    $idNorm = mb_strtolower(mb_substr(trim($identifier), 0, 100));
    db()->prepare('INSERT INTO login_attempts (kind, identifier, ip) VALUES (?,?,?)')
        ->execute([$kind, $idNorm, $_SERVER['REMOTE_ADDR'] ?? '']);
    db()->exec("DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL '1 day')");
}

function clear_failed_logins(string $kind, string $identifier): void
{
    $idNorm = mb_strtolower(mb_substr(trim($identifier), 0, 100));
    db()->prepare('DELETE FROM login_attempts WHERE kind = ? AND LOWER(identifier) = ? AND ip = ?')
        ->execute([$kind, $idNorm, $_SERVER['REMOTE_ADDR'] ?? '']);
}

/* ---------- Password rule: 8+ chars, 1 uppercase, 2 numbers ---------- */
function password_errors(string $pwd): array
{
    $errs = [];
    if (strlen($pwd) < 8) {
        $errs[] = 'Password must be at least 8 characters.';
    }
    if (!preg_match('/[A-Z]/', $pwd)) {
        $errs[] = 'Password must contain at least one uppercase letter.';
    }
    if ((int)preg_match_all('/\d/', $pwd) < 2) {
        $errs[] = 'Password must contain at least two numbers.';
    }
    return $errs;
}
