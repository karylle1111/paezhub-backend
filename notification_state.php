<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$db = null;

function failNotificationState($status, $message) {
    global $db;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];

if (!in_array($method, ['GET', 'POST'], true)) {
    failNotificationState(405, 'Use GET or POST for notification status.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) ||
    !isset($_SESSION['session_version'])) {
    failNotificationState(401, 'Please sign in.');
}

$input = [];

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)) {
        failNotificationState(400, 'Invalid notification update.');
    }
}

$accountEmail = $method === 'GET'
    ? ($_GET['account_email'] ?? '')
    : ($input['account_email'] ?? '');

if (!is_string($accountEmail) ||
    strlen($accountEmail) > 254 ||
    !filter_var($accountEmail, FILTER_VALIDATE_EMAIL)) {
    failNotificationState(400, 'Invalid notification account.');
}

$accountEmail = strtolower(trim($accountEmail));

if ($method === 'POST') {
    $action = $input['action'] ?? '';
    $ids = $input['ids'] ?? null;

    if (!in_array($action, ['read', 'dismiss'], true) ||
        !is_array($ids) ||
        count($ids) > 500) {
        failNotificationState(400, 'Invalid notification action or list.');
    }

    foreach ($ids as $id) {
        if (!is_string($id) ||
            $id === '' ||
            mb_strlen($id) > 1024) {
            failNotificationState(400, 'Invalid notification ID.');
        }
    }

    $ids = array_values(array_unique($ids));
}

require __DIR__ . '/database.php';

try {
    $db = connectDatabase();

    if ($method === 'POST') {
        $db->beginTransaction();
    }

    $userQuery = $db->prepare(
        'SELECT id, email, session_version
         FROM users WHERE id = ? LIMIT 1' .
        ($method === 'POST' ? ' FOR UPDATE' : '')
    );
    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user ||
        (int) $user['session_version'] !==
        (int) $_SESSION['session_version']) {
        failNotificationState(401, 'Your session has expired.');
    }

    if (strtolower($user['email']) !== $accountEmail) {
        failNotificationState(
            401,
            'The signed-in account changed. Reload the page.'
        );
    }

    if ($method === 'GET') {
        $stateQuery = $db->prepare(
            'SELECT notification_id, read_at, dismissed_at
             FROM notification_states
             WHERE user_id = ?'
        );
        $stateQuery->execute([$user['id']]);

        $read = [];
        $dismissed = [];

        foreach ($stateQuery->fetchAll() as $state) {
            if ($state['read_at'] !== null) {
                $read[] = $state['notification_id'];
            }

            if ($state['dismissed_at'] !== null) {
                $dismissed[] = $state['notification_id'];
            }
        }

        echo json_encode([
            'account' => $user['email'],
            'read' => $read,
            'dismissed' => $dismissed,
        ]);
        exit;
    }

    $now = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Manila')
    ))->format('Y-m-d H:i:s');

    $dismissedAt = $action === 'dismiss' ? $now : null;

    $save = $db->prepare(
        'INSERT INTO notification_states
            (user_id, notification_hash, notification_id,
             read_at, dismissed_at)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            read_at = COALESCE(read_at, ?),
            dismissed_at = COALESCE(dismissed_at, ?)'
    );

    foreach ($ids as $id) {
        $save->execute([
            $user['id'],
            hash('sha256', $id, true),
            $id,
            $now,
            $dismissedAt,
            $now,
            $dismissedAt,
        ]);
    }

    $db->commit();

    echo json_encode([
        'message' => 'Notification status updated.',
        'account' => $user['email'],
        'updated_count' => count($ids),
    ]);

} catch (Throwable $error) {
    failNotificationState(500, 'Could not update notification status.');
}