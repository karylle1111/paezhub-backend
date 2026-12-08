<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode([
        'error' => 'Use GET to load available sections.',
    ]);
    exit;
}

require __DIR__ . '/database.php';

try {
    $db = connectDatabase();

    // Registration needs these choices before the student signs in.
    $query = $db->query(
        "SELECT
            sec.id AS section_id,
            sec.name AS section,
            sec.grade,
            sec.strand_id,
            strand.name AS strand,
            CONCAT_WS(
                ' ',
                NULLIF(adviser.first_name, ''),
                NULLIF(adviser.middle_name, ''),
                NULLIF(adviser.last_name, ''),
                NULLIF(adviser.name_suffix, '')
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

    echo json_encode([
        'options' => $query->fetchAll(),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode([
        'error' => 'Available sections are temporarily unavailable.',
    ]);
}