<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$db = null;

function failSuspension(int $status, string $message): never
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
    failSuspension(405, 'Use POST to update an account.');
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
    failSuspension(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    failSuspension(400, 'Invalid account information.');
}

$targetId = $input['user_id'] ?? '';
$action = $input['action'] ?? '';
$expectedSuspended = $input['expected_suspended'] ?? null;

if (
    !is_string($targetId) ||
    !preg_match(
        '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i',
        $targetId
    ) ||
    !is_string($action) ||
    !in_array($action, ['suspend', 'resume'], true) ||
    !is_bool($expectedSuspended)
) {
    failSuspension(400, 'Choose a valid account and action.');
}

if ($targetId === $actorId) {
    failSuspension(403, 'You cannot suspend your own account.');
}

require __DIR__ . '/database.php';

try {
    $db = connectDatabase();
    $db->beginTransaction();

    // Lock both accounts in a consistent order.
    $query = $db->prepare(
                'SELECT id, email, role, session_version, suspended_at, deleted_at
         FROM users
         WHERE id IN (?, ?)
         ORDER BY id
         FOR UPDATE'
    );
    $query->execute([$actorId, $targetId]);

    $users = [];

    foreach ($query->fetchAll() as $user) {
        $users[$user['id']] = $user;
    }

    $actor = $users[$actorId] ?? null;
    $target = $users[$targetId] ?? null;

    if (
        !$actor ||
        (int) $actor['session_version'] !== (int) $sessionVersion ||
        $actor['suspended_at'] !== null
    ) {
        failSuspension(401, 'Your session has expired.');
    }

    if ($actor['role'] !== 'Superadmin') {
        failSuspension(403, 'Only Super Admin can update account access.');
    }

    if (!$target) {
        failSuspension(404, 'This account no longer exists.');
    }

    if ($target['role'] !== 'Student') {
        failSuspension(403, 'This action is available for student accounts only.');
    }
    if ($target['deleted_at'] !== null) {
        failSuspension(
            409,
            'This account is deleted. Restore it before changing suspension.'
        );
    }
    $currentlySuspended = $target['suspended_at'] !== null;
    $suspend = $action === 'suspend';

    if ($currentlySuspended !== $expectedSuspended) {
        failSuspension(
            409,
            'This account changed. Refresh the account list and try again.'
        );
    }

    if ($currentlySuspended !== $suspend) {
        $timezone = new DateTimeZone('Asia/Manila');
        $now = (new DateTimeImmutable('now', $timezone))
            ->format('Y-m-d H:i:s');

        $update = $db->prepare(
            'UPDATE users
             SET suspended_at = ?,
                 suspended_by = ?,
                 session_version = session_version + 1
             WHERE id = ?'
        );

        $update->execute([
            $suspend ? $now : null,
            $suspend ? $actorId : null,
            $targetId,
        ]);

        $audit = $db->prepare(
            'INSERT INTO account_status_audit
             (id, user_id, changed_by, action, changed_at)
             VALUES (UUID(), ?, ?, ?, ?)'
        );

        $audit->execute([
            $targetId,
            $actorId,
            $suspend ? 'Suspended' : 'Resumed',
            $now,
        ]);
    }

    $db->commit();

    echo json_encode([
        'id' => $targetId,
        'email' => $target['email'],
        'suspended' => $suspend,
        'message' => $suspend
            ? 'Student account suspended.'
            : 'Student account access restored.',
    ]);
} catch (Throwable $error) {
    failSuspension(500, 'Account access could not be updated.');
}