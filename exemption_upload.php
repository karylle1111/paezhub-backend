<?php

function validateExemptionUpload(?array $file): ?array
{
    if ($file === null) {
        return null;
    }

    $error = $file['error'] ?? null;

    if ($error === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($error !== UPLOAD_ERR_OK ||
        !isset($file['name'], $file['tmp_name']) ||
        !is_string($file['name']) ||
        !is_string($file['tmp_name']) ||
        !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException(
            'The supporting file could not be uploaded.'
        );
    }

    $name = basename(str_replace('\\', '/', $file['name']));

    if ($name === '' ||
        mb_strlen($name) > 255 ||
        preg_match('/[\x00-\x1F\x7F]/', $name)) {
        throw new InvalidArgumentException(
            'Use a valid supporting-file name.'
        );
    }

    $size = filesize($file['tmp_name']);

    if ($size === false || $size < 1 || $size > 3 * 1024 * 1024) {
        throw new InvalidArgumentException(
            'The supporting file must be no larger than 3 MB.'
        );
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

    $allowed = [
        'application/pdf' => ['pdf'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
    ];

    if (!isset($allowed[$mime]) ||
        !in_array($extension, $allowed[$mime], true)) {
        throw new InvalidArgumentException(
            'Upload a PDF, JPG, JPEG, or PNG supporting file.'
        );
    }

    return [
        'name' => $name,
        'temporary_path' => $file['tmp_name'],
        'mime' => $mime,
        'size' => $size,
    ];
}