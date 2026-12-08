<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$db = null;

function failRemoveStudent(int $status, string $message): never
{
    global $db;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failRemoveStudent(405, 'Use POST to remove a student.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

$actorId = $_SESSION['user_id'] ?? null;
$sessionVersion = $_SESSION['session_version'] ?? null;

session_write_close();

if (!$actorId || $sessionVersion === null) {
    failRemoveStudent(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    failRemoveStudent(400, 'Invalid removal information.');
}

$uuidPattern =
    '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i';

foreach (['class_id', 'student_id', 'enrollment_id'] as $field) {
    if (
        !isset($input[$field]) ||
        !is_string($input[$field]) ||
        !preg_match($uuidPattern, $input[$field])
    ) {
        failRemoveStudent(400, 'Choose a valid class and student.');
    }
}

$classId = $input['class_id'];
$studentId = $input['student_id'];
$enrollmentId = $input['enrollment_id'];

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

try {
    $db = connectDatabase();
    $db->beginTransaction();

    $userQuery = $db->prepare(
        'SELECT role, session_version, suspended_at, deleted_at
         FROM users
         WHERE id = ?
         LIMIT 1 FOR UPDATE'
    );
    $userQuery->execute([$actorId]);
    $user = $userQuery->fetch();

    if (
        !$user ||
        (int) $user['session_version'] !== (int) $sessionVersion ||
        $user['suspended_at'] !== null ||
        $user['deleted_at'] !== null
    ) {
        failRemoveStudent(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failRemoveStudent(403, 'Only teachers can remove students.');
    }

    $classQuery = $db->prepare(
        'SELECT id
         FROM classes
         WHERE id = ?
           AND teacher_id = ?
           AND archived_at IS NULL
         LIMIT 1 FOR UPDATE'
    );
    $classQuery->execute([$classId, $actorId]);

    if (!$classQuery->fetch()) {
        failRemoveStudent(404, 'Active class not found.');
    }

    $enrollmentQuery = $db->prepare(
        'SELECT id
         FROM class_enrollments
         WHERE id = ?
           AND class_id = ?
           AND student_id = ?
         LIMIT 1 FOR UPDATE'
    );
    $enrollmentQuery->execute([
        $enrollmentId,
        $classId,
        $studentId,
    ]);

    if (!$enrollmentQuery->fetch()) {
        failRemoveStudent(
            409,
            'This enrollment changed. Reload the student list.'
        );
    }

    $attemptQuery = $db->prepare(
        'SELECT id
         FROM assessment_attempts
         WHERE class_id = ?
           AND student_id = ?
           AND status = ?
         LIMIT 1 FOR UPDATE'
    );
    $attemptQuery->execute([
        $classId,
        $studentId,
        'InProgress',
    ]);

    if ($attemptQuery->fetch()) {
        failRemoveStudent(
            409,
            'This student has an unfinished assessment. Let it submit or close it before removing the student.'
        );
    }

    // Remove enrollment only. Preserve accounts and assessment records.
    $remove = $db->prepare(
        'DELETE FROM class_enrollments
         WHERE id = ? AND class_id = ? AND student_id = ?'
    );
    $remove->execute([
        $enrollmentId,
        $classId,
        $studentId,
    ]);

    if ($remove->rowCount() !== 1) {
        failRemoveStudent(409, 'The enrollment could not be removed.');
    }

    recordActivity(
        $db,
        $actorId,
        'Removed student from class',
        'Student ID: ' . $studentId
            . ' | Class ID: ' . $classId
            . ' | Enrollment ID: ' . $enrollmentId
    );

    $db->commit();

    echo json_encode([
        'class_id' => $classId,
        'student_id' => $studentId,
        'enrollment_id' => $enrollmentId,
        'message' => 'Student removed from the class.',
    ]);
} catch (Throwable $error) {
    failRemoveStudent(500, 'Could not remove the student.');
}