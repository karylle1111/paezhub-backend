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

    if ($user['role'] !== 'Admin') {
        http_response_code(403);
        echo json_encode(['error' => 'Only teachers can view these assessments.']);
        exit;
    }

    $assessmentQuery = $db->prepare(
        'SELECT *
         FROM assessments
         WHERE teacher_id = ?
         ORDER BY updated_at DESC, id DESC'
    );
    $assessmentQuery->execute([$user['id']]);
    $assessments = $assessmentQuery->fetchAll();

    $classQuery = $db->prepare(
        'SELECT class_id
         FROM assessment_classes
         WHERE assessment_id = ?
         ORDER BY class_id'
    );

    $questionQuery = $db->prepare(
        'SELECT id, position, question_type, question_text,
                choices, correct_answer, points
         FROM assessment_questions
         WHERE assessment_id = ?
         ORDER BY position'
    );

    foreach ($assessments as &$assessment) {
        $classQuery->execute([$assessment['id']]);
        $assessment['class_ids'] = array_column(
            $classQuery->fetchAll(),
            'class_id'
        );

        $questionQuery->execute([$assessment['id']]);
        $questions = $questionQuery->fetchAll();

        foreach ($questions as &$question) {
            $question['choices'] = json_decode($question['choices'], true);
            $question['correct_answer'] = json_decode(
                $question['correct_answer'],
                true
            );
        }
        unset($question);

        $assessment['questions'] = $questions;
    }
    unset($assessment);

    echo json_encode(['assessments' => $assessments]);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Assessments are temporarily unavailable.']);
}