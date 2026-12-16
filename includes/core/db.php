<?php
declare(strict_types=1);

/**
 * Returns the (username, password) pair for the active PHP session's bare-minimum DB role.
 * @return array{0: string, 1: string}
 */
function db_role_credentials(): array
{
    if (!empty($_SESSION['staff_id'])) {
        if (($_SESSION['staff_role'] ?? 'staff') === 'admin') {
            return [DB_USER, DB_PASS];
        }
        return [
            defined('DB_STAFF_USER') ? DB_STAFF_USER : DB_USER,
            defined('DB_STAFF_PASS') ? DB_STAFF_PASS : DB_PASS,
        ];
    }
    if (!empty($_SESSION['student_id'])) {
        return [
            defined('DB_STUDENT_USER') ? DB_STUDENT_USER : DB_USER,
            defined('DB_STUDENT_PASS') ? DB_STUDENT_PASS : DB_PASS,
        ];
    }
    if (PHP_SAPI === 'cli') {
        return [DB_USER, DB_PASS];
    }
    return [
        defined('DB_GUEST_USER') ? DB_GUEST_USER : DB_USER,
        defined('DB_GUEST_PASS') ? DB_GUEST_PASS : DB_PASS,
    ];
}

/**
 * Builds the PostgreSQL PDO DSN (enables fast read-write failover when multiple nodes are configured).
 */
function db_dsn(): string
{
    $dsn = 'pgsql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME;
    if (str_contains(DB_HOST, ',') || str_contains((string)DB_PORT, ',')) {
        $dsn .= ';target_session_attrs=read-write;connect_timeout=4';
    }
    return $dsn;
}

/**
 * Returns the shared PostgreSQL PDO connection, connecting directly as the session's least-privilege role.
 */
function db(bool $reconnect = false): PDO
{
    static $pdo = null;
    static $connectedUser = null;

    [$user, $pass] = db_role_credentials();

    if ($reconnect || $pdo === null || $connectedUser !== $user) {
        $pdo = null;
        try {
            $pdo = new PDO(
                db_dsn(),
                $user,
                $pass,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
            $connectedUser = $user;
        } catch (PDOException $e) {
            error_log('VeriScholar DB connection failed: ' . $e->getMessage());
            http_response_code(500);
            exit('Database connection failed. Please try again later.' . $e -> getMessage());
        }
    }
    return $pdo;
}

/**
 * Re-aligns the DB connection with the active PHP session's least-privilege role.
 */
function db_sync_role(?PDO $pdo = null): void
{
    db(true);
}
