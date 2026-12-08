<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['error' => 'Use POST for class actions.']);
    exit;
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

$actorId = $_SESSION['user_id'] ?? null;
$sessionVersion = $_SESSION['session_version'] ?? null;

session_write_close();

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

$db = null;

try {
    if (!$actorId || $sessionVersion === null) {
        throw new RuntimeException('Please sign in.', 401);
    }

    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)
        || !isset(
            $input['class_id'],
            $input['action'],
            $input['expected_archived']
        )
        || !is_string($input['class_id'])
        || !preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $input['class_id']
        )
        || !in_array($input['action'], ['archive', 'restore'], true)
        || !is_bool($input['expected_archived'])) {
        throw new RuntimeException('Invalid class action.', 400);
    }

    $classId = $input['class_id'];
    $action = $input['action'];

    $db = connectDatabase();
    $db->beginTransaction();

    $authQuery = $db->prepare(
        'SELECT role, session_version, suspended_at, deleted_at
         FROM users
         WHERE id = ?
         LIMIT 1 FOR UPDATE'
    );
    $authQuery->execute([$actorId]);
    $actor = $authQuery->fetch();

    if (!$actor
        || (int) $actor['session_version'] !== (int) $sessionVersion
        || $actor['suspended_at'] !== null
        || $actor['deleted_at'] !== null) {
        throw new RuntimeException('Your session has expired.', 401);
    }

    if ($actor['role'] !== 'Admin') {
        throw new RuntimeException(
            'Only the class teacher can perform this action.',
            403
        );
    }

    $classQuery = $db->prepare(
        'SELECT id, subject, archived_at
         FROM classes
         WHERE id = ? AND teacher_id = ?
         LIMIT 1 FOR UPDATE'
    );
    $classQuery->execute([$classId, $actorId]);
    $class = $classQuery->fetch();

    if (!$class) {
        throw new RuntimeException('Class not found.', 404);
    }

    $currentlyArchived = $class['archived_at'] !== null;
    $targetArchived = $action === 'archive';

    if ($currentlyArchived !== $input['expected_archived']) {
        throw new RuntimeException(
            'The class status changed. Reload the class list.',
            409
        );
    }

    if ($currentlyArchived === $targetArchived) {
        throw new RuntimeException(
            'The class is already in that state. Reload the class list.',
            409
        );
    }

    if ($targetArchived) {
        $attemptQuery = $db->prepare(
            "SELECT id
             FROM assessment_attempts
             WHERE class_id = ? AND status = 'InProgress'
             LIMIT 1 FOR UPDATE"
        );
        $attemptQuery->execute([$classId]);

        if ($attemptQuery->fetch()) {
            throw new RuntimeException(
                'This class has unfinished assessments. '
                    . 'Let students submit or close the assessments first.',
                409
            );
        }
    }

    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);

    $archivedAt = $targetArchived
        ? $now->format('Y-m-d H:i:s')
        : null;

    $update = $db->prepare(
        'UPDATE classes
         SET archived_at = ?
         WHERE id = ? AND teacher_id = ?'
    );
    $update->execute([$archivedAt, $classId, $actorId]);

    if ($update->rowCount() !== 1) {
        throw new RuntimeException(
            'The class could not be updated. Reload the list.',
            409
        );
    }

    recordActivity(
        $db,
        $actorId,
        $targetArchived ? 'Deleted class' : 'Restored class',
        'Subject: ' . $class['subject'] . ' | Class ID: ' . $classId
    );

    $db->commit();

    echo json_encode([
        'class_id' => $classId,
        'action' => $action,
        'archived_at' => $archivedAt,
        'archived_at_ms' => $targetArchived
            ? $now->getTimestamp() * 1000
            : null,
        'message' => $targetArchived
            ? 'Class moved to Deleted. Its records were preserved.'
            : 'Class restored.',
    ]);
} catch (Throwable $error) {
    if ($db && $db->inTransaction()) {
        $db->rollBack();
    }

    $conflict = $error instanceof PDOException
        && in_array(
            (int) ($error->errorInfo[1] ?? 0),
            [1205, 1213],
            true
        );

    $status = $conflict
        ? 409
        : (
            !($error instanceof PDOException)
            && in_array($error->getCode(), [400, 401, 403, 404, 409], true)
                ? $error->getCode()
                : 500
        );

    if ($status === 500) {
        error_log('[PAEZ Hub class state] ' . $error->getMessage());
    }

    http_response_code($status);

    echo json_encode([
        'error' => $conflict
            ? 'Another update is in progress. Reload and try again.'
            : (
                $status === 500
                    ? 'The class action is temporarily unavailable.'
                    : $error->getMessage()
            ),
    ]);
}