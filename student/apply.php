<?php
require_once __DIR__ . '/../config/config.php';
$me  = require_student();
$sid = (int)$me['id'];
$id  = (int)($_GET['id'] ?? 0);

$st = db()->prepare('SELECT * FROM scholarships WHERE id = ?');
$st->execute([$id]);
$sch = $st->fetch();
if (!$sch) {
    flash('danger', 'Scholarship not found.');
    redirect('student/home.php');
}

// Already applied? Go to the existing application.
$ex = db()->prepare('SELECT id FROM applications WHERE student_id = ? AND scholarship_id = ?');
$ex->execute([$sid, $id]);
if ($existing = $ex->fetchColumn()) {
    flash('info', 'You have already applied for this scholarship. You can track it here.');
    redirect('student/application.php?id=' . $existing);
}
if (!scholarship_accepting($sch)) {
    flash('warning', 'This scholarship is no longer accepting applications.');
    redirect('student/home.php');
}

$requirements = requirements_by_scholarship($id)[$id] ?? [];

$form = [
    'full_name'       => $me['full_name'],
    'birthday'        => $me['birthday'],
    'address'         => (string)($me['address'] ?? ''),
    'program_section' => trim($me['program'] . ' ' . $me['year_section']),
    'applicant_type'  => $sch['applicant_type'] === 'Both' ? '' : $sch['applicant_type'],
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach (['full_name', 'address', 'program_section', 'birthday'] as $k) {
        $form[$k] = trim((string)($_POST[$k] ?? ''));
    }
    if ($sch['applicant_type'] === 'Both') {
        $form['applicant_type'] = (string)($_POST['applicant_type'] ?? '');
    }

    // Re-check the deadline at the moment of submission
    if (!scholarship_accepting($sch)) {
        flash('warning', 'The deadline has passed or applications were closed. Your application was not submitted.');
        redirect('student/home.php');
    }

    // 1. Student information
    if ($form['full_name'] === '' || mb_strlen($form['full_name']) > 150) { $errors[] = 'Please enter your full name.'; }
    $bd = DateTime::createFromFormat('Y-m-d', $form['birthday']);
    if (!$bd || $bd->format('Y-m-d') !== $form['birthday'] || $form['birthday'] >= date('Y-m-d')) { $errors[] = 'Please enter a valid birthday.'; }
    if ($form['address'] === '' || mb_strlen($form['address']) > 255) { $errors[] = 'Please enter your address.'; }
    $ps = split_program_section($form['program_section']);
    if ($ps === null) { $errors[] = 'Please enter your program, year and section (example: BSIT 3-2).'; }
    if (!in_array($form['applicant_type'], ['New', 'Existing'], true)) { $errors[] = 'Please choose whether you are a new applicant or an existing scholar.'; }

    // 2. Documents - every requirement must have a valid file in the format OSAS configured
    $saved = [];
    foreach ($requirements as $r) {
        try {
            $saved[(int)$r['id']] = store_upload(uploaded_entry($_FILES['doc'] ?? null, $r['id']), $r['name'], $r['file_type']);
        } catch (RuntimeException $ex2) {
            $errors[] = $ex2->getMessage();
        }
    }

    if (!$errors && $requirements) {
        $pdo = db();
        try {
            $pdo->beginTransaction();
            $insApp = $pdo->prepare(
                'INSERT INTO applications (student_id, scholarship_id, applicant_type, full_name, birthday, address, program, year_section)
                 VALUES (?,?,?,?,?,?,?,?) RETURNING id'
            );
            $insApp->execute([$sid, $id, $form['applicant_type'], $form['full_name'], $form['birthday'], $form['address'], $ps[0], $ps[1]]);
            $appId = (int)$insApp->fetchColumn();

            $insDoc  = $pdo->prepare('INSERT INTO application_documents (application_id, requirement_id, requirement_name, file_type) VALUES (?,?,?,?) RETURNING id');
            $insFile = $pdo->prepare('INSERT INTO document_files (document_id, version_no, original_name, stored_name, mime_type, size_bytes) VALUES (?,?,?,?,?,?)');
            foreach ($requirements as $r) {
                $f = $saved[(int)$r['id']];
                $insDoc->execute([$appId, $r['id'], $r['name'], $r['file_type']]);
                $docId = (int)$insDoc->fetchColumn();
                $insFile->execute([$docId, 1, $f['original'], $f['stored'], $f['mime'], $f['size']]);
            }
            if (($me['address'] ?? '') === '') {
                $pdo->prepare('UPDATE students SET address = ? WHERE id = ?')->execute([$form['address'], $sid]);
            }
            log_activity($appId, 'student', $sid, 'submitted', 'Application submitted with ' . count($requirements) . ' document(s).');
            notify($sid, $appId, 'received', status_notification('Submitted', $sch['title'])[1]);
            $pdo->commit();

            flash('success', 'Your scholarship application has been successfully submitted. You can monitor its progress through your My Applications page.');
            redirect('student/my_applications.php');
        } catch (PDOException $ex2) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $errors[] = 'Something went wrong while saving your application. Please try again.';
        }
    }
    // Validation or save failed: remove files that were stored during this attempt
    foreach ($saved as $f) { delete_upload($f['stored']); }
    if ($errors) { $errors[] = 'Please attach your files again before submitting.'; }
}

$pageTitle = 'Application Form';
$area = 'student';
$nav  = 'home';
require __DIR__ . '/../includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= url('student/home.php') ?>">Home</a></li>
        <li class="breadcrumb-item active">Application Form</li>
    </ol>
</nav>

<div class="panel">
    <h1 class="h4 page-title mb-3">Application Form</h1>

    <div class="sch-summary mb-4">
        <div class="h5 mb-1"><?= e($sch['title']) ?></div>
        <?php if ($d = optional_text($sch['description'])): ?><p class="text-muted mb-2 pre-line"><?= e($d) ?></p><?php endif; ?>
        <div class="small"><i class="bi bi-calendar-event"></i> Application Deadline: <strong><?= fmt_date($sch['deadline'], 'F d, Y') ?></strong></div>
    </div>

    <?php if ($errors): ?>
        <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>

    <?php if (!$requirements): ?>
        <div class="alert alert-warning">OSAS has not listed any requirements for this scholarship yet. Please check back later.</div>
    <?php else: ?>
    <form method="post" enctype="multipart/form-data" id="applyForm" novalidate>
        <?= csrf_field() ?>

        <h2 class="h6 fw-bold text-uppercase text-muted">Student Information</h2>
        <div class="row g-3 mb-4">
            <div class="col-md-6">
                <label class="form-label" for="full_name">Full Name</label>
                <input class="form-control" id="full_name" name="full_name" required maxlength="150" value="<?= e($form['full_name']) ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="birthday">Birthday</label>
                <input class="form-control" type="date" id="birthday" name="birthday" required value="<?= e($form['birthday']) ?>">
            </div>
            <div class="col-md-8">
                <label class="form-label" for="address">Address</label>
                <input class="form-control" id="address" name="address" required maxlength="255" value="<?= e($form['address']) ?>" placeholder="House no., Street, Barangay, Municipality, Province">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="program_section">Program, Year and Section</label>
                <input class="form-control" id="program_section" name="program_section" required maxlength="140" value="<?= e($form['program_section']) ?>" placeholder="Example: BSIT 3-2">
            </div>
            <?php if ($sch['applicant_type'] === 'Both'): ?>
            <div class="col-12">
                <div class="form-label">I am applying as</div>
                <div class="d-flex flex-wrap gap-4">
                    <div class="form-check"><input class="form-check-input" type="radio" name="applicant_type" id="at_new" value="New" <?= $form['applicant_type'] === 'New' ? 'checked' : '' ?> required><label class="form-check-label" for="at_new">New scholarship applicant</label></div>
                    <div class="form-check"><input class="form-check-input" type="radio" name="applicant_type" id="at_ex" value="Existing" <?= $form['applicant_type'] === 'Existing' ? 'checked' : '' ?>><label class="form-check-label" for="at_ex">Existing scholar</label></div>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <h2 class="h6 fw-bold text-uppercase text-muted">Requirements</h2>
        <p class="small text-muted">Upload one file for each requirement, in the format shown. Maximum <?= (int)(MAX_UPLOAD_BYTES / 1048576) ?> MB per file. Make sure scans are clear and readable.</p>
        <div class="d-grid gap-3">
            <?php foreach ($requirements as $i => $r): $ft = FILE_TYPES[$r['file_type']]; ?>
            <div class="doc-row">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <div class="fw-semibold req-label"><?= ($i + 1) . '. ' . e($r['name']) ?></div>
                        <small class="text-muted">Accepted format: <strong><?= e($ft['label']) ?></strong></small>
                    </div>
                    <div class="text-end">
                        <input class="visually-hidden upload-input" type="file" id="doc<?= (int)$r['id'] ?>" name="doc[<?= (int)$r['id'] ?>]"
                               accept="<?= e($ft['accept']) ?>" data-max="<?= MAX_UPLOAD_BYTES ?>" data-ext="<?= e(implode(',', $ft['ext'])) ?>" data-label="<?= e($ft['label']) ?>">
                        <label class="btn btn-outline-pup btn-sm" for="doc<?= (int)$r['id'] ?>"><i class="bi bi-upload"></i> Upload</label>
                        <div class="file-name small text-muted mt-1">No file chosen</div>
                    </div>
                </div>
                <div class="file-error small text-danger mt-1 d-none"></div>
            </div>
            <?php endforeach; ?>
        </div>
        <div class="d-flex gap-2 mt-4">
            <button class="btn btn-pup btn-lg px-5">SUBMIT</button>
            <a class="btn btn-outline-secondary btn-lg" href="<?= url('student/home.php') ?>">Cancel</a>
        </div>
    </form>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>