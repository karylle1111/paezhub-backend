<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$db = null;

function failDemotion(int $status, string $message): never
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
    failDemotion(405, 'Use POST to change an account role.');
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
    failDemotion(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    failDemotion(400, 'Invalid account information.');
}

$targetId = $input['user_id'] ?? '';
$expectedRole = $input['expected_role'] ?? '';
$password = $input['current_password'] ?? '';

if (
    !is_string($targetId) ||
    !preg_match(
        '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i',
        $targetId
    ) ||
    !is_string($expectedRole) ||
    !in_array($expectedRole, ['Admin', 'Superadmin'], true) ||
    !is_string($password) ||
    $password === '' ||
    strlen($password) > 72 ||
    str_contains($password, "\0")
) {
    failDemotion(400, 'Choose an account and enter your current password.');
}

if ($targetId === $actorId) {
    failDemotion(403, 'You cannot demote your own account.');
}

require __DIR__ . '/database.php';

try {
    $db = connectDatabase();
    $db->beginTransaction();

    $query = $db->prepare(
        'SELECT id, email, role, password_hash, session_version,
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
        failDemotion(401, 'Your session has expired.');
    }

    if ($actor['role'] !== 'Superadmin') {
        failDemotion(403, 'Only Super Admin can demote staff.');
    }

    $createCounter = $db->prepare(
        'INSERT IGNORE INTO login_attempts (user_id) VALUES (?)'
    );
    $createCounter->execute([$actorId]);

    $counterQuery = $db->prepare(
        'SELECT failed_attempts, locked_until,
                (locked_until IS NOT NULL AND locked_until > NOW()) AS locked
         FROM login_attempts
         WHERE user_id = ?
         FOR UPDATE'
    );
    $counterQuery->execute([$actorId]);
    $counter = $counterQuery->fetch();

    if ((int) $counter['locked'] === 1) {
        failDemotion(
            429,
            'Password verification is temporarily locked. Try again later.'
        );
    }

    $failures = $counter['locked_until'] !== null
        ? 0
        : (int) $counter['failed_attempts'];

    if (!password_verify($password, $actor['password_hash'])) {
        $failures++;

        $updateCounter = $db->prepare(
            'UPDATE login_attempts
             SET failed_attempts = ?,
                 locked_until = CASE
                     WHEN ? >= 5 THEN DATE_ADD(NOW(), INTERVAL 15 MINUTE)
                     ELSE NULL
                 END
             WHERE user_id = ?'
        );
        $updateCounter->execute([$failures, $failures, $actorId]);

        $db->commit();

        failDemotion(
            $failures >= 5 ? 429 : 403,
            $failures >= 5
                ? 'Too many incorrect passwords. Try again in 15 minutes.'
                : 'Your current password is incorrect.'
        );
    }

    if (!$target) {
        failDemotion(404, 'This account no longer exists.');
    }

    if (
        $target['role'] !== $expectedRole ||
        $target['suspended_at'] !== null ||
        $target['deleted_at'] !== null
    ) {
        failDemotion(
            409,
            'The account role or status changed. Refresh the list.'
        );
    }

    $newRole = $target['role'] === 'Superadmin'
        ? 'Admin'
        : 'Student';

    if ($newRole === 'Student') {
        $ownership = $db->prepare(
            'SELECT
                EXISTS(
                    SELECT 1 FROM classes WHERE teacher_id = ?
                ) AS owns_classes,
                EXISTS(
                    SELECT 1 FROM assessments WHERE teacher_id = ?
                ) AS owns_assessments'
        );
        $ownership->execute([$targetId, $targetId]);
        $owned = $ownership->fetch();

        if ($owned['owns_classes'] || $owned['owns_assessments']) {
            failDemotion(
                409,
                'This teacher still owns classes or assessments. Ownership must be reassigned before demotion.'
            );
        }
    }

    $update = $db->prepare(
        'UPDATE users
         SET role = ?, session_version = session_version + 1
         WHERE id = ?'
    );
    $update->execute([$newRole, $targetId]);

    $timezone = new DateTimeZone('Asia/Manila');
    $now = (new DateTimeImmutable('now', $timezone))
        ->format('Y-m-d H:i:s');

    $audit = $db->prepare(
        'INSERT INTO account_role_audit
         (id, user_id, changed_by, previous_role, new_role, changed_at)
         VALUES (UUID(), ?, ?, ?, ?, ?)'
    );
    $audit->execute([
        $targetId,
        $actorId,
        $target['role'],
        $newRole,
        $now,
    ]);

    $clearCounter = $db->prepare(
        'UPDATE login_attempts
         SET failed_attempts = 0, locked_until = NULL
         WHERE user_id = ?'
    );
    $clearCounter->execute([$actorId]);

    $db->commit();

    echo json_encode([
        'id' => $targetId,
        'email' => $target['email'],
        'previous_role' => $target['role'],
        'role' => $newRole,
        'message' => 'Account role updated. The user must sign in again.',
    ]);
} catch (Throwable $error) {
    failDemotion(500, 'The account role could not be updated.');
}