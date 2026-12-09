<?php
/**
 * Serves one uploaded file (document_files.id) after checking permissions:
 * OSAS staff may open any document; a student may open only their own.
 * Add &dl=1 to force a download instead of showing the file in the browser.
 */
require_once __DIR__ . '/config/config.php';

// Lightweight per-session rate limit (60 requests / 60s)
$now = time();
$dlWindow = $_SESSION['dl_rate'] ?? ['start' => $now, 'count' => 0];
if ($now - (int)$dlWindow['start'] >= 60) {
    $dlWindow = ['start' => $now, 'count' => 0];
}
$dlWindow['count']++;
$_SESSION['dl_rate'] = $dlWindow;
if ($dlWindow['count'] > 60) {
    http_response_code(429);
    exit('Too many file requests. Please wait a moment and try again.');
}

$id = (int)($_GET['id'] ?? 0);
$st = db()->prepare(
    'SELECT f.*, a.student_id
     FROM document_files f
     JOIN application_documents d ON d.id = f.document_id
     JOIN applications a ON a.id = d.application_id
     WHERE f.id = ?'
);
$st->execute([$id]);
$file = $st->fetch();

$allowed = $file && (current_staff() !== null
    || (student_logged_in() && (int)$_SESSION['student_id'] === (int)$file['student_id']));
if (!$allowed) {
    http_response_code(403);
    exit('You are not allowed to access this file.');
}

$path = UPLOAD_DIR . basename($file['stored_name']);
if (!is_file($path)) {
    http_response_code(404);
    exit('File not found.');
}

$mime = in_array($file['mime_type'], ['application/pdf', 'image/jpeg', 'image/png'], true) ? $file['mime_type'] : 'application/octet-stream';
$name = preg_replace('/[^A-Za-z0-9._ -]/', '_', $file['original_name']);
$disp = (isset($_GET['dl']) || $mime === 'application/octet-stream') ? 'attachment' : 'inline';

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . $disp . '; filename="' . $name . '"');
header('Cache-Control: private, no-store');
readfile($path);
