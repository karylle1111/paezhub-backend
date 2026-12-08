<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failVisibilityList($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failVisibilityList(405, 'Use GET to load monitoring events.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failVisibilityList(401, 'Please sign in.');
}

$assessmentId = $_GET['assessment_id'] ?? '';

if (!is_string($assessmentId) ||
    !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $assessmentId
    )) {
    failVisibilityList(400, 'Invalid assessment.');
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
        failVisibilityList(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failVisibilityList(403, 'Access denied.');
    }

    $eventsQuery = $db->prepare(
        'SELECT
            ev.id,
            ev.attempt_id,
            ev.event_type,
            ev.occurred_at,
            ev.received_at,
            a.title AS assessment_title,
            c.subject,
            c.section,
            u.first_name,
            u.last_name
         FROM assessment_visibility_events AS ev
         INNER JOIN assessment_attempts AS at ON at.id = ev.attempt_id
         INNER JOIN assessments AS a ON a.id = at.assessment_id
         INNER JOIN classes AS c ON c.id = at.class_id
         INNER JOIN users AS u ON u.id = at.student_id
        WHERE c.teacher_id = ?
  AND at.assessment_id = ?
         ORDER BY ev.received_at DESC, ev.id DESC
         LIMIT 200'
    );

    $eventsQuery->execute([$user['id'], $assessmentId]);

    echo json_encode([
        'events' => $eventsQuery->fetchAll(),
    ]);

} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not load monitoring events.']);
}