<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$db = null;

function failSubmissionReview($status, $message) {
    global $db;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failSubmissionReview(405, 'Use GET to review a submission.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) ||
    !isset($_SESSION['session_version'])) {
    failSubmissionReview(401, 'Please sign in.');
}

$attemptId = $_GET['attempt_id'] ?? '';

if (!is_string($attemptId) ||
    !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $attemptId
    )) {
    failSubmissionReview(400, 'Invalid attempt ID.');
}

require __DIR__ . '/database.php';
require __DIR__ . '/grade_assessment.php';

try {
    $db = connectDatabase();

    $userQuery = $db->prepare(
        'SELECT id, role, session_version
         FROM users WHERE id = ? LIMIT 1'
    );
    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user ||
        (int) $user['session_version'] !==
        (int) $_SESSION['session_version']) {
        failSubmissionReview(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failSubmissionReview(403, 'Only teachers can review submissions.');
    }

    $db->beginTransaction();

    $attemptQuery = $db->prepare(
        'SELECT
            at.id,
            at.assessment_id,
            at.status,
            at.score,
            at.total_points,
            at.correct_count,
            at.started_at,
            at.submitted_at,
            a.title AS assessment_title,
            a.scoring,
            a.uniform_points,
            c.subject,
            c.section,
            u.first_name,
            u.last_name,
            u.email AS student_email
         FROM assessment_attempts AS at
         INNER JOIN assessments AS a ON a.id = at.assessment_id
         INNER JOIN classes AS c ON c.id = at.class_id
         INNER JOIN users AS u ON u.id = at.student_id
         WHERE at.id = ?
           AND at.status = ?
           AND c.teacher_id = ?
           AND a.teacher_id = ?
         LIMIT 1
         FOR SHARE'
    );

    $attemptQuery->execute([
        $attemptId,
        'Submitted',
        $user['id'],
        $user['id'],
    ]);
    $attempt = $attemptQuery->fetch();

    if (!$attempt) {
        failSubmissionReview(404, 'Submitted assessment not found.');
    }

    $questionQuery = $db->prepare(
        'SELECT
            q.id,
            q.position,
            q.question_type,
            q.question_text,
            q.choices,
            q.correct_answer,
            q.points,
            ans.response
         FROM assessment_questions AS q
         LEFT JOIN attempt_answers AS ans
            ON ans.question_id = q.id
           AND ans.attempt_id = ?
         WHERE q.assessment_id = ?
         ORDER BY q.position'
    );

    $questionQuery->execute([
        $attemptId,
        $attempt['assessment_id'],
    ]);

    $questions = [];

    foreach ($questionQuery->fetchAll() as $question) {
        $grade = gradeAssessmentAnswers(
            [$question],
            $attempt['scoring'],
            $attempt['uniform_points']
        );

        $questions[] = [
            'id' => $question['id'],
            'position' => (int) $question['position'],
            'question_type' => $question['question_type'],
            'question_text' => $question['question_text'],
            'choices' => json_decode(
                $question['choices'], true, 512, JSON_THROW_ON_ERROR
            ),
            'response' => $question['response'] === null
                ? null
                : json_decode(
                    $question['response'], true, 512, JSON_THROW_ON_ERROR
                ),
            'correct_answer' => json_decode(
                $question['correct_answer'], true, 512, JSON_THROW_ON_ERROR
            ),
            'points' => $grade['total'],
            'earned_points' => $grade['score'],
            'is_correct' => $grade['correct_count'] === 1,
        ];
    }

    unset($attempt['scoring'], $attempt['uniform_points']);

    $db->commit();

    echo json_encode([
        'submission' => $attempt,
        'questions' => $questions,
    ]);

} catch (Throwable $error) {
    failSubmissionReview(500, 'Could not load the submitted answers.');
}