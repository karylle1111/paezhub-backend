<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Use POST to change visibility.']);
    exit;
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Please sign in.']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);

$moduleId = $input['module_id'] ?? '';
$classId = $input['class_id'] ?? '';
$visible = $input['visible'] ?? null;

$uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

if (!is_string($moduleId) || !preg_match($uuidPattern, $moduleId) ||
    !is_string($classId) || !preg_match($uuidPattern, $classId) ||
    !is_bool($visible)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid module, class, or visibility.']);
    exit;
}

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';

try {
    $db = connectDatabase();

    $userQuery = $db->prepare(
        'SELECT id, role, session_version
         FROM users
         WHERE id = ?
         LIMIT 1'
    );
    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user ||
        (int) $user['session_version'] !== (int) $_SESSION['session_version']) {
        http_response_code(401);
        echo json_encode(['error' => 'Your session has expired.']);
        exit;
    }

    if ($user['role'] !== 'Admin') {
        http_response_code(403);
        echo json_encode(['error' => 'Access denied.']);
        exit;
    }

    $check = $db->prepare(
        'SELECT mc.module_id
         FROM module_classes AS mc
         INNER JOIN modules AS m ON m.id = mc.module_id
         INNER JOIN classes AS c ON c.id = mc.class_id
         WHERE mc.module_id = ?
           AND mc.class_id = ?
           AND m.teacher_id = ?
           AND c.teacher_id = ?
         LIMIT 1'
    );
    $check->execute([$moduleId, $classId, $user['id'], $user['id']]);

    if (!$check->fetch()) {
        http_response_code(404);
        echo json_encode(['error' => 'Module not found.']);
        exit;
    }

    $db->beginTransaction();

    $update = $db->prepare(
        'UPDATE module_classes
         SET visible = ?
         WHERE module_id = ? AND class_id = ?'
    );
    $update->execute([(int) $visible, $moduleId, $classId]);

    if ($update->rowCount() === 1) {
        recordActivity(
            $db,
            $user['id'],
            $visible ? 'Showed module' : 'Hid module',
            'Module ID: ' . $moduleId . ' | Class ID: ' . $classId
        );
    }

    $db->commit();

    echo json_encode([
        'message' => 'Module visibility updated.',
        'visible' => $visible,
    ]);
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Could not update visibility.']);
}