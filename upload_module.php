<?php

// Local development version.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Use POST to upload a module.']);
    exit;
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Please sign in.']);
    exit;
}

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

$title = $_POST['title'] ?? '';
$description = $_POST['description'] ?? '';
$classIds = json_decode($_POST['class_ids'] ?? '', true);
$files = $_FILES['files'] ?? null;

if (!is_string($title) || !is_string($description)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid module information.']);
    exit;
}

$title = trim($title);
$description = trim($description);

if ($title === '' || mb_strlen($title) > 99
    || mb_strlen($description) > 500
    || !is_array($classIds)
    || count($classIds) < 1
    || count($classIds) > 20
    || !$files
    || !isset($files['name'], $files['tmp_name'], $files['size'], $files['error'])
    || !is_array($files['name'])
    || count($files['name']) < 1
    || count($files['name']) > 3) {
    http_response_code(400);
    echo json_encode(['error' => 'Check the module details, classes, and PDF files.']);
    exit;
}

foreach ($classIds as $classId) {
    if (!is_string($classId)
        || !preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $classId
        )) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid class selection.']);
        exit;
    }
}

$classIds = array_values(array_unique($classIds));
$movedFiles = [];

// Keep uploads outside the PHP development server's document root.
$storageDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'paezhub_module_storage';

try {
    $db = connectDatabase();
    $db->beginTransaction();

    $userQuery = $db->prepare(
        'SELECT id, role, session_version
         FROM users
         WHERE id = ?
         LIMIT 1 FOR UPDATE'
    );

    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user
        || (int) $user['session_version'] !== (int) $_SESSION['session_version']) {
        $db->rollBack();
        http_response_code(401);
        echo json_encode(['error' => 'Your session has expired.']);
        exit;
    }

    if ($user['role'] !== 'Admin') {
        $db->rollBack();
        http_response_code(403);
        echo json_encode(['error' => 'Only a teacher can upload a module.']);
        exit;
    }

    // Every selected class must belong to this teacher and be active.
    $classQuery = $db->prepare(
        'SELECT id FROM classes
         WHERE id = ? AND teacher_id = ? AND archived_at IS NULL
         LIMIT 1 FOR UPDATE'
    );

    foreach ($classIds as $classId) {
        $classQuery->execute([$classId, $user['id']]);

        if (!$classQuery->fetch()) {
            $db->rollBack();
            http_response_code(403);
            echo json_encode(['error' => 'One or more selected classes are unavailable.']);
            exit;
        }
    }

    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $checkedFiles = [];

    foreach ($files['name'] as $index => $name) {
        $tmp = $files['tmp_name'][$index] ?? '';
        $size = $files['size'][$index] ?? 0;
        $uploadError = $files['error'][$index] ?? UPLOAD_ERR_NO_FILE;

        if (!is_string($name)
            || !is_string($tmp)
            || $uploadError !== UPLOAD_ERR_OK
            || !is_uploaded_file($tmp)
            || $size < 1
            || $size > 20 * 1024 * 1024
            || !preg_match('/\.pdf$/i', $name)
            || $fileInfo->file($tmp) !== 'application/pdf') {
            throw new InvalidArgumentException('Choose up to three valid PDFs of at most 20 MB each.');
        }

        $handle = fopen($tmp, 'rb');
        $signature = $handle ? fread($handle, 5) : false;

        if ($handle) {
            fclose($handle);
        }

        if ($signature !== '%PDF-') {
            throw new InvalidArgumentException('A selected file is not a valid PDF.');
        }

        // The supplied filename is display information, never the disk path.
        $displayName = basename(str_replace('\\', '/', $name));

        if ($displayName === '' || mb_strlen($displayName) > 255) {
            throw new InvalidArgumentException('A PDF filename is invalid.');
        }

        $checkedFiles[] = [
            'tmp' => $tmp,
            'name' => $displayName,
            'size' => (int) $size,
        ];
    }

    if (!is_dir($storageDir)
        && !mkdir($storageDir, 0700, true)
        && !is_dir($storageDir)) {
        throw new RuntimeException('Cannot create module storage.');
    }

    $moduleId = $db->query('SELECT UUID()')->fetchColumn();

    $moduleQuery = $db->prepare(
        'INSERT INTO modules (id, teacher_id, title, description)
         VALUES (?, ?, ?, ?)'
    );
    $moduleQuery->execute([$moduleId, $user['id'], $title, $description]);

    $targetQuery = $db->prepare(
        'INSERT INTO module_classes (module_id, class_id, visible)
         VALUES (?, ?, 1)'
    );

    foreach ($classIds as $classId) {
        $targetQuery->execute([$moduleId, $classId]);
    }

    $fileQuery = $db->prepare(
        'INSERT INTO module_files
         (id, module_id, original_name, storage_name, file_size)
         VALUES (?, ?, ?, ?, ?)'
    );

    foreach ($checkedFiles as $file) {
        $fileId = $db->query('SELECT UUID()')->fetchColumn();
        $storageName = bin2hex(random_bytes(24)) . '.pdf';
        $destination = $storageDir . DIRECTORY_SEPARATOR . $storageName;

        if (!move_uploaded_file($file['tmp'], $destination)) {
            throw new RuntimeException('Could not save uploaded PDF.');
        }

        $movedFiles[] = $destination;

        $fileQuery->execute([
            $fileId,
            $moduleId,
            $file['name'],
            $storageName,
            $file['size'],
        ]);
    }

    recordActivity(
        $db,
        $user['id'],
        'Uploaded module',
        'Module: ' . $title
            . ' | ID: ' . $moduleId
            . ' | PDF files: ' . count($checkedFiles)
    );

    $db->commit();

    http_response_code(201);
    echo json_encode([
        'message' => 'Module uploaded.',
        'module_id' => $moduleId,
    ]);
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    foreach ($movedFiles as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }

    if ($error instanceof InvalidArgumentException) {
        http_response_code(400);
        echo json_encode(['error' => $error->getMessage()]);
        exit;
    }

    http_response_code(500);
    echo json_encode(['error' => 'Module upload is temporarily unavailable.']);
}