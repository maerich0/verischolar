<?php
declare(strict_types=1);

/* =====================================================================
 * Core helpers
 * ===================================================================== */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                'pgsql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME,
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
        } catch (PDOException $e) {
            error_log('VeriScholar DB connection failed: ' . $e->getMessage());
            http_response_code(500);
            exit('Database connection failed. Please try again later.' . $e->getMessage());
        }
    }
    return $pdo;
}

function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function url(string $path = ''): string
{
    return BASE_URL . '/' . ltrim($path, '/');
}

function redirect(string $path): never
{
    header('Location: ' . (str_starts_with($path, 'http') ? $path : url($path)));
    exit;
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function get_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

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
    $sent = $_POST['csrf'] ?? '';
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

/** Students only. Remembers the page so the student can continue after logging in. */
function require_student(): array
{
    $me = current_student();
    if (!$me) {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $_SESSION['after_login'] = $_SERVER['REQUEST_URI'] ?? '';
        }
        flash('warning', 'Please log in to continue.');
        redirect('student/auth.php?tab=login');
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
    $st = db()->prepare(
        "SELECT COUNT(*) FROM login_attempts
         WHERE kind = ? AND identifier = ? AND ip = ? AND attempted_at > (NOW() - INTERVAL '" . (int)LOGIN_WINDOW_MINUTES . " minutes')"
    );
    $st->execute([$kind, mb_substr($identifier, 0, 100), $_SERVER['REMOTE_ADDR'] ?? '']);
    return (int)$st->fetchColumn() >= MAX_LOGIN_ATTEMPTS;
}

function record_failed_login(string $kind, string $identifier): void
{
    db()->prepare('INSERT INTO login_attempts (kind, identifier, ip) VALUES (?,?,?)')
        ->execute([$kind, mb_substr($identifier, 0, 100), $_SERVER['REMOTE_ADDR'] ?? '']);
    db()->exec("DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL '1 day')");
}

function clear_failed_logins(string $kind, string $identifier): void
{
    db()->prepare('DELETE FROM login_attempts WHERE kind = ? AND identifier = ? AND ip = ?')
        ->execute([$kind, mb_substr($identifier, 0, 100), $_SERVER['REMOTE_ADDR'] ?? '']);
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

/* =====================================================================
 * Display helpers
 * ===================================================================== */
function status_badge(string $status): string
{
    $map = [
        'Submitted'                    => 'secondary',
        'Under Review'                 => 'info',
        'Action Required'              => 'warning',
        'Requirements Complete'        => 'success',
        'Forwarded to PUP Main Campus' => 'primary',
        'Verified'                     => 'success',
        'Needs Correction'             => 'danger',
    ];
    $cls  = $map[$status] ?? 'secondary';
    $text = in_array($cls, ['warning', 'info'], true) ? ' text-dark' : '';
    return '<span class="badge bg-' . $cls . $text . '">' . e($status) . '</span>';
}

function status_description(string $status): string
{
    return [
        'Submitted'                    => 'OSAS has received your application and documents.',
        'Under Review'                 => 'OSAS personnel are checking your submitted documents.',
        'Action Required'              => 'One or more documents need correction, or OSAS needs additional documents from you.',
        'Requirements Complete'        => 'OSAS has finished checking your requirements. This is not yet a scholarship approval; further validation and decisions are made by the appropriate offices.',
        'Forwarded to PUP Main Campus' => 'OSAS has forwarded your completed requirements to the PUP Main Campus office.',
    ][$status] ?? '';
}

function fmt_date(?string $d, string $format = 'M d, Y'): string
{
    return $d ? date($format, strtotime($d)) : '—';
}

/** Returns null for empty values and for "NA" / "N/A" so they are never shown. */
function optional_text(?string $v): ?string
{
    $v = trim((string)$v);
    if ($v === '') {
        return null;
    }
    $norm = strtolower(str_replace(['/', '.', ' '], '', $v));
    return $norm === 'na' ? null : $v;
}

/** "BSIT 3-2" => ['BSIT', '3-2'] (null when no year/section is present). */
function split_program_section(string $v): ?array
{
    $v = trim((string)preg_replace('/\s+/', ' ', $v));
    if (preg_match('/^(.+?)\s+(\d[\w\-\/]*)$/u', $v, $m)) {
        return [mb_substr($m[1], 0, 100), mb_substr($m[2], 0, 30)];
    }
    return null;
}

/* =====================================================================
 * Scholarship helpers
 * ===================================================================== */
function scholarship_accepting(array $s): bool
{
    return $s['status'] === 'open'
        && ($s['deadline'] >= date('Y-m-d') || (int)($s['reopened'] ?? 0) === 1);
}

function scholarship_closed_reason(array $s): string
{
    if ($s['status'] !== 'open') {
        return 'APPLICATIONS CLOSED';
    }
    return 'DEADLINE PASSED';
}

/** Active requirements grouped by scholarship id: [sid => [ [id,name,file_type], ... ]] */
function requirements_by_scholarship(?int $onlyId = null): array
{
    $sql = 'SELECT id, scholarship_id, name, file_type FROM scholarship_requirements WHERE is_active = 1'
         . ($onlyId ? ' AND scholarship_id = ' . (int)$onlyId : '')
         . ' ORDER BY sort_order, id';
    $out = [];
    foreach (db()->query($sql) as $r) {
        $out[(int)$r['scholarship_id']][] = $r;
    }
    return $out;
}

/** Data handed to the scholarship modal (everything comes from what OSAS entered). */
function scholarship_payload(array $s, array $reqs): array
{
    $accepting = scholarship_accepting($s);
    return [
        'id'            => (int)$s['id'],
        'title'         => $s['title'],
        'provider'      => optional_text($s['provider'] ?? null),
        'description'   => optional_text($s['description'] ?? null),
        'slots'         => (int)$s['slots'],
        'deadline'      => fmt_date($s['deadline'], 'F d, Y'),
        'notes'         => optional_text($s['notes'] ?? null),
        'type_label'    => APPLICANT_TYPES[$s['applicant_type']] ?? '',
        'requirements'  => array_map(
            fn($r) => ['name' => $r['name'], 'format' => FILE_TYPES[$r['file_type']]['label'] ?? ''],
            $reqs
        ),
        'status'        => $s['status'],
        'accepting'     => $accepting,
        'closed_reason' => $accepting ? '' : scholarship_closed_reason($s),
        'apply_url'     => url('student/apply.php?id=' . (int)$s['id']),
        'edit_url'      => url('staff/scholarship_form.php?id=' . (int)$s['id']),
    ];
}

/* =====================================================================
 * File uploads
 * ===================================================================== */
/**
 * Validates one uploaded file against the format OSAS configured ($fileType = 'image' | 'pdf'),
 * checks size, extension and the real MIME type, then stores it under a random name.
 * Throws RuntimeException with a user-friendly message on failure.
 */
function store_upload(array $file, string $label, string $fileType): array
{
    $cfg = FILE_TYPES[$fileType] ?? null;
    if ($cfg === null) {
        throw new RuntimeException("\"$label\" has an invalid file type setting. Please tell OSAS.");
    }
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_NO_FILE) {
        throw new RuntimeException("Please upload a file for \"$label\".");
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new RuntimeException("\"$label\" is larger than " . (MAX_UPLOAD_BYTES / 1048576) . " MB.");
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
        throw new RuntimeException("Upload failed for \"$label\". Please try again.");
    }
    if ((int)$file['size'] > MAX_UPLOAD_BYTES) {
        throw new RuntimeException("\"$label\" is larger than " . (MAX_UPLOAD_BYTES / 1048576) . " MB.");
    }
    if ((int)$file['size'] === 0) {
        throw new RuntimeException("\"$label\" is an empty file.");
    }

    $ext  = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
    $wrong = "\"$label\" must be a " . $cfg['label'] . ' file.';
    if (!in_array($ext, $cfg['ext'], true) || !in_array($mime, $cfg['mime'], true)) {
        throw new RuntimeException($wrong);
    }
    if ($fileType === 'image' && @getimagesize($file['tmp_name']) === false) {
        throw new RuntimeException($wrong);
    }

    if (!is_dir(UPLOAD_DIR)) {
        mkdir(UPLOAD_DIR, 0775, true);
    }
    $stored = bin2hex(random_bytes(16)) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
    if (!move_uploaded_file($file['tmp_name'], UPLOAD_DIR . $stored)) {
        throw new RuntimeException("Could not save the file for \"$label\".");
    }
    return [
        'original' => mb_substr(basename((string)$file['name']), 0, 255),
        'stored'   => $stored,
        'mime'     => $mime,
        'size'     => (int)$file['size'],
    ];
}

function delete_upload(string $stored): void
{
    $path = UPLOAD_DIR . basename($stored);
    if (is_file($path)) {
        @unlink($path);
    }
}

/** Extracts one entry from a multi-file input such as name="doc[12]". */
function uploaded_entry(?array $files, $key): array
{
    return [
        'name'     => $files['name'][$key]     ?? '',
        'tmp_name' => $files['tmp_name'][$key] ?? '',
        'error'    => $files['error'][$key]    ?? UPLOAD_ERR_NO_FILE,
        'size'     => $files['size'][$key]     ?? 0,
    ];
}

/* =====================================================================
 * Notifications and activity (correction history)
 * ===================================================================== */
function notify(int $studentId, ?int $appId, string $type, string $message): void
{
    // 1) In-system notification (shown on the student's My Applications page)
    db()->prepare('INSERT INTO notifications (student_id, application_id, type, message) VALUES (?,?,?,?)')
        ->execute([$studentId, $appId, $type, mb_substr($message, 0, 600)]);

    // 2) Same message by email. A mail problem must never break the staff/student action.
    if (!defined('EMAIL_NOTIFICATIONS_ENABLED') || !EMAIL_NOTIFICATIONS_ENABLED) { return; }
    try {
        $st = db()->prepare('SELECT full_name, email FROM students WHERE id = ?');
        $st->execute([$studentId]);
        $stu = $st->fetch();
        if (!$stu || empty($stu['email'])) { return; }   // older accounts without an email are skipped
        require_once __DIR__ . '/mailer.php';
        [$sent, $err] = send_notification_email($stu['email'], $stu['full_name'], $type, mb_substr($message, 0, 600), $appId);
        if (!$sent) { error_log('VeriScholar notification email failed: ' . $err); }
    } catch (Throwable $ex) {
        error_log('VeriScholar notification email error: ' . $ex->getMessage());
    }
}

function unread_notification_count(int $studentId): int
{
    $st = db()->prepare('SELECT COUNT(*) FROM notifications WHERE student_id = ? AND is_read = 0');
    $st->execute([$studentId]);
    return (int)$st->fetchColumn();
}

function log_activity(int $appId, string $actor, ?int $actorId, string $action, ?string $detail = null): void
{
    db()->prepare('INSERT INTO activity_log (application_id, actor_type, actor_id, action, detail) VALUES (?,?,?,?,?)')
        ->execute([$appId, $actor, $actorId, $action, $detail !== null ? mb_substr($detail, 0, 700) : null]);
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