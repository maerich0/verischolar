<?php
declare(strict_types=1);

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

    $ext   = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    $mime  = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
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
