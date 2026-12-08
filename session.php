<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Not signed in.']);
    exit;
}

require __DIR__ . '/database.php';
require_once __DIR__ . '/section_membership.php';

try {
    $db = connectDatabase();

    $statement = $db->prepare(
        'SELECT id, email, role, session_version, first_name, middle_name,
                last_name, name_suffix, sex, birthdate,
                suspended_at, deleted_at
         FROM users
         WHERE id = ?
         LIMIT 1'
    );

    $statement->execute([$_SESSION['user_id']]);
    $user = $statement->fetch();

    if (
        !$user ||
        !isset($_SESSION['session_version']) ||
        (int) $_SESSION['session_version'] !==
            (int) $user['session_version'] ||
        $user['suspended_at'] !== null ||
        $user['deleted_at'] !== null
    ) {
        $_SESSION = [];
        session_destroy();

        http_response_code(401);
        echo json_encode([
            'error' => 'Your session is unavailable. Please sign in again.',
        ]);
        exit;
    }
$user['academic'] = $user['role'] === 'Student'
    ? studentAcademicDetails($db, $user['id'])
    : null;
echo json_encode([
    'signed_in' => true,
    'user' => $user,
]);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Session is temporarily unavailable.']);
}