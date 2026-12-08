<?php

// Local development version.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Use GET to load students.']);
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

$classId = $_GET['class_id'] ?? '';

if (!is_string($classId)
    || !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $classId
    )) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid class.']);
    exit;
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

    if (!$user
        || (int) $user['session_version'] !== (int) $_SESSION['session_version']) {
        http_response_code(401);
        echo json_encode(['error' => 'Your session has expired.']);
        exit;
    }

    if ($user['role'] !== 'Admin') {
        http_response_code(403);
        echo json_encode(['error' => 'Access denied.']);
        exit;
    }

    // A teacher can view the roster only for a class they own.
    $classQuery = $db->prepare(
        'SELECT id FROM classes WHERE id = ? AND teacher_id = ? LIMIT 1'
    );

    $classQuery->execute([$classId, $user['id']]);

    if (!$classQuery->fetch()) {
        http_response_code(404);
        echo json_encode(['error' => 'Class not found.']);
        exit;
    }

    $studentsQuery = $db->prepare(
        'SELECT e.id AS enrollment_id,
                u.id, u.email, u.first_name, u.middle_name,
                u.last_name, u.name_suffix
         FROM class_enrollments AS e
         INNER JOIN users AS u ON u.id = e.student_id
         WHERE e.class_id = ? AND u.role = ?
         ORDER BY u.last_name, u.first_name, u.id'
    );

    $studentsQuery->execute([$classId, 'Student']);

    echo json_encode(['students' => $studentsQuery->fetchAll()]);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Student list is temporarily unavailable.']);
}