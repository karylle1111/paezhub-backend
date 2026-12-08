<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failRecoveryList($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failRecoveryList(405, 'Use GET to load recovery requests.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failRecoveryList(401, 'Please sign in.');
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
        failRecoveryList(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failRecoveryList(403, 'Access denied.');
    }

    $requestQuery = $db->prepare(
        'SELECT r.id, r.attempt_id, r.pending_answers, r.status,
                r.requested_at, at.student_id, at.status AS attempt_status,
                a.title AS assessment_title,
                c.subject, c.section,
                u.first_name, u.middle_name, u.last_name, u.name_suffix
         FROM answer_recovery_requests AS r
         INNER JOIN assessment_attempts AS at ON at.id = r.attempt_id
         INNER JOIN assessments AS a ON a.id = at.assessment_id
         INNER JOIN classes AS c ON c.id = at.class_id
         INNER JOIN users AS u ON u.id = at.student_id
         WHERE a.teacher_id = ?
           AND c.teacher_id = ?
           AND r.status = ?
         ORDER BY r.requested_at, r.id'
    );

    $requestQuery->execute([$user['id'], $user['id'], 'Pending']);
    $requests = $requestQuery->fetchAll();

    $questionQuery = $db->prepare(
        'SELECT q.id, q.question_text, ans.response AS saved_response
         FROM assessment_attempts AS at
         INNER JOIN assessment_questions AS q
             ON q.assessment_id = at.assessment_id
         LEFT JOIN attempt_answers AS ans
             ON ans.question_id = q.id AND ans.attempt_id = at.id
         WHERE at.id = ?
         ORDER BY q.position'
    );

    foreach ($requests as &$request) {
        $pendingAnswers = json_decode(
            $request['pending_answers'],
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $questionQuery->execute([$request['attempt_id']]);
        $questions = $questionQuery->fetchAll();
        $recovered = [];

        foreach ($questions as $question) {
            if (!array_key_exists($question['id'], $pendingAnswers)) {
                continue;
            }

            $recovered[] = [
                'question_id' => $question['id'],
                'question_text' => $question['question_text'],
                'saved_response' => $question['saved_response'] === null
                    ? null
                    : json_decode(
                        $question['saved_response'],
                        true,
                        512,
                        JSON_THROW_ON_ERROR
                    ),
                'recovered_response' => $pendingAnswers[$question['id']],
            ];
        }

        unset($request['pending_answers']);
        $request['answers'] = $recovered;
    }
    unset($request);

    echo json_encode(['requests' => $requests]);

} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not load recovery requests.']);
}