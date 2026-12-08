<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Use GET to check section status.']);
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
require_once __DIR__ . '/section_membership.php';

try {
    if (!$actorId || $sessionVersion === null) {
        throw new RuntimeException('Please sign in.', 401);
    }

    $db = connectDatabase();

    $query = $db->prepare(
        'SELECT email, role, session_version, suspended_at, deleted_at
         FROM users
         WHERE id = ?
         LIMIT 1'
    );
    $query->execute([$actorId]);
    $actor = $query->fetch();

    if (!$actor
        || (int) $actor['session_version'] !== (int) $sessionVersion
        || $actor['suspended_at'] !== null
        || $actor['deleted_at'] !== null) {
        throw new RuntimeException('Your session has expired.', 401);
    }

    if ($actor['role'] !== 'Student') {
        throw new RuntimeException(
            'Only students can check their section membership.',
            403
        );
    }

    echo json_encode([
        'account' => $actor['email'],
        'academic' => studentAcademicDetails($db, $actorId),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    $status = !($error instanceof PDOException)
        && in_array($error->getCode(), [401, 403], true)
            ? $error->getCode()
            : 500;

    http_response_code($status);

    echo json_encode([
        'error' => $status === 500
            ? 'Section status is temporarily unavailable.'
            : $error->getMessage(),
    ]);
}