<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$db = null;

function failReopen(int $status, string $message): never
{
    global $db;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failReopen(405, 'Use POST to reopen an assessment.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

$actorId = $_SESSION['user_id'] ?? null;
$sessionVersion = $_SESSION['session_version'] ?? null;

session_write_close();

if (!$actorId || $sessionVersion === null) {
    failReopen(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (
    !is_array($input) ||
    !array_key_exists('expected_closed_at', $input)
) {
    failReopen(400, 'Invalid reopening information.');
}

$assessmentId = $input['assessment_id'] ?? '';
$newEndMs = $input['end_ms'] ?? null;
$expectedEnd = $input['expected_end_at'] ?? '';
$expectedClosed = $input['expected_closed_at'];

if (
    !is_string($assessmentId) ||
    !preg_match(
        '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i',
        $assessmentId
    ) ||
    !is_int($newEndMs) ||
    !is_string($expectedEnd) ||
    ($expectedClosed !== null && !is_string($expectedClosed))
) {
    failReopen(400, 'Choose an assessment and a valid new end time.');
}

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

try {
    $db = connectDatabase();
    $db->beginTransaction();

    $userQuery = $db->prepare(
        'SELECT role, session_version, suspended_at, deleted_at
         FROM users
         WHERE id = ?
         LIMIT 1 FOR UPDATE'
    );
    $userQuery->execute([$actorId]);
    $user = $userQuery->fetch();

    if (
        !$user ||
        (int) $user['session_version'] !== (int) $sessionVersion ||
        $user['suspended_at'] !== null ||
        $user['deleted_at'] !== null
    ) {
        failReopen(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failReopen(403, 'Only teachers can reopen their assessments.');
    }

    $query = $db->prepare(
        'SELECT a.id, a.title, a.start_at, a.end_at,
                a.closed_at, a.score_release
         FROM assessments AS a
         WHERE a.id = ?
           AND a.teacher_id = ?
           AND a.status = ?
           AND EXISTS (
               SELECT 1
               FROM assessment_classes AS ac
               JOIN classes AS c ON c.id = ac.class_id
               WHERE ac.assessment_id = a.id
                 AND c.teacher_id = ?
                 AND c.archived_at IS NULL
           )
         LIMIT 1 FOR UPDATE'
    );
    $query->execute([
        $assessmentId,
        $actorId,
        'Published',
        $actorId,
    ]);
    $assessment = $query->fetch();

    if (
        !$assessment ||
        !$assessment['start_at'] ||
        !$assessment['end_at']
    ) {
        failReopen(404, 'Published assessment is unavailable.');
    }

    if (
        $assessment['end_at'] !== $expectedEnd ||
        $assessment['closed_at'] !== $expectedClosed
    ) {
        failReopen(
            409,
            'The assessment changed. Refresh it and try again.'
        );
    }

    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);

    $oldEnd = new DateTimeImmutable(
        $assessment['end_at'],
        $timezone
    );
    $start = new DateTimeImmutable(
        $assessment['start_at'],
        $timezone
    );
    $newEnd = (
        new DateTimeImmutable('@' . intdiv($newEndMs, 1000))
    )->setTimezone($timezone);

    if ($assessment['closed_at'] === null && $now < $oldEnd) {
        failReopen(409, 'This assessment is still open.');
    }

    if ($newEnd <= $now || $newEnd <= $start) {
        failReopen(400, 'Choose a new end time after now and the scheduled start.');
    }

    $activeQuery = $db->prepare(
        'SELECT id
         FROM assessment_attempts
         WHERE assessment_id = ? AND status = ?
         LIMIT 1 FOR UPDATE'
    );
    $activeQuery->execute([$assessmentId, 'InProgress']);

    if ($activeQuery->fetch()) {
        failReopen(
            409,
            'Some attempts are still in progress. Wait for automatic submission or close the assessment for everyone first.'
        );
    }

    $nowText = $now->format('Y-m-d H:i:s');
    $newEndText = $newEnd->format('Y-m-d H:i:s');

    if ($assessment['score_release'] === 'afterClose') {
        $preserve = $db->prepare(
            'UPDATE assessment_attempts
             SET reopen_score_preserved_at =
                 COALESCE(reopen_score_preserved_at, ?)
             WHERE assessment_id = ? AND status = ?'
        );
        $preserve->execute([
            $nowText,
            $assessmentId,
            'Submitted',
        ]);
    }

    $revokePins = $db->prepare(
        'UPDATE assessment_pins
         SET revoked_at = ?
         WHERE assessment_id = ? AND revoked_at IS NULL'
    );
    $revokePins->execute([$nowText, $assessmentId]);

    $revokeTokens = $db->prepare(
        'UPDATE assessment_exemption_tokens AS t
         JOIN assessment_exemption_requests AS r
           ON r.id = t.request_id
         SET t.revoked_at = ?
         WHERE r.assessment_id = ?
           AND t.used_at IS NULL
           AND t.revoked_at IS NULL'
    );
    $revokeTokens->execute([$nowText, $assessmentId]);

    $update = $db->prepare(
        'UPDATE assessments
         SET end_at = ?, closed_at = NULL
         WHERE id = ?'
    );
    $update->execute([$newEndText, $assessmentId]);

    $audit = $db->prepare(
        'INSERT INTO assessment_reopen_audit
         (id, assessment_id, reopened_by, previous_end_at,
          previous_closed_at, new_end_at, reopened_at)
         VALUES (UUID(), ?, ?, ?, ?, ?, ?)'
    );
    $audit->execute([
        $assessmentId,
        $actorId,
        $assessment['end_at'],
        $assessment['closed_at'],
        $newEndText,
        $nowText,
    ]);

    recordActivity(
        $db,
        $actorId,
        'Reopened assessment',
        'Assessment: ' . $assessment['title']
            . ' | ID: ' . $assessmentId
            . ' | New closing time: ' . $newEndText . ' PHT'
    );

    $db->commit();

    echo json_encode([
        'assessment_id' => $assessmentId,
        'end_at' => $newEndText,
        'closed_at' => null,
        'message' => 'Assessment reopened. Generate a new Session PIN.',
    ]);
} catch (Throwable $error) {
    failReopen(500, 'The assessment could not be reopened.');
}