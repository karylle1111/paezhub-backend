<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failReview($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failReview(405, 'Use POST to review a request.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failReview(401, 'Please sign in.');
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
    failReview(400, 'Invalid review information.');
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
        failReview(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failReview(403, 'Access denied.');
    }

    $db->beginTransaction();

    $requestQuery = $db->prepare(
        'SELECT r.id, r.status, r.attempt_id,
                at.status AS attempt_status,
                at.score, at.total_points, at.correct_count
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
        failReview(404, 'Recovery request not found.');
    }

    if ($request['status'] !== 'Pending') {
        $db->rollBack();
        failReview(409, 'This request has already been reviewed.');
    }

    $answerQuery = $db->prepare(
        'SELECT question_id, response
         FROM attempt_answers
         WHERE attempt_id = ?
         ORDER BY question_id'
    );
    $answerQuery->execute([$request['attempt_id']]);
    $rows = $answerQuery->fetchAll();

    $originalAnswers = [];

    foreach ($rows as $row) {
        $originalAnswers[$row['question_id']] = json_decode(
            $row['response'],
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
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
        'Rejected',
        $request['attempt_status'],
        json_encode((object) $originalAnswers, JSON_THROW_ON_ERROR),
        $request['score'],
        $request['total_points'],
        $request['correct_count'],
        $reviewedAt,
    ]);

    $update = $db->prepare(
        'UPDATE answer_recovery_requests
         SET status = ?, reviewed_at = ?, reviewed_by = ?, review_note = ?
         WHERE id = ? AND status = ?'
    );
    $update->execute([
        'Rejected',
        $reviewedAt,
        $user['id'],
        trim($note),
        $requestId,
        'Pending',
    ]);

    $db->commit();

    echo json_encode(['message' => 'Recovery request rejected.']);

} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Could not review the recovery request.']);
}