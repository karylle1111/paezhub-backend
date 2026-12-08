<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Use GET to load modules.']);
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

require __DIR__ . '/database.php';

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

    if ($user['role'] === 'Admin') {
    $moduleQuery = $db->prepare(
        'SELECT m.id, m.title, m.description, m.created_at,
                mc.class_id, mc.visible
         FROM modules AS m
         INNER JOIN module_classes AS mc ON mc.module_id = m.id
         INNER JOIN classes AS c ON c.id = mc.class_id
         WHERE m.teacher_id = ? AND c.teacher_id = ?
         ORDER BY m.created_at DESC, m.id DESC'
    );

    $moduleQuery->execute([$user['id'], $user['id']]);

} elseif ($user['role'] === 'Student') {
    $moduleQuery = $db->prepare(
        'SELECT m.id, m.title, m.description, m.created_at,
                mc.class_id, mc.visible
         FROM modules AS m
         INNER JOIN module_classes AS mc ON mc.module_id = m.id
         INNER JOIN classes AS c ON c.id = mc.class_id
         INNER JOIN class_enrollments AS e ON e.class_id = c.id
         WHERE e.student_id = ?
           AND mc.visible = 1
           AND c.archived_at IS NULL
         ORDER BY m.created_at DESC, m.id DESC'
    );

    $moduleQuery->execute([$user['id']]);

} else {
    http_response_code(403);
    echo json_encode(['error' => 'Access denied.']);
    exit;
}
    $modules = $moduleQuery->fetchAll();

    $fileQuery = $db->prepare(
        'SELECT id, original_name, file_size
         FROM module_files
         WHERE module_id = ?
         ORDER BY created_at, id'
    );

    foreach ($modules as &$module) {
        $fileQuery->execute([$module['id']]);
        $module['files'] = $fileQuery->fetchAll();
    }
    unset($module);

    echo json_encode(['modules' => $modules]);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Modules are temporarily unavailable.']);
}