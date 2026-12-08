<?php
require_once __DIR__ . '/../config/config.php';
require_staff();

$sid = (int)($_GET['id'] ?? 0);
$st = db()->prepare('SELECT title FROM scholarships WHERE id = ?');
$st->execute([$sid]);
$title = $st->fetchColumn();
if ($title === false) {
    flash('danger', 'Scholarship not found.');
    redirect('staff/monitor.php');
}

$where  = 'a.scholarship_id = ?';
$params = [$sid];
if (in_array($_GET['status'] ?? '', APPLICATION_STATUSES, true)) {
    $where .= ' AND a.status = ?';
    $params[] = $_GET['status'];
}
$q = db()->prepare(
    "SELECT a.*, st.student_no,
            (SELECT COUNT(*) FROM application_documents d WHERE d.application_id = a.id) AS doc_total,
            (SELECT COUNT(*) FROM application_documents d WHERE d.application_id = a.id AND d.status = 'Verified') AS doc_ok
     FROM applications a JOIN students st ON st.id = a.student_id
     WHERE $where ORDER BY a.submitted_at DESC"
);
$q->execute($params);

$fileSafe = trim((string)preg_replace('/[^A-Za-z0-9]+/', '_', $title), '_');
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="applicants_' . $fileSafe . '_' . date('Ymd_His') . '.csv"');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel opens it correctly
fputcsv($out, ['Student No.', 'Full Name', 'Program', 'Year and Section', 'Applying As', 'Birthday', 'Address', 'Submitted', 'Status', 'Documents Verified']);

// Prefix values that spreadsheets could interpret as formulas
$safe = function ($v) {
    $v = (string)$v;
    return ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) ? "'" . $v : $v;
};
while ($r = $q->fetch()) {
    fputcsv($out, array_map($safe, [
        $r['student_no'], $r['full_name'], $r['program'], $r['year_section'], $r['applicant_type'],
        $r['birthday'], $r['address'], $r['submitted_at'], $r['status'], $r['doc_ok'] . '/' . $r['doc_total'],
    ]));
}
fclose($out);
