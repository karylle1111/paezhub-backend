<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failAttemptLookup($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failAttemptLookup(405, 'Use GET to look up an attempt.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failAttemptLookup(401, 'Please sign in.');
}

$assessmentId = $_GET['assessment_id'] ?? '';

if (!is_string($assessmentId) ||
    !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $assessmentId
    )) {
    failAttemptLookup(400, 'Invalid assessment ID.');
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
        failAttemptLookup(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Student') {
        failAttemptLookup(403, 'Access denied.');
    }

    $attemptQuery = $db->prepare(
'SELECT at.id, at.assessment_id, at.class_id, at.status,
        at.started_at, at.deadline_at, at.submitted_at, a.closed_at,
        at.visibility_hidden_count,
        at.visibility_lock_version,
        at.visibility_locked_at,
        at.visibility_unlocked_at
         FROM assessment_attempts AS at
         INNER JOIN assessments AS a ON a.id = at.assessment_id
         INNER JOIN class_enrollments AS e
             ON e.class_id = at.class_id AND e.student_id = at.student_id
         WHERE at.assessment_id = ?
           AND at.student_id = ?
           AND a.status = ?
         LIMIT 1'
    );

    $attemptQuery->execute([$assessmentId, $user['id'], 'Published']);
    $attempt = $attemptQuery->fetch();

    if (!$attempt) {
        failAttemptLookup(404, 'Assessment attempt not found.');
    }

    $recoveryQuery = $db->prepare(
    'SELECT status, requested_at, reviewed_at, review_note
     FROM answer_recovery_requests
     WHERE attempt_id = ?
     ORDER BY requested_at DESC, id DESC
     LIMIT 1'
);

$recoveryQuery->execute([$attempt['id']]);
$recovery = $recoveryQuery->fetch();

echo json_encode([
    'attempt' => $attempt,
    'recovery' => $recovery ?: null,
]);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not look up the assessment attempt.']);
}