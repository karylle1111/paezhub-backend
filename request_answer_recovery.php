<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failRecovery($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failRecovery(405, 'Use POST to request answer recovery.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failRecovery(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

$attemptId = is_array($input) ? ($input['attempt_id'] ?? '') : '';
$answers = is_array($input) ? ($input['answers'] ?? null) : null;

$uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

if (!is_string($attemptId) || !preg_match($uuidPattern, $attemptId) ||
    !is_array($answers) || !$answers || count($answers) > 100) {
    failRecovery(400, 'Invalid recovery request.');
}

foreach ($answers as $questionId => $answer) {
    if (!is_string($questionId) || !preg_match($uuidPattern, $questionId)) {
        failRecovery(400, 'Invalid question in recovery request.');
    }

    if (is_string($answer)) {
        if (mb_strlen($answer) > 5000) {
            failRecovery(400, 'A recovered answer is too long.');
        }
    } elseif (is_array($answer)) {
        if (count($answer) > 26) {
            failRecovery(400, 'Invalid recovered answer.');
        }

        foreach ($answer as $value) {
            if (!is_string($value) || mb_strlen($value) > 20) {
                failRecovery(400, 'Invalid recovered answer.');
            }
        }
    } else {
        failRecovery(400, 'Invalid recovered answer.');
    }
}

require __DIR__ . '/database.php';
require __DIR__ . '/assessment_exemption_access.php';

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
        failRecovery(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Student') {
        failRecovery(403, 'Access denied.');
    }

    $db->beginTransaction();

    $attemptQuery = $db->prepare(
        'SELECT at.id, at.assessment_id, at.class_id,
                at.exemption_token_id, at.status, at.deadline_at,
                a.end_at, a.closed_at
         FROM assessment_attempts AS at
         INNER JOIN assessments AS a ON a.id = at.assessment_id
         INNER JOIN class_enrollments AS e
             ON e.class_id = at.class_id AND e.student_id = at.student_id
         WHERE at.id = ?
           AND at.student_id = ?
           AND a.status = ?
         LIMIT 1
         FOR UPDATE'
    );

    $attemptQuery->execute([$attemptId, $user['id'], 'Published']);
    $attempt = $attemptQuery->fetch();

    if (!$attempt ||
        !in_array($attempt['status'], ['InProgress', 'Submitted'], true)) {
        $db->rollBack();
        failRecovery(404, 'Assessment attempt not found.');
    }

    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);
    $deadline = new DateTimeImmutable(
        $attempt['deadline_at'],
        $timezone
    );

    $access = resolveAssessmentAttemptAccess(
        $db,
        $attempt,
        $user['id'],
        $timezone
    );

    if ($attempt['status'] === 'InProgress' &&
        !$access['closed'] &&
        $now < $deadline &&
        $now < $access['end']) {
        $db->rollBack();
        failRecovery(
            400,
            'Retry normal answer saving before the deadline.'
        );
    }

    $questionQuery = $db->prepare(
        'SELECT id
         FROM assessment_questions
         WHERE id = ? AND assessment_id = ?
         LIMIT 1'
    );

    foreach (array_keys($answers) as $questionId) {
        $questionQuery->execute([$questionId, $attempt['assessment_id']]);

        if (!$questionQuery->fetch()) {
            $db->rollBack();
            failRecovery(400, 'A question does not belong to this assessment.');
        }
    }

    $pendingQuery = $db->prepare(
        'SELECT id
         FROM answer_recovery_requests
         WHERE attempt_id = ? AND status = ?
         LIMIT 1'
    );
    $pendingQuery->execute([$attemptId, 'Pending']);

    if ($pendingQuery->fetch()) {
        $db->rollBack();
        failRecovery(409, 'A recovery request is already pending.');
    }

    $requestId = $db->query('SELECT UUID()')->fetchColumn();

    $insert = $db->prepare(
        'INSERT INTO answer_recovery_requests
            (id, attempt_id, pending_answers, status, requested_at)
         VALUES (?, ?, ?, ?, ?)'
    );

    $insert->execute([
        $requestId,
        $attemptId,
        json_encode($answers, JSON_THROW_ON_ERROR),
        'Pending',
        $now->format('Y-m-d H:i:s'),
    ]);

    $db->commit();

    echo json_encode([
        'message' => 'Recovery request sent for teacher review.',
        'request_id' => $requestId,
    ]);

} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Could not send the recovery request.']);
}