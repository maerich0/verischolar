<?php
declare(strict_types=1);

/**
 * CLI helper to create or promote an initial OSAS administrator account.
 * Usage:
 *   php scripts/create_admin.php
 *   php scripts/create_admin.php <username> <full_name> <password>
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../config/config.php';

$username = $argv[1] ?? '';
$fullName = $argv[2] ?? '';
$password = $argv[3] ?? '';

if ($username === '') {
    echo 'OSAS Admin Username: ';
    $username = trim((string)fgets(STDIN));
}
if ($fullName === '') {
    echo 'Full Name: ';
    $fullName = trim((string)fgets(STDIN));
}
if ($password === '') {
    echo 'Password (min 8 chars, upper, lower, digit): ';
    $password = trim((string)fgets(STDIN));
}

if (!preg_match('/^[A-Za-z0-9 _.\-]{3,50}$/', $username)) {
    fwrite(STDERR, "Error: Username must be 3-50 characters (letters, numbers, spaces, . _ -).\n");
    exit(1);
}
if ($fullName === '' || mb_strlen($fullName) > 120) {
    fwrite(STDERR, "Error: Full name is required (max 120 characters).\n");
    exit(1);
}
$pwdErrors = password_errors($password);
if ($pwdErrors) {
    fwrite(STDERR, "Error: " . implode(' ', $pwdErrors) . "\n");
    exit(1);
}

$pdo = db();
$check = $pdo->prepare('SELECT id FROM staff WHERE LOWER(username) = LOWER(?)');
$check->execute([$username]);
if ($check->fetch()) {
    fwrite(STDERR, "Error: Staff username '{$username}' already exists.\n");
    exit(1);
}

$stmt = $pdo->prepare(
    'INSERT INTO staff (username, full_name, role, password_hash, is_active, must_change_password)
     VALUES (?, ?, \'admin\', ?, 1, 0)'
);
$stmt->execute([$username, $fullName, password_hash($password, PASSWORD_DEFAULT)]);

echo "Created OSAS admin account '{$username}'. You can now log in at staff/login.php.\n";
