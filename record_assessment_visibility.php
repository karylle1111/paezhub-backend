<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failVisibility($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failVisibility(405, 'Use POST to record an event.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failVisibility(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    failVisibility(400, 'Invalid request.');
}

$eventId = $input['event_id'] ?? '';
$attemptId = $input['attempt_id'] ?? '';
$eventType = $input['event_type'] ?? '';
$occurredMs = $input['occurred_ms'] ?? null;
$eventVersion = $input['lock_version'] ?? 0;

$uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

if (!is_string($eventId) || !preg_match($uuidPattern, $eventId) ||
    !is_string($attemptId) || !preg_match($uuidPattern, $attemptId) ||
    !in_array($eventType, ['hidden', 'visible'], true) ||
    !is_int($occurredMs) ||
    $occurredMs < 946684800000 || $occurredMs >= 4102444800000 ||
    !is_int($eventVersion) || $eventVersion < 0 ||
    $eventVersion > 4294967295) {
    failVisibility(400, 'Invalid visibility event.');
}

require __DIR__ . '/database.php';
require __DIR__ . '/assessment_exemption_access.php';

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
        failVisibility(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Student') {
        failVisibility(403, 'Access denied.');
    }

    $db->beginTransaction();

    // Serialize event recording and unlocks for this attempt.
    $attemptQuery = $db->prepare(
        'SELECT at.id, at.status, at.deadline_at,
        at.assessment_id, at.class_id, at.exemption_token_id,
                at.visibility_hidden_count,
                at.visibility_lock_version,
                at.visibility_locked_at,
a.end_at, a.closed_at, a.auto_lock_enabled
         FROM assessment_attempts AS at
         INNER JOIN assessments AS a ON a.id = at.assessment_id
         INNER JOIN classes AS c ON c.id = at.class_id
         INNER JOIN class_enrollments AS e
             ON e.class_id = at.class_id
             AND e.student_id = at.student_id
         WHERE at.id = ?
           AND at.student_id = ?
           AND at.status IN (?, ?)
           AND a.status = ?
           AND c.archived_at IS NULL
         LIMIT 1
         FOR UPDATE'
    );

    $attemptQuery->execute([
        $attemptId, $user['id'], 'InProgress', 'Submitted', 'Published',
    ]);
    $attempt = $attemptQuery->fetch();

    if (!$attempt) {
        $db->rollBack();
        failVisibility(403, 'This attempt is unavailable.');
    }

    $existingQuery = $db->prepare(
        'SELECT attempt_id, event_type
         FROM assessment_visibility_events
         WHERE id = ? LIMIT 1'
    );
    $existingQuery->execute([$eventId]);
    $existing = $existingQuery->fetch();

    if ($existing &&
        ($existing['attempt_id'] !== $attemptId ||
         $existing['event_type'] !== $eventType)) {
        $db->rollBack();
        failVisibility(400, 'This event ID was already used.');
    }

    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);
    $access = resolveAssessmentAttemptAccess(
    $db,
    $attempt,
    $user['id'],
    $timezone
);

    // Retried events are acknowledged without counting them again.
    if (!$existing) {
        $occurredAt = (new DateTimeImmutable(
            '@' . intdiv($occurredMs, 1000)
        ))->setTimezone($timezone);

        $insert = $db->prepare(
            'INSERT INTO assessment_visibility_events
                (id, attempt_id, event_type, occurred_at)
             VALUES (?, ?, ?, ?)'
        );
        $insert->execute([
            $eventId,
            $attemptId,
            $eventType,
            $occurredAt->format('Y-m-d H:i:s'),
        ]);

$canCount =
    (bool) $attempt['auto_lock_enabled'] &&
    $eventType === 'hidden' &&
    $attempt['status'] === 'InProgress' &&
    !$access['closed'] &&
    $attempt['visibility_locked_at'] === null &&
    $eventVersion === (int) $attempt['visibility_lock_version'] &&
    $now < new DateTimeImmutable($attempt['deadline_at'], $timezone) &&
    $now < $access['end'];

        if ($canCount) {
            $count = min(3, (int) $attempt['visibility_hidden_count'] + 1);
            $lockedAt = $count >= 3
                ? $now->format('Y-m-d H:i:s')
                : null;

            $update = $db->prepare(
                'UPDATE assessment_attempts
                 SET visibility_hidden_count = ?,
                     visibility_locked_at = ?
                 WHERE id = ?'
            );
            $update->execute([$count, $lockedAt, $attemptId]);
            if ($lockedAt !== null) {
    $lockEvent = $db->prepare(
        'INSERT INTO assessment_lock_events
            (id, attempt_id, lock_version, locked_at)
         VALUES (?, ?, ?, ?)'
    );

    $lockEvent->execute([
        $eventId,
        $attemptId,
        (int) $attempt['visibility_lock_version'],
        $lockedAt,
    ]);
}

            $attempt['visibility_hidden_count'] = $count;
            $attempt['visibility_locked_at'] = $lockedAt;
        }
    }

    $db->commit();

    echo json_encode([
        'message' => 'Event recorded.',
        'hidden_count' => (int) $attempt['visibility_hidden_count'],
        'lock_version' => (int) $attempt['visibility_lock_version'],
        'locked' => $attempt['visibility_locked_at'] !== null,
    ]);

} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Could not record the visibility event.']);
}