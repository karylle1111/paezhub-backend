<?php

// Local development version.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Use POST for recovery.']);
    exit;
}

require __DIR__ . '/database.php';

function recoveryError(int $status, string $message): never
{
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)
    || !isset($input['email'], $input['answers'], $input['newPassword'])
    || !is_string($input['email'])
    || !is_array($input['answers'])
    || !is_string($input['newPassword'])
    || count($input['answers']) !== 3) {
    recoveryError(400, 'Check the recovery information and try again.');
}

$email = strtolower(trim($input['email']));
$password = $input['newPassword'];
$answers = array_values($input['answers']);

if (!filter_var($email, FILTER_VALIDATE_EMAIL)
    || strlen($email) > 254) {
    recoveryError(400, 'Check the recovery information and try again.');
}

if (strlen($password) < 8 || strlen($password) > 72
    || !preg_match('/[A-Z]/', $password)
    || !preg_match('/[a-z]/', $password)
    || !preg_match('/[0-9]/', $password)
    || !preg_match('/[^a-zA-Z0-9\s]/', $password)) {
    recoveryError(400, 'The new password does not meet the requirements.');
}

foreach ($answers as $answer) {
    if (!is_string($answer)
        || trim($answer) === ''
        || strlen($answer) > 72) {
        recoveryError(400, 'Check the recovery information and try again.');
    }
}

try {
    $db = connectDatabase();
    $db->beginTransaction();

    // Lock the account row so concurrent recovery requests cannot
    // bypass the attempt counter.
    $userQuery = $db->prepare(
        'SELECT id FROM users WHERE email = ? LIMIT 1 FOR UPDATE'
    );
    $userQuery->execute([$email]);
    $userId = $userQuery->fetchColumn();

    if (!$userId) {
        $db->rollBack();
        recoveryError(400, 'Recovery could not be completed.');
    }

    $createCounter = $db->prepare(
        'INSERT IGNORE INTO recovery_attempts (user_id) VALUES (?)'
    );
    $createCounter->execute([$userId]);

    $counterQuery = $db->prepare(
        'SELECT failed_attempts, locked_until,
                (locked_until IS NOT NULL AND locked_until > NOW()) AS locked
         FROM recovery_attempts
         WHERE user_id = ?
         FOR UPDATE'
    );
    $counterQuery->execute([$userId]);
    $counter = $counterQuery->fetch();

    if ((int) $counter['locked'] === 1) {
        $db->rollBack();
        recoveryError(429, 'Recovery is temporarily unavailable. Try again later.');
    }

    // A finished lockout starts a new attempt period.
    if ($counter['locked_until'] !== null) {
        $resetCounter = $db->prepare(
            'UPDATE recovery_attempts
             SET failed_attempts = 0, locked_until = NULL
             WHERE user_id = ?'
        );
        $resetCounter->execute([$userId]);
        $counter['failed_attempts'] = 0;
    }

    $questionQuery = $db->prepare(
        'SELECT answer_hash
         FROM user_recovery_questions
         WHERE user_id = ?
         ORDER BY id'
    );
    $questionQuery->execute([$userId]);
    $hashes = $questionQuery->fetchAll(PDO::FETCH_COLUMN);

    $matches = count($hashes) === 3;

    if ($matches) {
        foreach ($answers as $index => $answer) {
            $normalized = mb_strtolower(
                preg_replace('/\s+/u', ' ', trim($answer)),
                'UTF-8'
            );

            if (!password_verify($normalized, $hashes[$index])) {
                $matches = false;
            }
        }
    }

    if (!$matches) {
        $failures = (int) $counter['failed_attempts'] + 1;

        if ($failures >= 5) {
            $updateCounter = $db->prepare(
                'UPDATE recovery_attempts
                 SET failed_attempts = ?, locked_until = DATE_ADD(NOW(), INTERVAL 15 MINUTE)
                 WHERE user_id = ?'
            );
        } else {
            $updateCounter = $db->prepare(
                'UPDATE recovery_attempts
                 SET failed_attempts = ?, locked_until = NULL
                 WHERE user_id = ?'
            );
        }

        $updateCounter->execute([$failures, $userId]);
        $db->commit();

        recoveryError(400, 'Recovery could not be completed.');
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

    if ($passwordHash === false) {
        throw new RuntimeException('Password hashing failed.');
    }

    $updatePassword = $db->prepare(
        'UPDATE users
        SET password_hash = ?, session_version = session_version + 1
         WHERE id = ?'
    );
    $updatePassword->execute([$passwordHash, $userId]);

    $clearCounter = $db->prepare(
        'UPDATE recovery_attempts
         SET failed_attempts = 0, locked_until = NULL
         WHERE user_id = ?'
    );
    $clearCounter->execute([$userId]);

    $db->commit();

    echo json_encode(['message' => 'Password reset successful.']);
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    recoveryError(500, 'Recovery is temporarily unavailable.');
}