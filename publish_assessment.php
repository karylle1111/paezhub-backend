<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failPublish($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failPublish(405, 'Use POST to publish an assessment.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failPublish(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);
$id = is_array($input) ? ($input['id'] ?? '') : '';

if (!is_string($id) ||
    !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $id
    )) {
    failPublish(400, 'Invalid assessment ID.');
}

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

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
        failPublish(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failPublish(403, 'Access denied.');
    }

    $db->beginTransaction();

    $assessmentQuery = $db->prepare(
        'SELECT *
         FROM assessments
         WHERE id = ? AND teacher_id = ?
         LIMIT 1
         FOR UPDATE'
    );
    $assessmentQuery->execute([$id, $user['id']]);
    $assessment = $assessmentQuery->fetch();

    if (!$assessment || $assessment['status'] !== 'Draft') {
        $db->rollBack();
        failPublish(404, 'Draft assessment not found.');
    }

    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);

    if (trim($assessment['title']) === '' ||
        empty($assessment['start_at']) ||
        empty($assessment['end_at'])) {
        $db->rollBack();
        failPublish(400, 'Add a title, start time, and end time.');
    }

    $start = new DateTimeImmutable($assessment['start_at'], $timezone);
    $end = new DateTimeImmutable($assessment['end_at'], $timezone);

    if ($start < $now || $end <= $start) {
        $db->rollBack();
        failPublish(400, 'Choose a future start time and a later end time.');
    }

    if ($assessment['score_release'] === 'scheduled') {
        if (empty($assessment['release_at']) ||
            new DateTimeImmutable($assessment['release_at'], $timezone) < $end) {
            $db->rollBack();
            failPublish(400, 'Schedule score release for the end time or later.');
        }
    }

    $allowedMinutes = intdiv(
        $end->getTimestamp() - $start->getTimestamp(),
        60
    );

    if ((int) $assessment['is_asynchronous'] === 1) {
        $minutes = (int) $assessment['time_limit_minutes'];
        $maximumMinutes = min(300, $allowedMinutes);

        if ($minutes < 1 || $minutes > $maximumMinutes) {
            $db->rollBack();
            failPublish(
                400,
                'The time limit must be between 1 and '
                    . $maximumMinutes
                    . ' minutes for this schedule.'
            );
        }
    }

    $classQuery = $db->prepare(
        'SELECT c.id, c.teacher_id, c.archived_at
         FROM assessment_classes AS ac
         INNER JOIN classes AS c ON c.id = ac.class_id
         WHERE ac.assessment_id = ?'
    );
    $classQuery->execute([$id]);
    $classes = $classQuery->fetchAll();

    if (!$classes) {
        $db->rollBack();
        failPublish(400, 'Select at least one class.');
    }

    foreach ($classes as $class) {
        if ($class['teacher_id'] !== $user['id'] ||
            $class['archived_at'] !== null) {
            $db->rollBack();
            failPublish(400, 'A selected class is unavailable.');
        }
    }

    $questionQuery = $db->prepare(
        'SELECT question_type, question_text, choices, correct_answer, points
         FROM assessment_questions
         WHERE assessment_id = ?
         ORDER BY position'
    );
    $questionQuery->execute([$id]);
    $questions = $questionQuery->fetchAll();

    if (!$questions || count($questions) > 100) {
        $db->rollBack();
        failPublish(400, 'Add between 1 and 100 questions.');
    }

    foreach ($questions as $question) {
        $kind = $question['question_type'];
        $choices = json_decode($question['choices'], true);
        $answer = json_decode($question['correct_answer'], true);

        if (trim($question['question_text']) === '' ||
            (int) $question['points'] < 1 ||
            !is_array($choices)) {
            $db->rollBack();
            failPublish(400, 'Check the question text, choices, and points.');
        }

        if ($kind === 'text') {
            if (!is_string($answer) || trim($answer) === '') {
                $db->rollBack();
                failPublish(400, 'Enter an accepted answer for each text question.');
            }
            continue;
        }

        if (!in_array($kind, ['single', 'boolean', 'multiple'], true) ||
            count($choices) < 2 || count($choices) > 26) {
            $db->rollBack();
            failPublish(400, 'Check the question type and options.');
        }

        foreach ($choices as $choice) {
            if (!is_string($choice) || trim($choice) === '') {
                $db->rollBack();
                failPublish(400, 'Fill in every answer option.');
            }
        }

        $validAnswers = array_slice(range('A', 'Z'), 0, count($choices));
        $answers = $kind === 'multiple' ? $answer : [$answer];

        if (!is_array($answers) || !$answers) {
            $db->rollBack();
            failPublish(400, 'Select the correct answer for every question.');
        }

        foreach ($answers as $selected) {
            if (!is_string($selected) ||
                !in_array($selected, $validAnswers, true)) {
                $db->rollBack();
                failPublish(400, 'Check the selected correct answers.');
            }
        }
    }

    $update = $db->prepare(
        'UPDATE assessments
         SET status = ?
         WHERE id = ? AND teacher_id = ? AND status = ?'
    );
    $update->execute(['Published', $id, $user['id'], 'Draft']);

    recordActivity(
        $db,
        $user['id'],
        'Published assessment',
        'Assessment: ' . $assessment['title'] . ' | ID: ' . $id
    );

    $db->commit();

    echo json_encode([
        'message' => 'Assessment published.',
        'id' => $id,
    ]);

} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Could not publish the assessment.']);
}