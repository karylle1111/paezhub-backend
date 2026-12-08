<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Use POST to sign in.']);
    exit;
}

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)
    || !isset($input['email'], $input['password'])
    || !is_string($input['email'])
    || !is_string($input['password'])) {
    http_response_code(400);
    echo json_encode(['error' => 'Enter a valid email and password.']);
    exit;
}

$email = strtolower(trim($input['email']));
$password = $input['password'];

if (!filter_var($email, FILTER_VALIDATE_EMAIL)
    || strlen($email) > 254
    || $password === ''
    || strlen($password) > 72) {
    http_response_code(400);
    echo json_encode(['error' => 'Enter a valid email and password.']);
    exit;
}

try {
    $db = connectDatabase();
    $db->beginTransaction();

    // Lock this account while checking and updating its attempt counter.
    $statement = $db->prepare(
        'SELECT id, email, password_hash, role, session_version,
                suspended_at, deleted_at
         FROM users
         WHERE email = ?
         LIMIT 1 FOR UPDATE'
    );

    $statement->execute([$email]);
    $user = $statement->fetch();

    if (!$user) {
        $db->rollBack();
        http_response_code(401);
        echo json_encode(['error' => 'Incorrect email or password.']);
        exit;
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
        $db->rollBack();
        http_response_code(429);
        echo json_encode([
            'error' => 'Login is temporarily unavailable. Try again later.'
        ]);
        exit;
    }

    // When a lockout expires, start a new attempt period.
    if ($counter['locked_until'] !== null) {
        $resetCounter = $db->prepare(
            'UPDATE login_attempts
             SET failed_attempts = 0, locked_until = NULL
             WHERE user_id = ?'
        );
        $resetCounter->execute([$user['id']]);
        $counter['failed_attempts'] = 0;
    }

    if (!password_verify($password, $user['password_hash'])) {
        $failures = (int) $counter['failed_attempts'] + 1;

        if ($failures >= 5) {
            $updateCounter = $db->prepare(
                'UPDATE login_attempts
                 SET failed_attempts = ?,
                     locked_until = DATE_ADD(NOW(), INTERVAL 15 MINUTE)
                 WHERE user_id = ?'
            );
        } else {
            $updateCounter = $db->prepare(
                'UPDATE login_attempts
                 SET failed_attempts = ?, locked_until = NULL
                 WHERE user_id = ?'
            );
        }

        $updateCounter->execute([$failures, $user['id']]);
        $db->commit();

        http_response_code(401);
        echo json_encode(['error' => 'Incorrect email or password.']);
        exit;
    }

    if ($user['deleted_at'] !== null) {
        $db->rollBack();

        http_response_code(403);
        echo json_encode([
            'error' => 'Your account is unavailable. Contact your school administrator.',
        ]);
        exit;
    }

    if ($user['suspended_at'] !== null) {
        $db->rollBack();

        http_response_code(403);
        echo json_encode([
            'error' => 'Your account is suspended. Contact your school administrator.',
        ]);
        exit;
    }

    $clearCounter = $db->prepare(
        'UPDATE login_attempts
         SET failed_attempts = 0, locked_until = NULL
         WHERE user_id = ?'
    );
    $clearCounter->execute([$user['id']]);

    recordActivity(
        $db,
        $user['id'],
        'Signed in',
        'Successful account sign-in.'
    );

    $db->commit();

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => $isHttps,
    ]);

    session_start();
    session_regenerate_id(true);

    $_SESSION['user_id'] = $user['id'];
    $_SESSION['role'] = $user['role'];
    $_SESSION['session_version'] = (int) $user['session_version'];

    echo json_encode([
        'message' => 'Login successful.',
        'user' => [
            'id' => $user['id'],
            'email' => $user['email'],
            'role' => $user['role'],
        ],
    ]);
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    error_log('Login error: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Login is temporarily unavailable.']);
}