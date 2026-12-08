<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$db = null;

function failProfileUpdate($status, $message) {
    global $db;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failProfileUpdate(405, 'Use POST to update your profile.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) ||
    !isset($_SESSION['session_version'])) {
    failProfileUpdate(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input) ||
    !isset($input['profile']) ||
    !is_array($input['profile'])) {
    failProfileUpdate(400, 'Invalid profile information.');
}

$profile = [];

foreach ([
    'first', 'middle', 'last', 'suffix', 'sex', 'birthdate',
] as $field) {
    if (!isset($input['profile'][$field]) ||
        !is_string($input['profile'][$field])) {
        failProfileUpdate(400, 'Please complete your profile information.');
    }

    $profile[$field] = trim($input['profile'][$field]);
}

$namePattern = '/^[\p{L}][\p{L} -]{0,98}$/u';

if (!preg_match($namePattern, $profile['first']) ||
    !preg_match($namePattern, $profile['last']) ||
    ($profile['middle'] !== '' &&
     !preg_match('/^[\p{L}]{1,2}$/u', $profile['middle'])) ||
    mb_strlen($profile['suffix']) > 12 ||
    preg_match('/[\x00-\x1F\x7F]/u', $profile['suffix']) ||
    !in_array($profile['sex'], ['Male', 'Female'], true)) {
    failProfileUpdate(400, 'Please check your name and gender.');
}

$timezone = new DateTimeZone('Asia/Manila');
$today = (new DateTimeImmutable('now', $timezone))->format('Y-m-d');

$birthdate = DateTimeImmutable::createFromFormat(
    '!Y-m-d',
    $profile['birthdate'],
    $timezone
);

if (!$birthdate ||
    $birthdate->format('Y-m-d') !== $profile['birthdate'] ||
    $profile['birthdate'] < '1000-01-01' ||
    $profile['birthdate'] > $today) {
    failProfileUpdate(400, 'Enter a valid date of birth.');
}

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

try {
    $db = connectDatabase();
    $db->beginTransaction();

    $userQuery = $db->prepare(
        'SELECT id, session_version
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
        failProfileUpdate(401, 'Your session has expired.');
    }

    $update = $db->prepare(
        'UPDATE users
         SET first_name = ?,
             middle_name = ?,
             last_name = ?,
             name_suffix = ?,
             sex = ?,
             birthdate = ?
         WHERE id = ?'
    );

    $update->execute([
        $profile['first'],
        $profile['middle'],
        $profile['last'],
        $profile['suffix'],
        $profile['sex'],
        $profile['birthdate'],
        $user['id'],
    ]);

    recordActivity(
        $db,
        $user['id'],
        'Saved personal details',
        'Saved personal account information.'
    );

    $db->commit();

    echo json_encode([
        'message' => 'Profile updated.',
        'profile' => $profile,
        'name' => $profile['first'] . ' ' . $profile['last'],
    ]);

} catch (Throwable $error) {
    failProfileUpdate(500, 'Could not save your profile. Please try again.');
}