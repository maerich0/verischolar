<?php
declare(strict_types=1);

/**
 * The applicant record (XLSX) used by "Export Record" and "Submit Applicants to Provider". Document previews are embedded in the Documents sheet.
 */
require_once __DIR__ . '/../services/xlsx_writer.php';

const PREVIEW_MAX_PAGES = 20;
const XLSX_MIME         = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

function preview_dir(): string
{
    return UPLOAD_DIR . 'previews/';
}

function preview_stem(string $stored): string
{
    return pathinfo(basename($stored), PATHINFO_FILENAME);
}

/** @return array{pages: string[], total: int}|null  null when the previews are not complete yet */
function preview_info(string $stored): ?array
{
    $stem = preview_dir() . preview_stem($stored);
    if (!is_file($stem . '.json')) {
        return null;
    }
    $meta  = json_decode((string)file_get_contents($stem . '.json'), true);
    $pages = [];
    for ($i = 1; $i <= (int)($meta['rendered'] ?? 0); $i++) {
        if (!is_file("$stem-$i.jpg")) {
            return null;
        }
        $pages[] = "$stem-$i.jpg";
    }
    return $pages ? ['pages' => $pages, 'total' => (int)($meta['total'] ?? count($pages))] : null;
}

/** Pictures to embed for one document. A JPG/PNG upload can be used as it is if it has no preview. */
function document_pictures(array $doc): array
{
    if (empty($doc['stored_name'])) {
        return ['pages' => [], 'total' => 0];
    }
    if ($info = preview_info($doc['stored_name'])) {
        return $info;
    }
    $path = UPLOAD_DIR . basename($doc['stored_name']);
    if (is_file($path) && in_array(@getimagesize($path)['mime'] ?? '', ['image/jpeg', 'image/png'], true)) {
        return ['pages' => [$path], 'total' => 1];
    }
    return ['pages' => [], 'total' => 0];
}

/** Applicants of one scholarship with their current documents (keyed by lower-case requirement name). */
function applicant_records(int $scholarshipId, string $status = ''): array
{
    $sql    = 'SELECT a.*, st.student_no FROM applications a JOIN students st ON st.id = a.student_id WHERE a.scholarship_id = ?';
    $params = [$scholarshipId];
    if (in_array($status, APPLICATION_STATUSES, true)) {
        $sql .= ' AND a.status = ?';
        $params[] = $status;
    }
    $q = db()->prepare($sql . ' ORDER BY a.full_name, a.id');
    $q->execute($params);
    $apps = [];
    foreach ($q->fetchAll() as $a) {
        $a['docs']            = [];
        $a['needs_fix']       = false;
        $apps[(int)$a['id']] = $a;
    }

    $d = db()->prepare(
        'SELECT d.application_id, d.requirement_name, d.status, f.id AS file_id, f.stored_name, f.mime_type
         FROM application_documents d
         JOIN applications a ON a.id = d.application_id
         JOIN scholarship_requirements sr ON sr.id = d.requirement_id AND sr.is_active = 1
         LEFT JOIN document_files f ON f.document_id = d.id AND f.is_current = 1
         WHERE a.scholarship_id = ? ORDER BY d.id'
    );
    $d->execute([$scholarshipId]);
    foreach ($d->fetchAll() as $doc) {
        $id = (int)$doc['application_id'];
        if (!isset($apps[$id])) {
            continue;
        }
        $apps[$id]['docs'][mb_strtolower(trim($doc['requirement_name']))] = $doc;
        if ($doc['status'] === 'Needs Correction') {
            $apps[$id]['needs_fix'] = true;
        }
    }
    return array_values($apps);
}

/** True only when every currently active requirement has a current file and is verified. */
function applicant_has_complete_requirements(array $app, int $scholarshipId): bool
{
    $requirements = requirements_by_scholarship($scholarshipId)[$scholarshipId] ?? [];
    if (!$requirements) { return false; }
    foreach ($requirements as $r) {
        $key = mb_strtolower(trim((string)$r['name']));
        $doc = $app['docs'][$key] ?? null;
        if (!$doc || ($doc['status'] ?? '') !== 'Verified' || empty($doc['file_id'])) { return false; }
    }
    return true;
}

/** Requirement columns: only currently active scholarship requirements. */
function record_columns(int $scholarshipId, array $apps): array
{
    $cols = [];
    foreach (requirements_by_scholarship($scholarshipId)[$scholarshipId] ?? [] as $r) {
        $cols[mb_strtolower(trim($r['name']))] = $r['name'];
    }
    return $cols;
}

/** Stored as "Street, Barangay, City, Province"; the record shows "Province, City, Barangay, Street". */
function record_address(string $address): string
{
    $p = array_map('trim', explode(',', $address));
    if (count($p) < 4) {
        return $address;
    }
    [$barangay, $city, $province] = array_splice($p, -3);
    return implode(', ', [$province, $city, $barangay, implode(', ', $p)]);
}

/** @return array{0:int,1:int} size in pixels, fitted inside the box without stretching */
function record_fit(string $path, int $maxW, int $maxH): array
{
    [$w, $h] = @getimagesize($path) ?: [$maxW, $maxH];
    $scale = min($maxW / max(1, $w), $maxH / max(1, $h), 1);
    return [max(1, (int)round($w * $scale)), max(1, (int)round($h * $scale))];
}

/** Builds a readable worksheet link label from the applicant surname and requirement name. */
function record_document_link_label(string $fullName, string $requirement): string
{
    $parts = preg_split('/\s+/', trim($fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $surname = $parts ? (string)end($parts) : 'Applicant';
    return $surname . '_' . trim($requirement);
}

/** Writes the workbook: Applicants links internally to full-size document previews on Documents. */
function build_applicant_record(string $path, array $scholarship, array $apps, array $columns): void
{
    // Enforce the completeness rule at the workbook boundary as well as in both callers.
    // This prevents incomplete records or "No current file available" placeholders from ever
    // being written to an exported or provider-submission workbook.
    $scholarshipId = (int)($scholarship['id'] ?? 0);
    if ($scholarshipId > 0) {
        $apps = array_values(array_filter(
            $apps,
            static fn($app) => applicant_has_complete_requirements($app, $scholarshipId)
        ));
    }
    $list = new XlsxSheet('Applicants');
    $view = new XlsxSheet('Documents');
    $view->widths[1] = 105;
    $view->widths[2] = 18;

    $headers = ['No.', 'Student No.', 'Full Name', 'Birthday', 'Address', 'Program, Year and Section', ...array_values($columns)];
    $list->set(1, 1, (string)$scholarship['title'], 1);
    $list->heights[1] = 26;
    $list->merges[]   = 'A1:' . XlsxSheet::ref(1, count($headers));
    $list->set(2, 1, 'Applicant record generated ' . date('F j, Y g:i A') . ' · ' . count($apps) . ' applicant(s). Click a document to view its preview in the Documents tab.', 7);
    foreach ($headers as $i => $h) {
        $list->set(4, $i + 1, $h, 2);
        $list->widths[$i + 1] = [19, 28, 18, 40, 24][$i] ?? 26;
    }
    $list->heights[4] = 32;
    $list->freezeRows = 4;

    $row  = 5;
    $vrow = 1;
    foreach ($apps as $a) {
        $list->set($row, 1, (string)($row - 4), 3);
        $list->set($row, 2, trim((string)($a['student_no'] ?? '')) ?: 'Not provided', 3);
        $list->set($row, 3, (string)$a['full_name'], 3);
        $list->set($row, 4, fmt_date($a['birthday'], 'F d, Y'), 3);
        $list->set($row, 5, record_address((string)$a['address']), 3);
        $list->set($row, 6, trim($a['program'] . ' ' . $a['year_section']), 3);
        $list->heights[$row] = 36;

        $col = 7;
        foreach ($columns as $key => $label) {
            $doc = $a['docs'][$key] ?? null;
            if (!$doc) {
                $list->set($row, $col, 'Not submitted', 3);


            } else {
                $pictures = !empty($doc['stored_name']) ? document_pictures($doc) : ['pages' => [], 'total' => 0];
                $hasFile = !empty($doc['file_id']);
                $firstPreviewRow = $vrow + 1;

                if ($hasFile && !empty($pictures['pages'])) {
                    $list->set($row, $col, record_document_link_label((string)$a['full_name'], (string)$label), 4);
                    // Internal workbook link: never opens a browser or Google Drive.
                    $list->links[XlsxSheet::ref($row, $col)] = "'Documents'!A" . $firstPreviewRow;
                } elseif ($hasFile) {
                    $list->set($row, $col, 'Preview unavailable', 3);
                } else {
                    $list->set($row, $col, '', 3);
                }

                $view->set($vrow, 1, $a['full_name'] . ' — ' . $label, 5);
                $view->set($firstPreviewRow, 1, !empty($pictures['pages'])
                    ? 'Document preview · ' . count($pictures['pages']) . ' page(s) shown'
                    : ($hasFile ? 'Preview unavailable. Export the record again to prepare this document.' : 'No submitted file.'), 6);
                $view->heights[$firstPreviewRow] = 22;

                $imageRow = $firstPreviewRow + 1;
                foreach ($pictures['pages'] as $pageIndex => $imagePath) {
                    [$imgW, $imgH] = record_fit($imagePath, 760, 980);
                    $view->images[] = [$imagePath, 0, $imageRow - 1, $imgW, $imgH, null];
                    $imageRow += max(1, (int)ceil($imgH / 20));
                    $view->set($imageRow + 1, 1, 'Page ' . ($pageIndex + 1) . ' of ' . (int)$pictures['total'], 7);
                    $imageRow += 2;
                }

                $backRow = max($firstPreviewRow + 2, $imageRow + 1);
                $view->set($backRow, 1, '← Back to the applicant list', 6);
                $view->links['A' . $backRow] = "'Applicants'!A" . $row;
                $vrow = $backRow + 3;
            }

            $col++;
        }
        $row++;
    }
    xlsx_write($path, [$list, $view]);
}

/** Estimated size of one applicant's pictures, used to keep each e-mail under Gmail's 25 MB limit. */
function record_weight(array $app): int
{
    return 4096 + (count($app['docs'] ?? []) * 512);
}

function record_filename(string $title, string $suffix = ''): string
{
    $safe = trim((string)preg_replace('/[^A-Za-z0-9]+/', '_', $title), '_');
    return 'applicants_' . ($safe !== '' ? mb_substr($safe, 0, 80) : 'record') . '_' . date('Ymd_His') . $suffix . '.xlsx';
}

/** False when sql/update_status_workflow.sql has not been run on this database yet. */
function status_workflow_installed(): bool
{
    $constraint = db()->query(
        "SELECT COUNT(*) FROM pg_constraint WHERE conrelid = 'applications'::regclass AND contype = 'c'
           AND pg_get_constraintdef(oid) LIKE '%Requirements Verified%'"
    )->fetchColumn();
    $oldTrigger = db()->query(
        "SELECT COUNT(*) FROM pg_proc WHERE proname = 'fn_validate_application_status' AND prosrc NOT LIKE '%Requirements Verified%'"
    )->fetchColumn();
    $record = db()->query(
        "SELECT (SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'applications' AND column_name = 'forwarded_at')
              + (SELECT COUNT(*) FROM information_schema.tables WHERE table_name = 'provider_submissions')"
    )->fetchColumn();
    return (int)$constraint > 0 && (int)$oldTrigger === 0 && (int)$record === 2;
}
