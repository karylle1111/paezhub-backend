<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failClose($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failClose(405, 'Use POST to close an assessment.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failClose(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);
$assessmentId = is_array($input) ? ($input['assessment_id'] ?? '') : '';

$uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

if (!is_string($assessmentId) || !preg_match($uuidPattern, $assessmentId)) {
    failClose(400, 'Invalid assessment.');
}

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';
require __DIR__ . '/grade_assessment.php';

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
        failClose(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failClose(403, 'Access denied.');
    }

    $db->beginTransaction();

    // Lock the assessment while closing it.
    $assessmentQuery = $db->prepare(
        'SELECT id, title, scoring, uniform_points, closed_at
         FROM assessments
         WHERE id = ? AND teacher_id = ? AND status = ?
         LIMIT 1
         FOR UPDATE'
    );
    $assessmentQuery->execute([$assessmentId, $user['id'], 'Published']);
    $assessment = $assessmentQuery->fetch();

    if (!$assessment) {
        $db->rollBack();
        failClose(404, 'Assessment not found.');
    }

if ($assessment['closed_at'] !== null) {
    $includeMakeup = is_array($input) &&
        ($input['include_makeup'] ?? false) === true;

    if (!$includeMakeup) {
        $db->commit();
        echo json_encode([
            'message' => 'Assessment was already closed.',
            'closed_at' => $assessment['closed_at'],
            'submitted_count' => 0,
        ]);
        exit;
    }

    $expectedClosedAt = $input['expected_closed_at'] ?? null;

    if ($expectedClosedAt !== $assessment['closed_at']) {
        $db->rollBack();
        failClose(
            409,
            'The assessment closure changed. Refresh and try again.'
        );
    }
}

    $timezone = new DateTimeZone('Asia/Manila');
    $closedAt = (new DateTimeImmutable('now', $timezone))
        ->format('Y-m-d H:i:s');

    $attemptQuery = $db->prepare(
        'SELECT id
         FROM assessment_attempts
         WHERE assessment_id = ? AND status = ?
         ORDER BY id
         FOR UPDATE'
    );
    $attemptQuery->execute([$assessmentId, 'InProgress']);
    $attempts = $attemptQuery->fetchAll();

    $questionQuery = $db->prepare(
        'SELECT q.id, q.question_type, q.correct_answer, q.points,
                ans.response
         FROM assessment_questions AS q
         LEFT JOIN attempt_answers AS ans
           ON ans.question_id = q.id AND ans.attempt_id = ?
         WHERE q.assessment_id = ?
         ORDER BY q.position'
    );

    $updateAttempt = $db->prepare(
        'UPDATE assessment_attempts
         SET status = ?, submitted_at = ?,
             score = ?, total_points = ?, correct_count = ?
         WHERE id = ? AND status = ?'
    );

    foreach ($attempts as $attempt) {
        $questionQuery->execute([$attempt['id'], $assessmentId]);
        $questions = $questionQuery->fetchAll();

        $grade = gradeAssessmentAnswers(
            $questions,
            $assessment['scoring'],
            $assessment['uniform_points']
        );

        $updateAttempt->execute([
            'Submitted',
            $closedAt,
            $grade['score'],
            $grade['total'],
            $grade['correct_count'],
            $attempt['id'],
            'InProgress',
        ]);
    }
$revokeTokens = $db->prepare(
    'UPDATE assessment_exemption_tokens AS t
     INNER JOIN assessment_exemption_requests AS r
        ON r.id = t.request_id
     SET t.revoked_at = ?
     WHERE r.assessment_id = ?
       AND t.used_at IS NULL
       AND t.revoked_at IS NULL'
);

$revokeTokens->execute([$closedAt, $assessmentId]); 
    $close = $db->prepare(
        'UPDATE assessments SET closed_at = ? WHERE id = ?'
    );
    $close->execute([$closedAt, $assessmentId]);

    recordActivity(
        $db,
        $user['id'],
        'Closed assessment',
        'Assessment: ' . $assessment['title']
            . ' | ID: ' . $assessmentId
            . ' | Attempts finalized: ' . count($attempts)
    );

    $db->commit();

    echo json_encode([
        'message' => 'Assessment closed.',
        'closed_at' => $closedAt,
        'submitted_count' => count($attempts),
    ]);

} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Could not close the assessment.']);
}