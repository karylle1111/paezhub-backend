<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function failSectionList(int $status, string $message): never {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    failSectionList(405, 'Use GET to load official sections.');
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
    failSectionList(401, 'Please sign in.');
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
    $authQuery->execute([$actorId]);
    $actor = $authQuery->fetch();

    if (!$actor
        || (int) $actor['session_version'] !== (int) $sessionVersion
        || $actor['suspended_at'] !== null
        || $actor['deleted_at'] !== null) {
        failSectionList(401, 'Your session has expired.');
    }

    if ($actor['role'] !== 'Superadmin') {
        failSectionList(
            403,
            'Only a Superadmin can manage official sections.'
        );
    }

    $sectionQuery = $db->query(
        "SELECT
            sec.*,
            strand.name AS strand,
            strand.is_active AS strand_active,
            adviser.email AS adviser_email,
            CONCAT_WS(
                ' ',
                NULLIF(adviser.first_name, ''),
                NULLIF(adviser.middle_name, ''),
                NULLIF(adviser.last_name, ''),
                NULLIF(adviser.name_suffix, '')
            ) AS adviser_name,
            CASE
                WHEN adviser.role = 'Admin'
                 AND adviser.suspended_at IS NULL
                 AND adviser.deleted_at IS NULL
                THEN 1 ELSE 0
            END AS adviser_available
         FROM official_sections AS sec
         INNER JOIN strands AS strand ON strand.id = sec.strand_id
         INNER JOIN users AS adviser ON adviser.id = sec.adviser_id
         ORDER BY
            sec.deleted_at IS NOT NULL,
            sec.grade,
            strand.name,
            sec.name"
    );

    $sections = $sectionQuery->fetchAll();

    foreach ($sections as &$section) {
        $section['assignment_version'] =
            (int) $section['assignment_version'];
        $section['strand_active'] =
            (bool) $section['strand_active'];
        $section['adviser_available'] =
            (bool) $section['adviser_available'];
    }
    unset($section);

    $adviserQuery = $db->query(
        "SELECT
            id,
            email,
            CONCAT_WS(
                ' ',
                NULLIF(first_name, ''),
                NULLIF(middle_name, ''),
                NULLIF(last_name, ''),
                NULLIF(name_suffix, '')
            ) AS name
         FROM users
         WHERE role = 'Admin'
           AND suspended_at IS NULL
           AND deleted_at IS NULL
         ORDER BY last_name, first_name, email"
    );

    $strandQuery = $db->query(
        'SELECT id, name
         FROM strands
         WHERE is_active = 1
         ORDER BY name'
    );

    echo json_encode([
        'sections' => $sections,
        'advisers' => $adviserQuery->fetchAll(),
        'strands' => $strandQuery->fetchAll(),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    failSectionList(
        500,
        'Official sections are temporarily unavailable.'
    );
}