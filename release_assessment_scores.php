<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failRelease($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failRelease(405, 'Use POST to release scores.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failRelease(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);
$assessmentId = is_array($input) ? ($input['assessment_id'] ?? '') : '';

if (!is_string($assessmentId) ||
    !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $assessmentId
    )) {
    failRelease(400, 'Invalid assessment.');
}

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

try {
    $db = connectDatabase();

    $userQuery = $db->prepare(
        'SELECT id, role, session_version
         FROM users WHERE id = ? LIMIT 1'
    );
    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user ||
        (int) $user['session_version'] !== (int) $_SESSION['session_version']) {
        failRelease(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failRelease(403, 'Access denied.');
    }

    $db->beginTransaction();

    $assessmentQuery = $db->prepare(
        'SELECT id, title, released_at
         FROM assessments
         WHERE id = ? AND teacher_id = ?
           AND status = ? AND score_release = ?
         LIMIT 1
         FOR UPDATE'
    );
    $assessmentQuery->execute([
        $assessmentId, $user['id'], 'Published', 'manual',
    ]);
    $assessment = $assessmentQuery->fetch();

    if (!$assessment) {
        $db->rollBack();
        failRelease(404, 'A manually released assessment was not found.');
    }

    $submittedQuery = $db->prepare(
        'SELECT id FROM assessment_attempts
         WHERE assessment_id = ? AND status = ?
         LIMIT 1'
    );
    $submittedQuery->execute([$assessmentId, 'Submitted']);

    if (!$submittedQuery->fetch()) {
        $db->rollBack();
        failRelease(400, 'No submitted attempts are available.');
    }

    $releasedAt = $assessment['released_at'];

    if ($releasedAt === null) {
                recordActivity(
            $db,
            $user['id'],
            'Released assessment scores',
            'Assessment: ' . $assessment['title']
                . ' | ID: ' . $assessmentId
        );
        $releasedAt = (new DateTimeImmutable(
            'now', new DateTimeZone('Asia/Manila')
        ))->format('Y-m-d H:i:s');

        $update = $db->prepare(
            'UPDATE assessments SET released_at = ? WHERE id = ?'
        );
        $update->execute([$releasedAt, $assessmentId]);
    }

    $db->commit();

    echo json_encode([
        'message' => 'Assessment scores released.',
        'released_at' => $releasedAt,
    ]);

} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Could not release scores.']);
}