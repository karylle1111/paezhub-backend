<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failSave($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failSave(405, 'Use POST to save an answer.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failSave(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    failSave(400, 'Invalid request.');
}

$attemptId = $input['attempt_id'] ?? '';
$questionId = $input['question_id'] ?? '';
$response = $input['response'] ?? null;

$uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

if (!is_string($attemptId) || !preg_match($uuidPattern, $attemptId) ||
    !is_string($questionId) || !preg_match($uuidPattern, $questionId) ||
    (!is_string($response) && !is_array($response))) {
    failSave(400, 'Invalid answer data.');
}

if (is_string($response) && mb_strlen($response) > 5000) {
    failSave(400, 'The answer is too long.');
}

if (is_array($response)) {
    if (count($response) > 26) {
        failSave(400, 'Too many answer selections.');
    }

    foreach ($response as $value) {
        if (!is_string($value) || mb_strlen($value) > 20) {
            failSave(400, 'Invalid answer selection.');
        }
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
        failSave(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Student') {
        failSave(403, 'Access denied.');
    }

    $db->beginTransaction();

    $attemptQuery = $db->prepare(
'SELECT at.id, at.status, at.deadline_at, a.end_at, a.closed_at,
        at.visibility_locked_at, at.assessment_id, at.class_id,
        at.exemption_token_id
         FROM assessment_attempts AS at
         INNER JOIN assessments AS a ON a.id = at.assessment_id
         INNER JOIN classes AS c ON c.id = at.class_id
         INNER JOIN class_enrollments AS e
            ON e.class_id = at.class_id AND e.student_id = at.student_id
         WHERE at.id = ?
           AND at.student_id = ?
           AND a.status = ?
           AND c.archived_at IS NULL
         LIMIT 1
         FOR UPDATE'
    );

    $attemptQuery->execute([$attemptId, $user['id'], 'Published']);
    $attempt = $attemptQuery->fetch();

    if (!$attempt || $attempt['status'] !== 'InProgress') {
        $db->rollBack();
        failSave(403, 'This attempt is unavailable.');
    }
    if ($attempt['visibility_locked_at'] !== null) {
        $db->rollBack();
        failSave(
            403,
            'Your attempt is locked. Ask your teacher to unlock it.'
        );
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

    if ($access['closed']) {
        $db->rollBack();
        failSave(403, 'This assessment access has been closed.');
    }

    if ($now >= $deadline || $now >= $access['end']) {
    $db->rollBack();
    failSave(403, 'The assessment time has ended.');
}

    // Verify that the question belongs to this attempt's assessment.
    $questionQuery = $db->prepare(
        'SELECT q.id
         FROM assessment_questions AS q
         INNER JOIN assessment_attempts AS at
             ON at.assessment_id = q.assessment_id
         WHERE at.id = ? AND q.id = ?
         LIMIT 1'
    );
    $questionQuery->execute([$attemptId, $questionId]);

    if (!$questionQuery->fetch()) {
        $db->rollBack();
        failSave(404, 'Question not found for this assessment.');
    }

    $save = $db->prepare(
        'INSERT INTO attempt_answers (attempt_id, question_id, response)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE response = ?'
    );

    $encoded = json_encode($response, JSON_THROW_ON_ERROR);
    $save->execute([$attemptId, $questionId, $encoded, $encoded]);

    $db->commit();

    echo json_encode(['message' => 'Answer saved.']);

} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Could not save the answer.']);
}