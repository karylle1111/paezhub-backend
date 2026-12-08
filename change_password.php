<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$db = null;

function failPasswordChange($status, $message) {
    global $db;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failPasswordChange(405, 'Use POST to change your password.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) ||
    !isset($_SESSION['session_version'])) {
    failPasswordChange(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input) ||
    !isset($input['current_password'], $input['new_password']) ||
    !is_string($input['current_password']) ||
    !is_string($input['new_password'])) {
    failPasswordChange(400, 'Enter your current and new passwords.');
}

$currentPassword = $input['current_password'];
$newPassword = $input['new_password'];

if ($currentPassword === '' ||
    strlen($currentPassword) > 72 ||
    str_contains($currentPassword, "\0")) {
    failPasswordChange(400, 'Enter a valid current password.');
}

if (strlen($newPassword) < 8 ||
    strlen($newPassword) > 72 ||
    str_contains($newPassword, "\0") ||
    !preg_match('/[A-Z]/', $newPassword) ||
    !preg_match('/[a-z]/', $newPassword) ||
    !preg_match('/[0-9]/', $newPassword) ||
    !preg_match('/[^a-zA-Z0-9\s]/', $newPassword)) {
    failPasswordChange(
        400,
        'Use 8–72 bytes with uppercase, lowercase, a number, and a special character.'
    );
}

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

try {
    $db = connectDatabase();
    $db->beginTransaction();

    $userQuery = $db->prepare(
        'SELECT id, password_hash, session_version
         FROM users
         WHERE id = ?
         LIMIT 1
         FOR UPDATE'
    );

    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user ||
        (int) $user['session_version'] !==
        (int) $_SESSION['session_version']) {
        failPasswordChange(401, 'Your session has expired.');
    }

    $createCounter = $db->prepare(
        'INSERT IGNORE INTO login_attempts (user_id) VALUES (?)'
    );
    $createCounter->execute([$user['id']]);

    $counterQuery = $db->prepare(
        'SELECT failed_attempts, locked_until,
                (locked_until IS NOT NULL AND locked_until > NOW()) AS locked
         FROM login_attempts
         WHERE user_id = ?
         FOR UPDATE'
    );

    $counterQuery->execute([$user['id']]);
    $counter = $counterQuery->fetch();

    if ((int) $counter['locked'] === 1) {
        failPasswordChange(
            429,
            'Password verification is temporarily locked. Try again later.'
        );
    }

    $failures = $counter['locked_until'] !== null
        ? 0
        : (int) $counter['failed_attempts'];

    if (!password_verify($currentPassword, $user['password_hash'])) {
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

        $updateCounter->execute([
            $failures,
            $failures,
            $user['id'],
        ]);

        $db->commit();

        failPasswordChange(
            $failures >= 5 ? 429 : 403,
            $failures >= 5
                ? 'Too many incorrect passwords. Try again in 15 minutes.'
                : 'Your current password is incorrect.'
        );
    }

    if (password_verify($newPassword, $user['password_hash'])) {
        failPasswordChange(
            400,
            'Choose a new password different from your current password.'
        );
    }

    $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);

    if ($passwordHash === false) {
        throw new RuntimeException('Password hashing failed.');
    }

    $updatePassword = $db->prepare(
        'UPDATE users
         SET password_hash = ?,
             session_version = session_version + 1
         WHERE id = ?'
    );

    $updatePassword->execute([$passwordHash, $user['id']]);

    $clearCounter = $db->prepare(
        'UPDATE login_attempts
         SET failed_attempts = 0, locked_until = NULL
         WHERE user_id = ?'
    );
    $clearCounter->execute([$user['id']]);

    recordActivity(
        $db,
        $user['id'],
        'Changed password',
        'Successfully changed the account password.'
    );

    $db->commit();

    $_SESSION['session_version'] = (int) $user['session_version'] + 1;

    echo json_encode([
        'message' => 'Password changed successfully.',
    ]);

} catch (Throwable $error) {
    failPasswordChange(500, 'Could not change your password. Please try again.');
}