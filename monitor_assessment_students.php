<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failMonitor($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failMonitor(405, 'Use GET to load the assessment monitor.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failMonitor(401, 'Please sign in.');
}

$assessmentId = $_GET['assessment_id'] ?? '';
$classId = $_GET['class_id'] ?? '';

$uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

if (!is_string($assessmentId) || !preg_match($uuidPattern, $assessmentId) ||
    !is_string($classId) || !preg_match($uuidPattern, $classId)) {
    failMonitor(400, 'Invalid assessment or class.');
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
        failMonitor(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failMonitor(403, 'Access denied.');
    }

    // Confirm the assessment belongs to this teacher's class.
    $classQuery = $db->prepare(
        'SELECT c.id
         FROM classes AS c
         INNER JOIN assessment_classes AS ac ON ac.class_id = c.id
         WHERE c.id = ?
           AND c.teacher_id = ?
           AND ac.assessment_id = ?
         LIMIT 1'
    );
    $classQuery->execute([$classId, $user['id'], $assessmentId]);

    if (!$classQuery->fetch()) {
        failMonitor(404, 'Assessment or class not found.');
    }

    $studentsQuery = $db->prepare(
        'SELECT
            u.id,
            u.email,
            u.first_name,
            u.last_name,
at.id AS attempt_id,
at.status AS attempt_status,
at.started_at,
at.deadline_at,
at.submitted_at,
at.visibility_hidden_count,
at.visibility_lock_version,
at.visibility_locked_at,
at.visibility_unlocked_at
         FROM class_enrollments AS e
         INNER JOIN users AS u ON u.id = e.student_id
         LEFT JOIN assessment_attempts AS at
             ON at.student_id = u.id
             AND at.class_id = e.class_id
             AND at.assessment_id = ?
         WHERE e.class_id = ?
           AND u.role = ?
         ORDER BY u.last_name, u.first_name, u.id'
    );

    $studentsQuery->execute([$assessmentId, $classId, 'Student']);

    echo json_encode([
        'students' => $studentsQuery->fetchAll(),
    ]);

} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not load assessment progress.']);
}