<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Use GET to load assessments.']);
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

    if (!$user ||
        (int) $user['session_version'] !== (int) $_SESSION['session_version']) {
        http_response_code(401);
        echo json_encode(['error' => 'Your session has expired.']);
        exit;
    }

    if ($user['role'] !== 'Student') {
        http_response_code(403);
        echo json_encode(['error' => 'Only students can view these assessments.']);
        exit;
    }

    $query = $db->prepare(
        'SELECT
            a.id,
            a.title,
            a.assessment_type,
            a.instructions,
            a.start_at,
            a.end_at,
            a.closed_at,
            a.is_asynchronous,
                        a.auto_lock_enabled,
            a.time_limit_minutes,
            a.score_release,
            ac.class_id,
            (SELECT COUNT(*)
             FROM assessment_questions AS q
             WHERE q.assessment_id = a.id) AS question_count
         FROM assessments AS a
         INNER JOIN assessment_classes AS ac ON ac.assessment_id = a.id
         INNER JOIN classes AS c ON c.id = ac.class_id
         INNER JOIN class_enrollments AS e ON e.class_id = c.id
         WHERE e.student_id = ?
           AND a.status = ?
           AND c.archived_at IS NULL
         ORDER BY a.start_at, a.id'
    );

    $query->execute([$user['id'], 'Published']);

    echo json_encode(['assessments' => $query->fetchAll()]);

} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Assessments are temporarily unavailable.']);
}