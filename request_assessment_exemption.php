<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$db = null;
$storedFile = null;

function failExemptionRequest($status, $message) {
    global $db, $storedFile;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    if ($storedFile !== null && is_file($storedFile)) {
        unlink($storedFile);
    }

    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failExemptionRequest(405, 'Use POST to request make-up access.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failExemptionRequest(401, 'Please sign in.');
}

$assessmentId = $_POST['assessment_id'] ?? '';
$classId = $_POST['class_id'] ?? '';
$reason = $_POST['reason'] ?? '';

$uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

if (!is_string($assessmentId) || !preg_match($uuidPattern, $assessmentId) ||
    !is_string($classId) || !preg_match($uuidPattern, $classId) ||
    !is_string($reason)) {
    failExemptionRequest(400, 'Invalid request details.');
}

$reason = trim($reason);

if ($reason === '' || mb_strlen($reason) > 500) {
    failExemptionRequest(400, 'Enter a reason of up to 500 characters.');
}

require __DIR__ . '/database.php';
require __DIR__ . '/exemption_upload.php';

try {
    $db = connectDatabase();

    $userQuery = $db->prepare(
        'SELECT id, role, session_version
         FROM users WHERE id = ? LIMIT 1'
    );
    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user ||
        (int) $user['session_version'] !== (int) $_SESSION['session_version']) {
        failExemptionRequest(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Student') {
        failExemptionRequest(403, 'Only students can submit this request.');
    }

    $upload = validateExemptionUpload($_FILES['supporting_file'] ?? null);

    $db->beginTransaction();

    $assessmentQuery = $db->prepare(
        'SELECT a.id
         FROM assessments AS a
         INNER JOIN assessment_classes AS ac ON ac.assessment_id = a.id
         INNER JOIN classes AS c ON c.id = ac.class_id
         INNER JOIN class_enrollments AS e ON e.class_id = c.id
         WHERE a.id = ?
           AND c.id = ?
           AND e.student_id = ?
           AND a.status = ?
           AND c.archived_at IS NULL
         LIMIT 1
         FOR UPDATE'
    );
    $assessmentQuery->execute([
        $assessmentId, $classId, $user['id'], 'Published',
    ]);

    if (!$assessmentQuery->fetch()) {
        failExemptionRequest(404, 'Assessment or enrollment not found.');
    }

    $attemptQuery = $db->prepare(
        'SELECT id FROM assessment_attempts
         WHERE assessment_id = ? AND student_id = ?
         LIMIT 1'
    );
    $attemptQuery->execute([$assessmentId, $user['id']]);

    if ($attemptQuery->fetch()) {
        failExemptionRequest(
            409,
            'You already have an attempt. Use resume or answer recovery.'
        );
    }

    $existingQuery = $db->prepare(
        'SELECT id FROM assessment_exemption_requests
         WHERE assessment_id = ? AND student_id = ?
         LIMIT 1'
    );
    $existingQuery->execute([$assessmentId, $user['id']]);

    if ($existingQuery->fetch()) {
        failExemptionRequest(409, 'A request already exists for this assessment.');
    }

    $requestId = $db->query('SELECT UUID()')->fetchColumn();
    $fileName = null;

    if ($upload !== null) {
        $storageDir = dirname(__DIR__) .
            DIRECTORY_SEPARATOR . 'paezhub_exemption_storage';

        if (!is_dir($storageDir) &&
            !mkdir($storageDir, 0700, true) &&
            !is_dir($storageDir)) {
            throw new RuntimeException('Could not create file storage.');
        }

        $fileName = $requestId . '.bin';
        $destination = $storageDir . DIRECTORY_SEPARATOR . $fileName;

        if (!move_uploaded_file($upload['temporary_path'], $destination)) {
            throw new RuntimeException('Could not store the supporting file.');
        }

        $storedFile = $destination;
    }

    $requestedAt = (new DateTimeImmutable(
        'now', new DateTimeZone('Asia/Manila')
    ))->format('Y-m-d H:i:s');

    $insert = $db->prepare(
        'INSERT INTO assessment_exemption_requests
            (id, assessment_id, class_id, student_id, reason,
             supporting_file_path, supporting_file_name,
             supporting_file_mime, supporting_file_size,
             status, requested_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    $insert->execute([
        $requestId,
        $assessmentId,
        $classId,
        $user['id'],
        $reason,
        $fileName,
        $upload['name'] ?? null,
        $upload['mime'] ?? null,
        $upload['size'] ?? null,
        'Pending',
        $requestedAt,
    ]);

    $db->commit();
    $storedFile = null;

    http_response_code(201);
    echo json_encode([
        'message' => 'Make-up access request submitted.',
        'id' => $requestId,
        'status' => 'Pending',
        'requested_at' => $requestedAt,
    ]);

} catch (InvalidArgumentException $error) {
    failExemptionRequest(400, $error->getMessage());
} catch (Throwable $error) {
    failExemptionRequest(500, 'Could not submit the make-up access request.');
}