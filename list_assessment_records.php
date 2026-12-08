<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failRecords($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failRecords(405, 'Use GET to load assessment records.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failRecords(401, 'Please sign in.');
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
        failRecords(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failRecords(403, 'Access denied.');
    }

    $recordsQuery = $db->prepare(
        'SELECT
            at.id AS attempt_id,
            at.assessment_id,
            at.class_id,
            at.score,
            at.total_points,
            at.correct_count,
            at.submitted_at,
            a.title AS assessment_title,
            u.email,
            u.first_name,
            u.last_name
         FROM assessment_attempts AS at
         INNER JOIN assessments AS a ON a.id = at.assessment_id
         INNER JOIN classes AS c ON c.id = at.class_id
         INNER JOIN users AS u ON u.id = at.student_id
         WHERE c.teacher_id = ?
           AND at.status = ?
         ORDER BY at.submitted_at DESC, at.id DESC'
    );

    $recordsQuery->execute([$user['id'], 'Submitted']);

    echo json_encode([
        'records' => $recordsQuery->fetchAll(),
    ]);

} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not load assessment records.']);
}