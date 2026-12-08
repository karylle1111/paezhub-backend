<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failResult($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failResult(405, 'Use GET to load a result.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failResult(401, 'Please sign in.');
}

$assessmentId = $_GET['assessment_id'] ?? '';

if (!is_string($assessmentId) ||
    !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $assessmentId
    )) {
    failResult(400, 'Invalid assessment ID.');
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
        failResult(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Student') {
        failResult(403, 'Access denied.');
    }

    $resultQuery = $db->prepare(
                'SELECT at.submitted_at, at.score, at.total_points, at.correct_count,
                at.reopen_score_preserved_at,
                a.score_release, a.end_at, a.closed_at, a.release_at, a.released_at
         FROM assessment_attempts AS at
         INNER JOIN assessments AS a ON a.id = at.assessment_id
         INNER JOIN class_enrollments AS e
             ON e.class_id = at.class_id AND e.student_id = at.student_id
         WHERE at.assessment_id = ?
           AND at.student_id = ?
           AND at.status = ?
           AND a.status = ?
         LIMIT 1'
    );
    $resultQuery->execute([
        $assessmentId,
        $user['id'],
        'Submitted',
        'Published',
    ]);

    $result = $resultQuery->fetch();

    if (!$result) {
        failResult(404, 'Submitted result not found.');
    }

    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);
    $released = false;

    if ($result['score_release'] === 'immediate') {
        $released = true;
    } elseif ($result['score_release'] === 'afterClose') {
        $released =
            !empty($result['reopen_score_preserved_at']) ||
            !empty($result['closed_at']) ||
            (
                !empty($result['end_at']) &&
                $now >= new DateTimeImmutable(
                    $result['end_at'],
                    $timezone
                )
            );
    } elseif ($result['score_release'] === 'scheduled' && !empty($result['release_at'])) {
        $released = $now >= new DateTimeImmutable($result['release_at'], $timezone);
    } elseif ($result['score_release'] === 'manual' && !empty($result['released_at'])) {
        $released = $now >= new DateTimeImmutable($result['released_at'], $timezone);
    }

    $output = [
        'assessment_id' => $assessmentId,
        'submitted_at' => $result['submitted_at'],
        'score_released' => $released,
    ];

    if ($released) {
        $output['score'] = (float) $result['score'];
        $output['total_points'] = (float) $result['total_points'];
        $output['correct_count'] = (int) $result['correct_count'];
    }

    echo json_encode(['result' => $output]);

} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not load the result.']);
}