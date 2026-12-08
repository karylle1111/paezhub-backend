<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$db = null;

function failDeletion(int $status, string $message): never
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
    failDeletion(405, 'Use POST to update an account.');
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
    failDeletion(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (
    !is_array($input) ||
    !array_key_exists('expected_deleted_at', $input)
) {
    failDeletion(400, 'Invalid account information.');
}

$targetId = $input['user_id'] ?? '';
$action = $input['action'] ?? '';
$expectedDeletedAt = $input['expected_deleted_at'];

if (
    !is_string($targetId) ||
    !preg_match(
        '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i',
        $targetId
    ) ||
    !is_string($action) ||
    !in_array($action, ['delete', 'restore'], true) ||
    (
        $expectedDeletedAt !== null &&
        (
            !is_string($expectedDeletedAt) ||
            !preg_match(
                '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
                $expectedDeletedAt
            )
        )
    )
) {
    failDeletion(400, 'Choose a valid account and action.');
}

if ($targetId === $actorId) {
    failDeletion(403, 'You cannot delete your own account.');
}

require __DIR__ . '/database.php';

try {
    $db = connectDatabase();
    $db->beginTransaction();

    $query = $db->prepare(
        'SELECT id, email, role, session_version,
                suspended_at, deleted_at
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
        $actor['suspended_at'] !== null ||
        $actor['deleted_at'] !== null
    ) {
        failDeletion(401, 'Your session has expired.');
    }

    if ($actor['role'] !== 'Superadmin') {
        failDeletion(403, 'Only Super Admin can delete or restore accounts.');
    }

    if (!$target) {
        failDeletion(404, 'This account no longer exists.');
    }

    if ($target['role'] !== 'Student') {
        failDeletion(403, 'This action is available for student accounts only.');
    }

    if ($target['deleted_at'] !== $expectedDeletedAt) {
        failDeletion(
            409,
            'This account changed. Refresh the account list and try again.'
        );
    }

    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);
    $deletedAt = $target['deleted_at'];

    if ($action === 'delete') {
        if ($deletedAt !== null) {
            failDeletion(409, 'This account is already deleted.');
        }

        $deletedAt = $now->format('Y-m-d H:i:s');
    } else {
        if ($deletedAt === null) {
            failDeletion(409, 'This account is not deleted.');
        }

        $restoreDeadline = (
            new DateTimeImmutable($deletedAt, $timezone)
        )->modify('+30 days');

        if ($now >= $restoreDeadline) {
            failDeletion(403, 'The 30-day restoration period has ended.');
        }

        $deletedAt = null;
    }

    // Keep the user row and all related assessment records.
    // Existing suspension status is also preserved.
    $update = $db->prepare(
        'UPDATE users
         SET deleted_at = ?,
             deleted_by = ?,
             session_version = session_version + 1
         WHERE id = ?'
    );

    $update->execute([
        $deletedAt,
        $action === 'delete' ? $actorId : null,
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
        $action === 'delete' ? 'Deleted' : 'Restored',
        $now->format('Y-m-d H:i:s'),
    ]);

    $db->commit();

    echo json_encode([
        'id' => $targetId,
        'email' => $target['email'],
        'deleted_at' => $deletedAt,
        'suspended' => $target['suspended_at'] !== null,
        'message' => $action === 'delete'
            ? 'Student account deleted. Restoration is available for 30 days.'
            : 'Student account restored.',
    ]);
} catch (Throwable $error) {
    failDeletion(500, 'The account could not be updated.');
}