<?php

header('Cache-Control: private, no-store');

function failExemptionFile($status, $message) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failExemptionFile(405, 'Use GET to download a file.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) ||
    !isset($_SESSION['session_version'])) {
    failExemptionFile(401, 'Please sign in.');
}

$requestId = $_GET['request_id'] ?? '';

if (!is_string($requestId) ||
    !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $requestId
    )) {
    failExemptionFile(400, 'Invalid request ID.');
}

require __DIR__ . '/database.php';

try {
    $db = connectDatabase();

    $userQuery = $db->prepare(
        'SELECT id, role, session_version
         FROM users
         WHERE id = ?
         LIMIT 1'
    );
    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user ||
        (int) $user['session_version'] !==
        (int) $_SESSION['session_version']) {
        failExemptionFile(401, 'Your session has expired.');
    }

    if ($user['role'] === 'Student') {
        $accessCondition = 'r.student_id = ?';
    } elseif ($user['role'] === 'Admin') {
        $accessCondition = 'c.teacher_id = ?';
    } else {
        failExemptionFile(403, 'Access denied.');
    }

    $fileQuery = $db->prepare(
        'SELECT
            r.supporting_file_path,
            r.supporting_file_name,
            r.supporting_file_mime
         FROM assessment_exemption_requests AS r
         INNER JOIN classes AS c ON c.id = r.class_id
         WHERE r.id = ?
           AND ' . $accessCondition . '
         LIMIT 1'
    );
    $fileQuery->execute([$requestId, $user['id']]);
    $file = $fileQuery->fetch();

    if (!$file ||
        !is_string($file['supporting_file_path']) ||
        !preg_match(
            '/^[0-9a-f-]{36}\.bin$/i',
            $file['supporting_file_path']
        )) {
        failExemptionFile(404, 'Supporting file not found.');
    }

    $allowedTypes = [
        'application/pdf',
        'image/jpeg',
        'image/png',
    ];

    if (!in_array($file['supporting_file_mime'], $allowedTypes, true)) {
        failExemptionFile(404, 'Supporting file not found.');
    }

    $storageDir = dirname(__DIR__) .
        DIRECTORY_SEPARATOR . 'paezhub_exemption_storage';

    $path = $storageDir . DIRECTORY_SEPARATOR .
        $file['supporting_file_path'];

    if (!is_file($path) || !is_readable($path)) {
        failExemptionFile(404, 'Supporting file not found.');
    }

    $downloadName = $file['supporting_file_name'] ?: 'attachment';

    session_write_close();

    header('Content-Type: ' . $file['supporting_file_mime']);
    header('X-Content-Type-Options: nosniff');
    header(
        'Content-Disposition: attachment; filename="attachment"; ' .
        "filename*=UTF-8''" . rawurlencode($downloadName)
    );
    header('Content-Length: ' . filesize($path));

    readfile($path);
    exit;

} catch (Throwable $error) {
    failExemptionFile(500, 'The supporting file is temporarily unavailable.');
}