<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failAccept($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failAccept(405, 'Use POST to review a request.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failAccept(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);
$requestId = is_array($input) ? ($input['request_id'] ?? '') : '';
$note = is_array($input) ? ($input['note'] ?? '') : '';

if (!is_string($requestId) ||
    !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $requestId
    ) ||
    !is_string($note) || mb_strlen($note) > 500) {
    failAccept(400, 'Invalid review information.');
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
        failAccept(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failAccept(403, 'Access denied.');
    }

    $db->beginTransaction();

    // Lock the request and attempt while reviewing.
    $requestQuery = $db->prepare(
        'SELECT r.id, r.status, r.pending_answers, r.attempt_id,
                at.assessment_id, at.status AS attempt_status,
                at.submitted_at, at.score, at.total_points, at.correct_count,
                a.scoring, a.uniform_points
         FROM answer_recovery_requests AS r
         INNER JOIN assessment_attempts AS at ON at.id = r.attempt_id
         INNER JOIN assessments AS a ON a.id = at.assessment_id
         INNER JOIN classes AS c ON c.id = at.class_id
         WHERE r.id = ?
           AND a.teacher_id = ?
           AND c.teacher_id = ?
         LIMIT 1
         FOR UPDATE'
    );
    $requestQuery->execute([$requestId, $user['id'], $user['id']]);
    $request = $requestQuery->fetch();

    if (!$request) {
        $db->rollBack();
        failAccept(404, 'Recovery request not found.');
    }

    if ($request['status'] !== 'Pending') {
        $db->rollBack();
        failAccept(409, 'This request has already been reviewed.');
    }

    if (!in_array($request['attempt_status'], ['InProgress', 'Submitted'], true)) {
        $db->rollBack();
        failAccept(400, 'This attempt cannot be regraded.');
    }

    $pending = json_decode(
        $request['pending_answers'],
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($pending) || !$pending || count($pending) > 100) {
        $db->rollBack();
        failAccept(400, 'The recovery request contains invalid answers.');
    }

    $questionQuery = $db->prepare(
        'SELECT id, question_type, correct_answer, points
         FROM assessment_questions
         WHERE assessment_id = ?
         ORDER BY position'
    );
    $questionQuery->execute([$request['assessment_id']]);
    $questions = $questionQuery->fetchAll();

    if (!$questions) {
        $db->rollBack();
        failAccept(400, 'The assessment has no questions.');
    }

    $questionIds = array_column($questions, 'id');

    foreach ($pending as $questionId => $answer) {
        if (!in_array($questionId, $questionIds, true) ||
            (!is_string($answer) && !is_array($answer))) {
            $db->rollBack();
            failAccept(400, 'The recovery request contains an invalid answer.');
        }
    }

    // Save the hub's original answers for the audit record.
    $answerQuery = $db->prepare(
        'SELECT question_id, response
         FROM attempt_answers
         WHERE attempt_id = ?
         ORDER BY question_id'
    );
    $answerQuery->execute([$request['attempt_id']]);

    $originalAnswers = [];

    foreach ($answerQuery->fetchAll() as $row) {
        $originalAnswers[$row['question_id']] = json_decode(
            $row['response'],
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);
    $reviewedAt = $now->format('Y-m-d H:i:s');
    $auditId = $db->query('SELECT UUID()')->fetchColumn();

    $audit = $db->prepare(
        'INSERT INTO recovery_review_audit
            (id, request_id, reviewer_id, decision,
             original_attempt_status, original_answers, original_score,
             original_total_points, original_correct_count, reviewed_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $audit->execute([
        $auditId,
        $requestId,
        $user['id'],
        'Accepted',
        $request['attempt_status'],
        json_encode((object) $originalAnswers, JSON_THROW_ON_ERROR),
        $request['score'],
        $request['total_points'],
        $request['correct_count'],
        $reviewedAt,
    ]);

    // Apply recovered answers to this attempt.
    $saveAnswer = $db->prepare(
        'INSERT INTO attempt_answers (attempt_id, question_id, response)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE response = ?'
    );

    $allAnswers = $originalAnswers;

    foreach ($pending as $questionId => $answer) {
        $encoded = json_encode($answer, JSON_THROW_ON_ERROR);

        $saveAnswer->execute([
            $request['attempt_id'],
            $questionId,
            $encoded,
            $encoded,
        ]);

        $allAnswers[$questionId] = $answer;
    }

    // Calculate the score using the server's correct answers.
    $score = 0;
    $total = 0;
    $correctCount = 0;

    foreach ($questions as $question) {
        $points = $request['scoring'] === 'uniform'
            ? (int) $request['uniform_points']
            : (int) $question['points'];

        $total += $points;

        $correct = json_decode(
            $question['correct_answer'],
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $response = $allAnswers[$question['id']] ?? null;
        $isCorrect = false;

        if ($question['question_type'] === 'multiple') {
            if (is_array($correct) && is_array($response)) {
                $correctValues = $correct;
                $responseValues = $response;
                sort($correctValues);
                sort($responseValues);
                $isCorrect = $correctValues === $responseValues;
            }
        } elseif ($question['question_type'] === 'text') {
            if (is_string($correct) && is_string($response)) {
                $isCorrect =
                    mb_strtolower(trim($correct), 'UTF-8') ===
                    mb_strtolower(trim($response), 'UTF-8');
            }
        } elseif (is_string($correct) && is_string($response)) {
            $isCorrect = $correct === $response;
        }

        if ($isCorrect) {
            $score += $points;
            $correctCount++;
        }
    }

    $submittedAt = $request['submitted_at'] ?: $reviewedAt;

    $updateAttempt = $db->prepare(
        'UPDATE assessment_attempts
         SET status = ?, submitted_at = ?,
             score = ?, total_points = ?, correct_count = ?
         WHERE id = ?'
    );
    $updateAttempt->execute([
        'Submitted',
        $submittedAt,
        $score,
        $total,
        $correctCount,
        $request['attempt_id'],
    ]);

    $updateRequest = $db->prepare(
        'UPDATE answer_recovery_requests
         SET status = ?, reviewed_at = ?, reviewed_by = ?, review_note = ?
         WHERE id = ? AND status = ?'
    );
    $updateRequest->execute([
        'Accepted',
        $reviewedAt,
        $user['id'],
        trim($note),
        $requestId,
        'Pending',
    ]);

    $db->commit();

    echo json_encode(['message' => 'Recovered answers accepted and regraded.']);

} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Could not accept the recovery request.']);
}