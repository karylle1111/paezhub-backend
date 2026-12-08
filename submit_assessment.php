<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failSubmit($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failSubmit(405, 'Use POST to submit an assessment.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failSubmit(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);
$attemptId = is_array($input) ? ($input['attempt_id'] ?? '') : '';

if (!is_string($attemptId) ||
    !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $attemptId
    )) {
    failSubmit(400, 'Invalid attempt ID.');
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
        failSubmit(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Student') {
        failSubmit(403, 'Access denied.');
    }

    $db->beginTransaction();

    $attemptQuery = $db->prepare(
        'SELECT at.id, at.assessment_id, at.status, at.deadline_at,
                at.submitted_at, at.score, at.total_points, at.correct_count,
                at.reopen_score_preserved_at,
                a.title, a.scoring, a.uniform_points, a.score_release,
                a.end_at, a.closed_at, a.release_at, a.released_at
         FROM assessment_attempts AS at
         INNER JOIN assessments AS a ON a.id = at.assessment_id
         WHERE at.id = ?
           AND at.student_id = ?
           AND a.status = ?
         LIMIT 1
         FOR UPDATE'
    );
    $attemptQuery->execute([$attemptId, $user['id'], 'Published']);
    $attempt = $attemptQuery->fetch();

    if (!$attempt) {
        $db->rollBack();
        failSubmit(404, 'Assessment attempt not found.');
    }

    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);

    if ($attempt['status'] === 'InProgress') {
        $questionQuery = $db->prepare(
            'SELECT q.id, q.question_type, q.correct_answer, q.points,
                    ans.response
             FROM assessment_questions AS q
             LEFT JOIN attempt_answers AS ans
               ON ans.question_id = q.id AND ans.attempt_id = ?
             WHERE q.assessment_id = ?
             ORDER BY q.position'
        );
        $questionQuery->execute([$attemptId, $attempt['assessment_id']]);
        $questions = $questionQuery->fetchAll();

        if (!$questions) {
            $db->rollBack();
            failSubmit(400, 'This assessment has no questions.');
        }

        $grade = gradeAssessmentAnswers(
    $questions,
    $attempt['scoring'],
    $attempt['uniform_points']
);

$score = $grade['score'];
$total = $grade['total'];
$correctCount = $grade['correct_count'];

        $submittedAt = $now->format('Y-m-d H:i:s');

        $update = $db->prepare(
            'UPDATE assessment_attempts
             SET status = ?, submitted_at = ?,
                 score = ?, total_points = ?, correct_count = ?
             WHERE id = ? AND status = ?'
        );
        $update->execute([
            'Submitted',
            $submittedAt,
            $score,
            $total,
            $correctCount,
            $attemptId,
            'InProgress',
        ]);

                recordActivity(
            $db,
            $user['id'],
            'Submitted assessment',
            'Assessment: ' . $attempt['title']
                . ' | Attempt ID: ' . $attemptId
        );
        $attempt['status'] = 'Submitted';
        $attempt['submitted_at'] = $submittedAt;
        $attempt['score'] = $score;
        $attempt['total_points'] = $total;
        $attempt['correct_count'] = $correctCount;

    } elseif ($attempt['status'] !== 'Submitted') {
        $db->rollBack();
        failSubmit(403, 'This attempt cannot be submitted.');
    }

    $release = $attempt['score_release'];
    $canViewScore = false;

    if ($release === 'immediate') {
        $canViewScore = true;
    } elseif ($release === 'afterClose') {
        $canViewScore =
            !empty($attempt['reopen_score_preserved_at']) ||
            !empty($attempt['closed_at']) ||
            (
                !empty($attempt['end_at']) &&
                $now >= new DateTimeImmutable(
                    $attempt['end_at'],
                    $timezone
                )
            );
    } elseif ($release === 'scheduled' && !empty($attempt['release_at'])) {
        $canViewScore =
            $now >= new DateTimeImmutable($attempt['release_at'], $timezone);
    } elseif ($release === 'manual' && !empty($attempt['released_at'])) {
        $canViewScore =
            $now >= new DateTimeImmutable($attempt['released_at'], $timezone);
    }

    $result = [
        'message' => 'Assessment submitted.',
        'attempt_id' => $attemptId,
        'submitted_at' => $attempt['submitted_at'],
        'score_released' => $canViewScore,
    ];

    if ($canViewScore) {
        $result['score'] = (float) $attempt['score'];
        $result['total_points'] = (float) $attempt['total_points'];
        $result['correct_count'] = (int) $attempt['correct_count'];
    }

    $db->commit();

    echo json_encode($result);

} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Could not submit the assessment.']);
}