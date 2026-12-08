<?php

// Local development version.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Use GET to load classes.']);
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
        echo json_encode(['error' => 'Only a teacher can view these classes.']);
        exit;
    }

        $classQuery = $db->prepare(
        'SELECT c.id, c.subject, c.grade, c.strand, c.section,
                c.description, c.class_code, c.archived_at,
                (SELECT COUNT(*)
                 FROM class_enrollments AS e
                 WHERE e.class_id = c.id) AS enrolled_count
         FROM classes AS c
         WHERE c.teacher_id = ?
         ORDER BY c.created_at DESC, c.id DESC'
    );

    $classQuery->execute([$user['id']]);
    $classes = $classQuery->fetchAll();

    $scheduleQuery = $db->prepare(
        'SELECT day_of_week, start_time, end_time
         FROM class_schedules
         WHERE class_id = ?
         ORDER BY day_of_week, start_time'
    );

    foreach ($classes as &$class) {
        $scheduleQuery->execute([$class['id']]);
        $rows = $scheduleQuery->fetchAll();

        $class['schedule'] = array_map(
            fn($row) => [
                'day' => $row['day_of_week'],
                'start' => substr($row['start_time'], 0, 5),
                'end' => substr($row['end_time'], 0, 5),
            ],
            $rows
        );
    }
    unset($class);

    echo json_encode(['classes' => $classes]);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Classes are temporarily unavailable.']);
}