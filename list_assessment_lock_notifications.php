<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failLockNotifications($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failLockNotifications(405, 'Use GET to load lock notifications.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failLockNotifications(401, 'Please sign in.');
}

require __DIR__ . '/database.php';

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
        failLockNotifications(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failLockNotifications(403, 'Access denied.');
    }

    $query = $db->prepare(
        'SELECT
            le.id,
            le.locked_at,
            le.lock_version,
            at.id AS attempt_id,
            at.assessment_id,
            at.class_id,
            a.title AS assessment_title,
            c.subject,
            c.section,
            u.first_name,
            u.last_name
         FROM assessment_lock_events AS le
         INNER JOIN assessment_attempts AS at ON at.id = le.attempt_id
         INNER JOIN assessments AS a ON a.id = at.assessment_id
         INNER JOIN classes AS c ON c.id = at.class_id
         INNER JOIN users AS u ON u.id = at.student_id
         WHERE c.teacher_id = ?
         ORDER BY le.locked_at DESC, le.id DESC
         LIMIT 100'
    );

    $query->execute([$user['id']]);

    echo json_encode([
        'notifications' => $query->fetchAll(),
    ]);

} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not load lock notifications.']);
}