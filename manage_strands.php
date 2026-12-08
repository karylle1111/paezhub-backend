<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Use GET to load strands.']);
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

if (!$actorId || $sessionVersion === null) {
    http_response_code(401);
    echo json_encode(['error' => 'Please sign in.']);
    exit;
}

require __DIR__ . '/database.php';

try {
    $db = connectDatabase();

    $userQuery = $db->prepare(
        'SELECT role, session_version, suspended_at, deleted_at
         FROM users
         WHERE id = ?
         LIMIT 1'
    );
    $userQuery->execute([$actorId]);
    $user = $userQuery->fetch();

    if (!$user
        || (int) $user['session_version'] !== (int) $sessionVersion
        || $user['suspended_at'] !== null
        || $user['deleted_at'] !== null) {
        http_response_code(401);
        echo json_encode(['error' => 'Your session has expired.']);
        exit;
    }

    if ($user['role'] !== 'Superadmin') {
        http_response_code(403);
        echo json_encode([
            'error' => 'Only a Superadmin can manage strands.',
        ]);
        exit;
    }

    $query = $db->query(
        'SELECT id, name, is_active, created_at
         FROM strands
         ORDER BY is_active DESC, name ASC'
    );

    $strands = $query->fetchAll();

    foreach ($strands as &$strand) {
        $strand['is_active'] = (bool) $strand['is_active'];
    }
    unset($strand);

    echo json_encode(['strands' => $strands]);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode([
        'error' => 'Strands are temporarily unavailable.',
    ]);
}