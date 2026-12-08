<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$db = null;

function failJoin(
    int $status,
    string $message,
    string $code = ''
): never {
    global $db;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code($status);
    echo json_encode([
        'error' => $message,
        'code' => $code,
    ]);
    exit;
}

function normalizeAcademicValue(string $value): string
{
    return mb_strtolower(
        preg_replace('/\s+/u', ' ', trim($value)),
        'UTF-8'
    );
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failJoin(405, 'Use POST to join a class.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

$userId = $_SESSION['user_id'] ?? null;
$sessionVersion = $_SESSION['session_version'] ?? null;

session_write_close();

if (!$userId || $sessionVersion === null) {
    failJoin(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (
    !is_array($input) ||
    !isset($input['code']) ||
    !is_string($input['code'])
) {
    failJoin(400, 'Enter a class code.');
}

$classCode = strtoupper(trim($input['code']));

if ($classCode === '' || strlen($classCode) > 32) {
    failJoin(400, 'Enter a valid class code.');
}

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';
require_once __DIR__ . '/section_membership.php';

try {
    $db = connectDatabase();
    $db->beginTransaction();

    $userQuery = $db->prepare(
        'SELECT id, role, session_version, suspended_at, deleted_at
         FROM users
         WHERE id = ?
         LIMIT 1 FOR UPDATE'
    );
    $userQuery->execute([$userId]);
    $user = $userQuery->fetch();

    if (
        !$user ||
        (int) $user['session_version'] !== (int) $sessionVersion ||
        $user['suspended_at'] !== null ||
        $user['deleted_at'] !== null
    ) {
        failJoin(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Student') {
        failJoin(403, 'Only students can join a class.');
    }

    $academic = studentSectionDetails($db, $userId, true);

    if (!$academic) {
        failJoin(
            422,
            'Choose your official section in Academic Details first.',
            'ACADEMIC_DETAILS_REQUIRED'
        );
    }

    if (!$academic['section_available']) {
        failJoin(
            403,
            'Your official section is unavailable. '
                . 'Contact your school administrator.',
            'SECTION_UNAVAILABLE'
        );
    }

    if (!$academic['can_join_classes']) {
        $adviser = trim($academic['adviser_name']) !== ''
            ? $academic['adviser_name']
            : 'your Class Adviser';

        failJoin(
            403,
            'Your section verification is pending. Follow up with '
                . $adviser
                . ' before joining classes.',
            'SECTION_VERIFICATION_PENDING'
        );
    }
    $classQuery = $db->prepare(
        'SELECT id, subject, grade, strand, section
         FROM classes
         WHERE class_code = ?
           AND archived_at IS NULL
         LIMIT 1 FOR UPDATE'
    );
    $classQuery->execute([$classCode]);
    $class = $classQuery->fetch();

    if (!$class) {
        failJoin(404, 'Class code is invalid or unavailable.');
    }

    foreach (['grade', 'strand', 'section'] as $field) {
        if (
            normalizeAcademicValue($academic[$field]) !==
            normalizeAcademicValue($class[$field])
        ) {
            failJoin(
                403,
                'Your saved grade, strand, and section must all match this class.',
                'ACADEMIC_DETAILS_MISMATCH'
            );
        }
    }

    $existing = $db->prepare(
        'SELECT id
         FROM class_enrollments
         WHERE class_id = ? AND student_id = ?
         LIMIT 1'
    );
    $existing->execute([$class['id'], $userId]);

    if ($existing->fetch()) {
        failJoin(409, 'You are already enrolled in this class.');
    }

    $enrollmentId = $db->query('SELECT UUID()')->fetchColumn();

    $joinQuery = $db->prepare(
        'INSERT INTO class_enrollments
         (id, class_id, student_id)
         VALUES (?, ?, ?)'
    );
    $joinQuery->execute([
        $enrollmentId,
        $class['id'],
        $userId,
    ]);
    recordActivity(
        $db,
        $userId,
        'Joined class',
        $class['subject'] . ' | '
            . $class['grade'] . ' | '
            . $class['strand'] . ' | '
            . $class['section']
    );
    $db->commit();

    http_response_code(201);
    echo json_encode([
        'message' => 'Joined class successfully.',
        'class' => [
            'id' => $class['id'],
            'subject' => $class['subject'],
            'grade' => $class['grade'],
            'strand' => $class['strand'],
            'section' => $class['section'],
        ],
    ]);
} catch (Throwable $error) {
    if (
        $error instanceof PDOException &&
        ($error->errorInfo[1] ?? null) === 1062
    ) {
        failJoin(409, 'You are already enrolled in this class.');
    }

    failJoin(500, 'Joining a class is temporarily unavailable.');
}