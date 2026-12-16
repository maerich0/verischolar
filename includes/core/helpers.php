<?php
declare(strict_types=1);

const APP_ASSET_VERSION = '20261215a';

/** Applicants must be at least this old on the day they apply. */
const MIN_APPLICANT_AGE = 18;

/**
 * Age in full years on $on (default: today, Asia/Manila). Uses the complete birthdate,
 * so a student turns 18 exactly on their 18th birthday. Null when the date is not a real YYYY-MM-DD date.
 */
function age_on(string $birthday, ?DateTimeImmutable $on = null): ?int
{
    $bd = DateTimeImmutable::createFromFormat('!Y-m-d', $birthday);   // '!' = midnight, no current time mixed in
    if (!$bd || $bd->format('Y-m-d') !== $birthday) {
        return null;
    }
    $on ??= new DateTimeImmutable('today');
    return $bd > $on ? null : $bd->diff($on)->y;
}

/** Latest birthday that is still old enough today, e.g. 2008-12-11 on 2026-12-11. */
function min_age_cutoff(): string
{
    return (new DateTimeImmutable('today'))->modify('-' . MIN_APPLICANT_AGE . ' years')->format('Y-m-d');
}

/**
 * Fetches a row by primary key from an allowlisted table, or flashes + redirects.
 */
function find_or_404(string $table, int $id, string $redirectTo, string $notFoundMsg = 'Record not found.'): array
{
    $allowed = ['scholarships', 'applications', 'providers'];
    if ($id <= 0 || !in_array($table, $allowed, true)) {
        flash('danger', $notFoundMsg);
        redirect($redirectTo);
    }
    $st = db()->prepare("SELECT * FROM $table WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) {
        flash('danger', $notFoundMsg);
        redirect($redirectTo);
    }
    return $row;
}

/**
 * Finds or creates a provider row by name and returns its ID.
 */
function ensure_provider(string $name): ?int
{
    $name = trim($name);
    if ($name === '') {
        return null;
    }
    $pdo = db();
    $st = $pdo->prepare('SELECT id FROM providers WHERE LOWER(name) = LOWER(?) LIMIT 1');
    $st->execute([$name]);
    $id = $st->fetchColumn();
    if ($id !== false) {
        return (int)$id;
    }
    $ins = $pdo->prepare('INSERT INTO providers (name) VALUES (?) ON CONFLICT (name) DO NOTHING RETURNING id');
    $ins->execute([$name]);
    $newId = $ins->fetchColumn();
    if ($newId !== false) {
        return (int)$newId;
    }
    $st->execute([$name]);
    return ($id = $st->fetchColumn()) !== false ? (int)$id : null;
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

/* =====================================================================
 * Display helpers
 * ===================================================================== */
function status_badge(string $status): string
{
    $map = [
        'Submitted'                    => 'secondary',
        'Under Review'                 => 'info',
        'Requirements Verified'        => 'success',
        'Forwarded to Providers' => 'primary',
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
        'Requirements Verified'        => 'OSAS has verified all your required documents. This is not yet a scholarship approval; further validation and decisions are made by the appropriate offices.',
        'Forwarded to Providers' => 'OSAS has forwarded your application and requirements to the Providers.',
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
    $used = db()->prepare("SELECT COUNT(*) FROM applications WHERE scholarship_id=? AND status IN ('Requirements Verified', 'Forwarded to Providers')");
    $used->execute([(int)$s['id']]);
    $availableSlots = max(0, (int)$s['slots'] - (int)$used->fetchColumn());
    $coverPath = optional_text($s['cover_image'] ?? null);
    return [
        'id'            => (int)$s['id'],
        'title'         => $s['title'],
        'provider'      => optional_text($s['provider'] ?? null),
        'description'   => optional_text($s['description'] ?? null),
        'slots'         => $availableSlots,
        'deadline'      => fmt_date($s['deadline'], 'F d, Y'),
        'notes'         => optional_text($s['notes'] ?? null),
        'type_label'    => APPLICANT_TYPES[$s['applicant_type']] ?? '',
        'cover_image'   => $coverPath ? url($coverPath) : null,
        'cover_pos'     => $s['cover_pos'] ?? '50% 50%',
        'requirements'  => array_map(
            fn($r) => ['name' => $r['name'], 'format' => FILE_TYPES[$r['file_type']]['label'] ?? ''],
            $reqs
        ),
        'status'        => $s['status'],
        'accepting'     => $accepting,
        'closed_reason' => $accepting ? '' : scholarship_closed_reason($s),
        'apply_url'     => url('student/applications/apply.php?id=' . (int)$s['id']),
        'edit_url'      => url('staff/scholarships/scholarship_form.php?id=' . (int)$s['id']),
    ];
}
