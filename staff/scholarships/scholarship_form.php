<?php
/**
 * OSAS Staff: add / edit a scholarship.
 *   staff/scholarships/scholarship_form.php        -> add
 *   staff/scholarships/scholarship_form.php?id=3   -> edit
 * The requirement rows use the builder in assets/js/app.js (#req-list, #req-template, #req-add).
 * Requirements that students already submitted documents for are never deleted; removed rows are
 * switched off (is_active = 0) so old applications keep their data.
 */
require_once __DIR__ . '/../../config/config.php';
require_staff();

const COVER_DIR_REL = 'images/covers/';
const COVER_MAX     = 3 * 1024 * 1024;   // 3 MB
const COVER_POS     = [
    '50% 50%' => 'Center',
    '50% 0%'  => 'Top',
    '50% 100%' => 'Bottom',
    '0% 50%'  => 'Left',
    '100% 50%' => 'Right',
];

$id     = (int)($_GET['id'] ?? 0);
$sch    = null;
$errors = [];

if ($id > 0) {
    $sch = find_or_404('scholarships', $id, 'staff/scholarships/home.php', 'Scholarship not found.');
}
$isEdit = $sch !== null;

/* Values shown in the form */
$form = [
    'title'          => $sch['title']          ?? '',
    'provider'       => $sch['provider']       ?? '',
    'description'    => $sch['description']    ?? '',
    'slots'          => $sch['slots']          ?? 1,
    'deadline'       => $sch['deadline']       ?? '',
    'applicant_type' => $sch['applicant_type'] ?? 'New',
    'notes'          => $sch['notes']          ?? '',
    'cover_pos'      => $sch['cover_pos']      ?? '50% 50%',
];
$reqRows = $isEdit ? (requirements_by_scholarship($id)[$id] ?? []) : [];
$reqRows = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'file_type' => $r['file_type']], $reqRows);

/* What students could see before this edit (used to decide whether applicants must be notified) */
$origForm = $form;
$origReqs = $reqRows;

/** Details and requirements that matter to applicants (the cover photo and requirement order do not). */
function scholarship_signature(array $f, array $reqs): string
{
    $reqKeys = array_map(fn($r) => mb_strtolower(trim((string)$r['name'])) . '|' . $r['file_type'], $reqs);
    sort($reqKeys);
    return json_encode([
        trim((string)$f['title']), trim((string)$f['provider']), trim((string)$f['description']),
        (int)$f['slots'], (string)$f['deadline'], (string)$f['applicant_type'], trim((string)$f['notes']), $reqKeys,
    ], JSON_UNESCAPED_UNICODE);
}

/* ---------- Save or Delete ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (($_POST['action'] ?? '') === 'delete_scholarship' && $isEdit) {
        if (!is_staff_admin()) {
            flash('danger', 'Only administrators can delete scholarships.');
            redirect('staff/scholarships/scholarship_form.php?id=' . (int)$sch['id']);
        }
        $appCountQ = db()->prepare('SELECT COUNT(*) FROM applications WHERE scholarship_id = ?');
        $appCountQ->execute([(int)$sch['id']]);
        if ((int)$appCountQ->fetchColumn() > 0) {
            flash('warning', 'This scholarship cannot be deleted because it already has student applications.');
            redirect('staff/scholarships/scholarship_form.php?id=' . (int)$sch['id']);
        }
        db()->prepare('DELETE FROM scholarships WHERE id = ?')->execute([(int)$sch['id']]);
        $oldCover = (string)($sch['cover_image'] ?? '');
        if ($oldCover !== '' && str_starts_with($oldCover, COVER_DIR_REL)) {
            @unlink(__DIR__ . '/../../' . $oldCover);
        }
        flash('success', 'Scholarship "' . $sch['title'] . '" was deleted.');
        redirect('staff/scholarships/home.php');
    }

    foreach (['title', 'provider', 'description', 'deadline', 'notes'] as $k) {
        $form[$k] = trim((string)($_POST[$k] ?? ''));
    }
    $form['slots']          = (string)($_POST['slots'] ?? '');
    $form['applicant_type'] = (string)($_POST['applicant_type'] ?? '');
    $form['cover_pos']      = (string)($_POST['cover_pos'] ?? '50% 50%');
    if (!isset(COVER_POS[$form['cover_pos']])) { $form['cover_pos'] = '50% 50%'; }

    // Requirement rows exactly as submitted (order = sort order)
    $reqRows = [];
    $ids   = (array)($_POST['req_id']   ?? []);
    $names = (array)($_POST['req_name'] ?? []);
    $types = (array)($_POST['req_type'] ?? []);
    foreach ($names as $i => $name) {
        $name = trim((string)$name);
        if ($name === '') { continue; }
        $reqRows[] = [
            'id'        => (int)($ids[$i] ?? 0),
            'name'      => mb_substr($name, 0, 150),
            'file_type' => (string)($types[$i] ?? 'pdf'),
        ];
    }

    // For this category, staff type only the municipality; the full title is built here
    $isLgu = $form['provider'] === 'Local Government Scholarship';
    if ($isLgu && $form['title'] !== '') {
        $town = preg_replace('/^Local Government Scholarship\s*[-–—]\s*/iu', '', $form['title']);
        $form['title'] = 'Local Government Scholarship - ' . $town;
    }

    /* Validation */
    if ($form['title'] === '' || mb_strlen($form['title']) > 150)        { $errors[] = 'Please enter the scholarship title (up to 150 characters).'; }
    if ($form['provider'] === '')                                        { $errors[] = 'Please select a scholarship category (or add a new one with the + button).'; }
    elseif (mb_strlen($form['provider']) > 150)                          { $errors[] = 'Category name is too long (150 characters max).'; }
    if (mb_strlen($form['description']) > 5000)                          { $errors[] = 'Description is too long.'; }
    if (mb_strlen($form['notes']) > 5000)                                { $errors[] = 'Additional notes are too long.'; }
    if (!ctype_digit($form['slots']) || (int)$form['slots'] < 1 || (int)$form['slots'] > 100000) { $errors[] = 'Available slots must be a whole number of at least 1.'; }
    $dt = DateTime::createFromFormat('Y-m-d', $form['deadline']);
    if (!$dt || $dt->format('Y-m-d') !== $form['deadline'])              { $errors[] = 'Please choose a valid application deadline.'; }
    if (!isset(APPLICANT_TYPES[$form['applicant_type']]))                { $errors[] = 'Please choose who the scholarship is open to.'; }
    if (!$reqRows)                                                       { $errors[] = 'Add at least one requirement.'; }
    foreach ($reqRows as $r) {
        if (!isset(FILE_TYPES[$r['file_type']])) { $errors[] = 'Choose a valid file format for "' . $r['name'] . '".'; }
    }

    /* Cover image (optional) */
    $newCover    = null;                                   // relative path of an uploaded file
    $oldCover    = (string)($sch['cover_image'] ?? '');
    $removeCover = !empty($_POST['remove_cover']);
    $file        = $_FILES['cover'] ?? null;
    if (!$errors && $file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'The cover image could not be uploaded. Please try again.';
        } elseif ($file['size'] > COVER_MAX) {
            $errors[] = 'The cover image must be 3 MB or smaller.';
        } else {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            $exts = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            if (!isset($exts[$mime])) {
                $errors[] = 'The cover image must be a JPG, PNG or WEBP file.';
            } else {
                $dir = __DIR__ . '/../../' . COVER_DIR_REL;
                if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
                    $errors[] = 'Could not create the covers folder (images/covers).';
                } else {
                    $fname = 'cover_' . bin2hex(random_bytes(8)) . '.' . $exts[$mime];
                    if (move_uploaded_file($file['tmp_name'], $dir . $fname)) {
                        $newCover = COVER_DIR_REL . $fname;
                    } else {
                        $errors[] = 'Could not save the cover image.';
                    }
                }
            }
        }
    }

    /* Database */
    if (!$errors) {
        $pdo = db();
        try {
            $pdo->beginTransaction();

            $cover = $oldCover;
            if ($newCover !== null) { $cover = $newCover; }
            elseif ($removeCover)   { $cover = ''; }
            $coverVal = $cover !== '' ? $cover : null;

            $providerId = ensure_provider($form['provider']);

            if ($isEdit) {
                $pdo->prepare(
                    'UPDATE scholarships SET title=?, provider_id=?, provider=?, description=?, slots=?, deadline=?, applicant_type=?, notes=?, cover_image=?, cover_pos=? WHERE id=?'
                )->execute([
                    $form['title'], $providerId, $form['provider'] ?: null, $form['description'] ?: null, (int)$form['slots'], $form['deadline'],
                    $form['applicant_type'], $form['notes'] ?: null, $coverVal, $form['cover_pos'], $id,
                ]);
                $sid = $id;
            } else {
                $insSch = $pdo->prepare(
                    "INSERT INTO scholarships (title, provider_id, provider, description, slots, deadline, applicant_type, notes, cover_image, cover_pos, status, reopened, created_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?, 'open', 0, NOW()) RETURNING id"
                );
                $insSch->execute([
                    $form['title'], $providerId, $form['provider'] ?: null, $form['description'] ?: null, (int)$form['slots'], $form['deadline'],
                    $form['applicant_type'], $form['notes'] ?: null, $coverVal, $form['cover_pos'],
                ]);
                $sid = (int)$insSch->fetchColumn();
            }

            /* Requirements: update kept rows, insert new rows, switch off removed rows */
            $own = $pdo->prepare('SELECT id FROM scholarship_requirements WHERE scholarship_id = ? AND is_active = 1');
            $own->execute([$sid]);
            $activeIds = array_map('intval', $own->fetchAll(PDO::FETCH_COLUMN));

            $upd = $pdo->prepare('UPDATE scholarship_requirements SET name=?, file_type=?, sort_order=? WHERE id=? AND scholarship_id=?');
            $ins = $pdo->prepare('INSERT INTO scholarship_requirements (scholarship_id, name, file_type, sort_order, is_active) VALUES (?,?,?,?,1) RETURNING id');
            $keep = [];
            $newRequirementRows = [];
            foreach ($reqRows as $i => $r) {
                if ($r['id'] > 0 && in_array($r['id'], $activeIds, true)) {
                    $upd->execute([$r['name'], $r['file_type'], $i + 1, $r['id'], $sid]);
                    $keep[] = $r['id'];
                } else {
                    $ins->execute([$sid, $r['name'], $r['file_type'], $i + 1]);
                    $newRequirementRows[] = [
                        'id' => (int)$ins->fetchColumn(),
                        'name' => $r['name'],
                        'file_type' => $r['file_type'],
                    ];
                }
            }
            $drop = array_diff($activeIds, $keep);
            if ($drop) {
                $in = implode(',', array_fill(0, count($drop), '?'));
                $pdo->prepare("UPDATE scholarship_requirements SET is_active = 0 WHERE scholarship_id = ? AND id IN ($in)")
                    ->execute([$sid, ...array_values($drop)]);
            }

            // Keep non-forwarded application document rows synchronized with active requirement edits.
            // Forwarded applications are immutable: their submitted document snapshot must remain unchanged.
            foreach ($reqRows as $editedReq) {
                $reqId = (int)($editedReq['id'] ?? 0);
                if ($reqId < 1) { continue; }
                $prior = null;
                foreach ($origReqs as $oldReq) { if ((int)$oldReq['id'] === $reqId) { $prior = $oldReq; break; } }
                if (!$prior) { continue; }
                $formatChanged = (string)$prior['file_type'] !== (string)$editedReq['file_type'];
                if ($formatChanged) {
                    $docUpdate = $pdo->prepare("UPDATE application_documents d
                        SET requirement_name = ?, file_type = ?, status = 'Needs Correction',
                            staff_comment = 'The accepted file format for this requirement was updated by OSAS. Please upload a file in the new format.'
                        FROM applications a
                        WHERE a.id = d.application_id
                          AND a.status IS DISTINCT FROM 'Forwarded to Providers'
                          AND d.requirement_id = ?");
                    $docUpdate->execute([$editedReq['name'], $editedReq['file_type'], $reqId]);

                    $pdo->prepare("UPDATE applications a
                        SET status = 'Under Review', resubmission_requested_at = CURRENT_TIMESTAMP, resubmission_completed_at = NULL
                        WHERE a.status IS DISTINCT FROM 'Forwarded to Providers'
                          AND EXISTS (
                              SELECT 1 FROM application_documents d
                              WHERE d.application_id = a.id
                                AND d.requirement_id = ?
                                AND d.status = 'Needs Correction'
                          )")->execute([$reqId]);
                } else {
                    $docUpdate = $pdo->prepare("UPDATE application_documents d
                        SET requirement_name = ?, file_type = ?
                        FROM applications a
                        WHERE a.id = d.application_id
                          AND a.status IS DISTINCT FROM 'Forwarded to Providers'
                          AND d.requirement_id = ?");
                    $docUpdate->execute([$editedReq['name'], $editedReq['file_type'], $reqId]);
                }
            }

            // Add newly created requirements to applications that were already submitted.
            // They appear in the student's existing resubmission panel and require an upload.
            $applicantsToNotify = [];
            if ($isEdit && $newRequirementRows) {
                // New requirements are requested only from applications that have not
                // already been forwarded to Providers. Forwarded applications stay locked.
                $apps = $pdo->prepare("SELECT id, student_id FROM applications WHERE scholarship_id = ? AND status <> 'Forwarded to Providers' ORDER BY id");
                $apps->execute([$sid]);
                $addDoc = $pdo->prepare("
                    INSERT INTO application_documents
                        (application_id, requirement_id, requirement_name, file_type, status, staff_comment)
                    SELECT ?, ?, ?, ?, 'Needs Correction', ?
                    WHERE NOT EXISTS (
                        SELECT 1 FROM application_documents
                        WHERE application_id = ? AND requirement_id = ?
                    )
                ");
                foreach ($apps->fetchAll() as $applicant) {
                    $addedNames = [];
                    foreach ($newRequirementRows as $newReq) {
                        $comment = 'New requirement added by OSAS. Please attach the required file here.';
                        $addDoc->execute([
                            (int)$applicant['id'], $newReq['id'], $newReq['name'], $newReq['file_type'], $comment,
                            (int)$applicant['id'], $newReq['id'],
                        ]);
                        if ($addDoc->rowCount() > 0) {
                            $addedNames[] = $newReq['name'];
                        }
                    }
                    if ($addedNames) {
                        $pdo->prepare("UPDATE applications SET status='Under Review', resubmission_requested_at=CURRENT_TIMESTAMP, resubmission_completed_at=NULL WHERE id=?")
                            ->execute([(int)$applicant['id']]);
                        $detail = 'OSAS added new requirement(s): ' . implode(', ', $addedNames) . '. Student was asked to attach the required files.';
                        $pdo->prepare("INSERT INTO activity_log (application_id, actor_type, actor_id, action, detail) VALUES (?, 'staff', ?, 'new_requirements_added', ?)")
                            ->execute([(int)$applicant['id'], (int)($_SESSION['staff_id'] ?? 0) ?: null, $detail]);
                        $applicantsToNotify[] = [
                            'application_id' => (int)$applicant['id'],
                            'student_id' => (int)$applicant['student_id'],
                            'names' => $addedNames,
                        ];
                    }
                }
            }

            $pdo->commit();

            // Describe every requirement change (addition, removal, rename, or accepted-format change).
            $requirementChanges = [];
            $submittedById = [];
            foreach ($reqRows as $submittedReq) { if (!empty($submittedReq['id'])) { $submittedById[(int)$submittedReq['id']] = $submittedReq; } }
            foreach ($origReqs as $oldReq) {
                $oldId = (int)$oldReq['id'];
                if (!isset($submittedById[$oldId])) {
                    $requirementChanges[] = 'Removed: ' . $oldReq['name'];
                    continue;
                }
                $newReq = $submittedById[$oldId];
                if ((string)$oldReq['name'] !== (string)$newReq['name'] || (string)$oldReq['file_type'] !== (string)$newReq['file_type']) {
                    $parts = [];
                    if ((string)$oldReq['name'] !== (string)$newReq['name']) { $parts[] = 'name changed from “' . $oldReq['name'] . '” to “' . $newReq['name'] . '”'; }
                    if ((string)$oldReq['file_type'] !== (string)$newReq['file_type']) { $parts[] = 'accepted format changed from ' . strtoupper((string)$oldReq['file_type']) . ' to ' . strtoupper((string)$newReq['file_type']); }
                    $requirementChanges[] = 'Updated: ' . implode('; ', $parts);
                }
            }
            foreach ($newRequirementRows as $newReq) { $requirementChanges[] = 'Added: ' . $newReq['name'] . ' (' . strtoupper((string)$newReq['file_type']) . ')'; }

            // Remove the replaced / removed cover file only after the save succeeded
            if ($oldCover !== '' && $oldCover !== $cover && str_starts_with($oldCover, COVER_DIR_REL)) {
                @unlink(__DIR__ . '/../../' . $oldCover);
            }
            $msg = $isEdit ? 'Scholarship updated.' : 'Scholarship added.';
            // Applicants of THIS scholarship are told only when something they care about really changed
            if ($applicantsToNotify) {
                $notified = 0;
                $pdo->beginTransaction();
                foreach ($applicantsToNotify as $target) {
                    $list = implode(', ', $target['names']);
                    $providerName = trim((string)$form['provider']);
                    if ($providerName === '') {
                        $providerName = 'The scholarship provider';
                    }
                    $changeList = $requirementChanges ? implode("\n- ", $requirementChanges) : ('Added: ' . $list);
                    $notice = 'Requirements updated for scholarship ‘' . $form['title'] . '’ (' . $providerName . '): ' . $changeList
                        . '. Please open My Applications and review the updated requirements. Upload a replacement only if the system marks a document for resubmission.';
                    $emailMessage = 'Scholarship: ' . $form['title'] . "\nCategory / Provider: " . $providerName . "\nRequirement changes:\n- " . $changeList . "\nPlease sign in to VeriScholar and review your My Applications page.";
                    try {
                        notify(
                            $target['student_id'],
                            $target['application_id'],
                            'need_resubmission',
                            $notice,
                            'New requirement for ' . $form['title'],
                            null,
                            null,
                            $emailMessage
                        );
                        $notified++;
                    } catch (Throwable $notifyError) {
                        error_log('VeriScholar new requirement notification failed: ' . $notifyError->getMessage());
                    }
                }
                if ($pdo->inTransaction()) { $pdo->commit(); }
                if ($notified > 0) {
                    $msg .= " $notified applicant(s) were notified about the new requirement(s).";
                }
            } elseif ($isEdit && scholarship_signature($origForm, $origReqs) !== scholarship_signature($form, $reqRows)) {
                $notified = notify_scholarship_update($sid, $form['title'], $requirementChanges);
                if ($notified > 0) {
                    $msg .= " $notified applicant(s) were notified of the update.";
                }
            }
            flash('success', $msg);
            redirect('staff/scholarships/home.php');
        } catch (PDOException $ex) {
            error_log('VeriScholar scholarship save failed: ' . $ex->getMessage());
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($newCover !== null) { @unlink(__DIR__ . '/../../' . $newCover); }
            $errors[] = 'Could not save the scholarship. Please try again.';
        }
    } elseif ($newCover !== null) {
        @unlink(__DIR__ . '/../../' . $newCover);
    }
}

$currentCover = (string)($sch['cover_image'] ?? '');

$pageTitle = $isEdit ? 'Edit Scholarship' : 'Add Scholarship';
$area = 'staff';
$nav  = 'home';
require __DIR__ . '/../../includes/layout/header.php';

/** One requirement row (also used for the JS template). */
function req_row_html(array $r = []): string
{
    $name = e($r['name'] ?? '');
    $type = $r['file_type'] ?? 'pdf';
    $html  = '<div class="req-row">';
    $html .= '<span class="req-handle" title="Drag to reorder" aria-label="Drag to reorder"><i class="bi bi-grip-vertical"></i></span>';
    $html .= '<span class="req-num">1</span>';
    $html .= '<input type="hidden" name="req_id[]" value="' . (int)($r['id'] ?? 0) . '">';
    $html .= '<input type="text" class="form-control" name="req_name[]" maxlength="150" placeholder="Requirement (e.g. Certificate of Registration)" value="' . $name . '">';
    $html .= '<select class="form-select req-type" name="req_type[]" aria-label="File format">';
    foreach (FILE_TYPES as $k => $ft) {
        $html .= '<option value="' . e($k) . '"' . ($k === $type ? ' selected' : '') . '>' . e($ft['label']) . '</option>';
    }
    $html .= '</select>';
    $html .= '<span class="req-actions">'
          . '<button type="button" class="btn btn-sm btn-outline-danger" data-act="remove" title="Remove" aria-label="Remove"><i class="bi bi-trash"></i></button>'
          . '</span></div>';
    return $html;
}

$providers = db()->query("SELECT name FROM providers ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
if ($form['provider'] !== '' && !in_array($form['provider'], $providers, true)) { $providers[] = $form['provider']; }
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= url('staff/scholarships/home.php') ?>">Home</a></li>
        <li class="breadcrumb-item active"><?= $isEdit ? 'Edit Scholarship' : 'Add Scholarship' ?></li>
    </ol>
</nav>

<div class="panel">
    <h1 class="h4 page-title mb-3"><?= $isEdit ? 'Edit Scholarship' : 'Add Scholarship' ?></h1>

    <?php if ($errors): ?>
        <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data" novalidate>
        <?= csrf_field() ?>

        <h2 class="h6 fw-bold text-uppercase text-muted">Scholarship Details</h2>
        <div class="row g-3 mb-4">
            <div class="col-md-6">
                <label class="form-label" for="title" id="title-label">Title</label>
                <input class="form-control" id="title" name="title" required maxlength="150" value="<?= e($form['provider'] === 'Local Government Scholarship' ? preg_replace('/^Local Government Scholarship\s*[-–—]\s*/iu', '', $form['title']) : $form['title']) ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="provider">Select Scholarship Category</label>
                <div class="input-group">
                    <select class="form-select" id="provider" name="provider" required>
                        <option value="">-- Select category --</option>
                        <?php foreach ($providers as $p): ?>
                            <option value="<?= e($p) ?>" <?= $form['provider'] === $p ? 'selected' : '' ?>><?= e($p) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" class="btn btn-outline-pup" id="cat-add" title="Add a new category" aria-label="Add a new category"><i class="bi bi-plus-lg"></i></button>
                </div>
                <div class="form-text">No fitting category yet? Click + to add one.</div>
            </div>
            <div class="col-12">
                <label class="form-label" for="description">Description / Benefits</label>
                <textarea class="form-control" id="description" name="description" rows="4" maxlength="5000"><?= e($form['description']) ?></textarea>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="slots">Available Slots</label>
                <input class="form-control" type="number" id="slots" name="slots" min="1" max="100000" required value="<?= e((string)$form['slots']) ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="deadline">Application Deadline</label>
                <input class="form-control" type="date" id="deadline" name="deadline" required value="<?= e($form['deadline']) ?>">
            </div>
            <div class="col-md-5">
                <label class="form-label" for="applicant_type">Open To</label>
                <select class="form-select" id="applicant_type" name="applicant_type" required>
                    <?php foreach (APPLICANT_TYPES as $k => $label): ?>
                        <option value="<?= e($k) ?>" <?= $form['applicant_type'] === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12">
                <label class="form-label" for="notes">Additional Notes</label>
                <textarea class="form-control" id="notes" name="notes" rows="3" maxlength="5000"><?= e($form['notes']) ?></textarea>
            </div>
        </div>

        <h2 class="h6 fw-bold text-uppercase text-muted">Cover Photo (optional)</h2>
        <div class="row g-3 mb-4 align-items-start">
            <?php if ($currentCover !== ''): ?>
            <div class="col-md-3">
                <img src="<?= e(url($currentCover)) ?>" alt="Current cover" class="img-fluid rounded border" style="object-fit:cover;width:100%;height:110px;object-position:<?= e($form['cover_pos']) ?>">
                <div class="form-check mt-2">
                    <input class="form-check-input" type="checkbox" id="remove_cover" name="remove_cover" value="1">
                    <label class="form-check-label small" for="remove_cover">Remove current photo</label>
                </div>
            </div>
            <?php endif; ?>
            <div class="col-md-9">
                <label class="form-label" for="cover"><?= $currentCover !== '' ? 'Replace photo' : 'Upload photo' ?></label>
                <input class="form-control" type="file" id="cover" name="cover" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                <div class="form-text">JPG, PNG or WEBP. If empty, the provider's photo is used.</div>

                <div id="cover-chosen" class="d-none mt-3 d-flex align-items-center gap-3">
                    <img id="cover-thumb" alt="Cropped cover" class="rounded border" style="width:180px;aspect-ratio:3/2;object-fit:cover">
                    <div>
                        <div class="small text-success mb-1"><i class="bi bi-check-circle"></i> Cropped and ready. It will be saved when you click Save.</div>
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="cover-adjust">Adjust again</button>
                    </div>
                </div>
            </div>
        </div>

        <h2 class="h6 fw-bold text-uppercase text-muted">Requirements</h2>
        <p class="small text-muted">Students upload one file per requirement, in the format you choose. Drag the handle (⋮⋮) to change the order.</p>
        <div id="req-list">
            <?php foreach ($reqRows as $r) { echo req_row_html($r); } ?>
        </div>
        <template id="req-template"><?= req_row_html() ?></template>
        <button type="button" class="btn btn-outline-pup btn-sm mt-1" id="req-add"><i class="bi bi-plus-lg"></i> Add requirement</button>
        <?php if ($isEdit): ?>
            <div class="form-text mt-2">Removing a requirement only hides it from new applications. Documents already submitted stay on file.</div>
        <?php endif; ?>

        <div class="d-flex flex-wrap gap-2 mt-4">
            <button class="btn btn-pup btn-lg px-5"><?= $isEdit ? 'SAVE CHANGES' : 'ADD SCHOLARSHIP' ?></button>
            <a class="btn btn-outline-secondary btn-lg" href="<?= url('staff/scholarships/home.php') ?>">Cancel</a>
            <?php if ($isEdit && is_staff_admin()): ?>
            <button type="submit" name="action" value="delete_scholarship" formnovalidate
                    class="btn btn-outline-danger btn-lg ms-auto"
                    data-confirm="Delete scholarship ‘<?= e($sch['title']) ?>’? This is allowed only when it has no student applications.">
                <i class="bi bi-trash"></i> Delete Scholarship
            </button>
            <?php endif; ?>
        </div>
    </form>
</div>
<!-- Cover photo cropper (floating popup) -->
<div class="modal fade" id="cropModal" tabindex="-1" aria-labelledby="crop-title" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header modal-pup">
                <h2 class="modal-title h5" id="crop-title">Adjust cover photo</h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="small text-muted mb-2">Drag the photo to position it and use the slider to zoom. Only the part inside the frame will be used.</div>
                <div id="crop-frame" style="position:relative;width:100%;aspect-ratio:3/2;overflow:hidden;background:#222;border:2px solid #7a1f1f;border-radius:6px;cursor:grab;touch-action:none;user-select:none">
                    <img id="crop-img" alt="" draggable="false" style="position:absolute;left:0;top:0;max-width:none;transform-origin:0 0;pointer-events:none">
                </div>
                <div class="d-flex align-items-center gap-2 mt-3">
                    <i class="bi bi-zoom-out"></i>
                    <input type="range" class="form-range" id="crop-zoom" min="1" max="3" step="0.01" value="1" aria-label="Zoom">
                    <i class="bi bi-zoom-in"></i>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-pup px-4" id="crop-apply">Apply</button>
            </div>
        </div>
    </div>
</div>
<!-- Add a new category -->
<div class="modal fade" id="catModal" tabindex="-1" aria-labelledby="cat-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header modal-pup">
                <h2 class="modal-title h5" id="cat-title">Add Scholarship Category</h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label" for="cat-name">Category name</label>
                <input class="form-control" id="cat-name" maxlength="150" placeholder="e.g. Provincial Government of Batangas" autocomplete="off">
                <div class="form-text">Use the full name of the provider. It becomes a new tab on the home page once a scholarship is saved under it.</div>
                <div class="small text-danger mt-2 d-none" id="cat-error"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-pup px-4" id="cat-save">Add</button>
            </div>
        </div>
    </div>
</div>
<?php
$extraScripts = '<script src="' . e(url('assets/js/scholarship_form.js')) . '?v=' . filemtime(__DIR__ . '/../../assets/js/scholarship_form.js') . '"></script>';
$extraScripts .= '<script>(function () { var c = document.getElementById("provider"), l = document.getElementById("title-label"); function f() { l.textContent = c.value === "Local Government Scholarship" ? "Municipality" : "Title"; } c.addEventListener("change", f); document.addEventListener("click", function () { setTimeout(f, 0); }); f(); })();</script>';
if (!$isEdit && !$reqRows) {
    $extraScripts .= '<script>document.addEventListener("DOMContentLoaded", function () { var b = document.getElementById("req-add"); if (b && !document.querySelector("#req-list .req-row")) { b.click(); document.activeElement && document.activeElement.blur(); } });</script>';
}
require __DIR__ . '/../../includes/layout/footer.php'; ?>