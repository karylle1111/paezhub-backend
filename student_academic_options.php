<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function failAcademicOptions(int $status, string $message): never
{
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failAcademicOptions(405, 'Use GET to retrieve academic choices.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

$userId = $_SESSION['user_id'] ?? null;
$sessionVersion = $_SESSION['session_version'] ?? null;

session_write_close();

if (!$userId || $sessionVersion === null) {
    failAcademicOptions(401, 'Please sign in.');
}

require __DIR__ . '/database.php';

try {
    $db = connectDatabase();

    $authQuery = $db->prepare(
        'SELECT role, session_version, suspended_at, deleted_at
         FROM users
         WHERE id = ?
         LIMIT 1'
    );
    $authQuery->execute([$userId]);
    $user = $authQuery->fetch();

    if (
        !$user ||
        (int) $user['session_version'] !== (int) $sessionVersion ||
        $user['suspended_at'] !== null ||
        $user['deleted_at'] !== null
    ) {
        failAcademicOptions(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Student') {
        failAcademicOptions(403, 'Only students can use these choices.');
    }

    $query = $db->query(
        "SELECT
            sec.id AS section_id,
            sec.grade,
            strand.name AS strand,
            sec.name AS section,
            CONCAT_WS(
                ' ',
                NULLIF(adviser.first_name, ''),
                NULLIF(adviser.last_name, '')
            ) AS adviser_name
         FROM official_sections AS sec
         INNER JOIN strands AS strand ON strand.id = sec.strand_id
         INNER JOIN users AS adviser ON adviser.id = sec.adviser_id
         WHERE sec.deleted_at IS NULL
           AND strand.is_active = 1
           AND adviser.role = 'Admin'
           AND adviser.suspended_at IS NULL
           AND adviser.deleted_at IS NULL
         ORDER BY sec.grade, strand.name, sec.name"
    );

    echo json_encode(
        ['options' => $query->fetchAll()],
        JSON_UNESCAPED_UNICODE
    );
} catch (Throwable $error) {
    failAcademicOptions(
        500,
        'Academic choices are temporarily unavailable.'
    );
}