<?php

header('Cache-Control: private, no-store');

function failRequest($status, $message) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failRequest(405, 'Use GET to open a file.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failRequest(401, 'Please sign in.');
}

$fileId = $_GET['file_id'] ?? '';

if (!is_string($fileId) ||
    !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $fileId
    )) {
    failRequest(400, 'Invalid file ID.');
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
        (int) $user['session_version'] !== (int) $_SESSION['session_version']) {
        failRequest(401, 'Your session has expired.');
    }

    if ($user['role'] === 'Admin') {
        $fileQuery = $db->prepare(
            'SELECT f.storage_name
             FROM module_files AS f
             INNER JOIN modules AS m ON m.id = f.module_id
             WHERE f.id = ? AND m.teacher_id = ?
             LIMIT 1'
        );

        $fileQuery->execute([$fileId, $user['id']]);

    } elseif ($user['role'] === 'Student') {
        $fileQuery = $db->prepare(
            'SELECT f.storage_name
             FROM module_files AS f
             INNER JOIN module_classes AS mc ON mc.module_id = f.module_id
             INNER JOIN classes AS c ON c.id = mc.class_id
             INNER JOIN class_enrollments AS e ON e.class_id = c.id
             WHERE f.id = ?
               AND e.student_id = ?
               AND mc.visible = 1
               AND c.archived_at IS NULL
             LIMIT 1'
        );

        $fileQuery->execute([$fileId, $user['id']]);

    } else {
        failRequest(403, 'Access denied.');
    }

    $file = $fileQuery->fetch();

    if (!$file ||
        !preg_match('/^[a-f0-9]{48}\.pdf$/', $file['storage_name'])) {
        failRequest(404, 'File not found.');
    }

    $storageDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'paezhub_module_storage';
    $path = $storageDir . DIRECTORY_SEPARATOR . $file['storage_name'];

    if (!is_file($path) || !is_readable($path)) {
        failRequest(404, 'File not found.');
    }

    session_write_close();

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="module.pdf"');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($path));

    readfile($path);
    exit;

} catch (Throwable $error) {
    failRequest(500, 'The file is temporarily unavailable.');
}