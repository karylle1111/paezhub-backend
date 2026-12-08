<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function failClassDirectory(int $status, string $message): never
{
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failClassDirectory(405, 'Use GET to retrieve classes.');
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
    failClassDirectory(401, 'Please sign in.');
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

    if (
        !$actor ||
        (int) $actor['session_version'] !== (int) $sessionVersion ||
        $actor['suspended_at'] !== null ||
        $actor['deleted_at'] !== null
    ) {
        failClassDirectory(401, 'Your session has expired.');
    }

    if ($actor['role'] !== 'Superadmin') {
        failClassDirectory(
            403,
            'Only Super Admin can view classes across all teachers.'
        );
    }

    $query = $db->query(
        "SELECT
            c.id,
            c.subject,
            c.grade,
            c.strand,
            c.section,
            c.archived_at,
            teacher.email AS teacher_email,
            CONCAT_WS(
                ' ',
                NULLIF(teacher.first_name, ''),
                NULLIF(teacher.middle_name, ''),
                NULLIF(teacher.last_name, ''),
                NULLIF(teacher.name_suffix, '')
            ) AS teacher_name,
            (
                SELECT COUNT(*)
                FROM class_enrollments AS enrollment
                WHERE enrollment.class_id = c.id
            ) AS enrolled_count
         FROM classes AS c
         JOIN users AS teacher ON teacher.id = c.teacher_id
         ORDER BY
            c.archived_at IS NULL DESC,
            c.subject,
            c.section,
            c.id"
    );

    $classes = [];

    foreach ($query->fetchAll() as $row) {
        $teacherName = trim($row['teacher_name']);

        $classes[] = [
            'id' => $row['id'],
            'subject' => $row['subject'],
            'grade' => $row['grade'],
            'strand' => $row['strand'],
            'section' => $row['section'],
            'teacher_name' => $teacherName !== ''
                ? $teacherName
                : $row['teacher_email'],
            'teacher_email' => $row['teacher_email'],
            'enrolled_count' => (int) $row['enrolled_count'],
            'status' => $row['archived_at'] === null
                ? 'Active'
                : 'Archived',
            'archived_at' => $row['archived_at'],
        ];
    }

    echo json_encode(
        ['classes' => $classes],
        JSON_UNESCAPED_UNICODE
    );
} catch (Throwable $error) {
    failClassDirectory(500, 'The class directory is temporarily unavailable.');
}