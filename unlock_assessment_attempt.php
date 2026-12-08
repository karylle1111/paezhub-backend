<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failUnlock($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failUnlock(405, 'Use POST to unlock an attempt.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failUnlock(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);
$attemptId = is_array($input) ? ($input['attempt_id'] ?? '') : '';
$version = is_array($input) ? ($input['lock_version'] ?? null) : null;

if (!is_string($attemptId) ||
    !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $attemptId
    ) ||
    !is_int($version) || $version < 0) {
    failUnlock(400, 'Invalid attempt or lock version.');
}

require __DIR__ . '/database.php';
require __DIR__ . '/assessment_exemption_access.php';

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
        failUnlock(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failUnlock(403, 'Access denied.');
    }

    $db->beginTransaction();

    $attemptQuery = $db->prepare(
        'SELECT at.id, at.status, at.deadline_at,
                at.assessment_id, at.class_id, at.student_id,
                at.exemption_token_id,
                at.visibility_locked_at, at.visibility_lock_version,
                a.end_at, a.closed_at
         FROM assessment_attempts AS at
         INNER JOIN assessments AS a ON a.id = at.assessment_id
         INNER JOIN classes AS c ON c.id = at.class_id
         WHERE at.id = ?
           AND c.teacher_id = ?
           AND c.archived_at IS NULL
           AND a.status = ?
         LIMIT 1
         FOR UPDATE'
    );

    $attemptQuery->execute([$attemptId, $user['id'], 'Published']);
    $attempt = $attemptQuery->fetch();

    if (!$attempt) {
        $db->rollBack();
        failUnlock(404, 'Attempt not found.');
    }

    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);

    $access = resolveAssessmentAttemptAccess(
        $db,
        $attempt,
        $attempt['student_id'],
        $timezone
    );

    if ($attempt['status'] !== 'InProgress' ||
        $access['closed'] ||
        $now >= new DateTimeImmutable($attempt['deadline_at'], $timezone) ||
        $now >= $access['end']) {
        $db->rollBack();
        failUnlock(403, 'This attempt has ended and cannot be unlocked.');
    }

    // A repeated request must not reset an already-unlocked attempt.
    if ($attempt['visibility_locked_at'] === null) {
        $db->commit();
        echo json_encode([
            'message' => 'Attempt is already unlocked.',
            'lock_version' => (int) $attempt['visibility_lock_version'],
        ]);
        exit;
    }

    if ((int) $attempt['visibility_lock_version'] !== $version) {
        $db->rollBack();
        failUnlock(409, 'The lock changed. Refresh the monitor and try again.');
    }

    $update = $db->prepare(
        'UPDATE assessment_attempts
         SET visibility_hidden_count = 0,
             visibility_lock_version = visibility_lock_version + 1,
             visibility_locked_at = NULL,
             visibility_unlocked_at = ?,
             visibility_unlocked_by = ?
         WHERE id = ?'
    );

    $update->execute([
        $now->format('Y-m-d H:i:s'),
        $user['id'],
        $attemptId,
    ]);

    $db->commit();

    echo json_encode([
        'message' => 'Attempt unlocked. The original deadline still applies.',
        'lock_version' => $version + 1,
    ]);

} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Could not unlock the attempt.']);
}