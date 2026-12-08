<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function failAdvisoryList(int $status, string $message): never {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    failAdvisoryList(405, 'Use GET to load advisory classes.');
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
    failAdvisoryList(401, 'Please sign in.');
}

$sectionId = $_GET['section_id'] ?? '';

if (!is_string($sectionId)
    || ($sectionId !== '' && !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $sectionId
    ))) {
    failAdvisoryList(400, 'Invalid advisory section.');
}

require __DIR__ . '/database.php';

try {
    $db = connectDatabase();

    $authQuery = $db->prepare(
        'SELECT role, session_version, suspended_at, deleted_at
         FROM users WHERE id = ? LIMIT 1'
    );
    $authQuery->execute([$actorId]);
    $actor = $authQuery->fetch();

    if (!$actor
        || (int) $actor['session_version'] !== (int) $sessionVersion
        || $actor['suspended_at'] !== null
        || $actor['deleted_at'] !== null) {
        failAdvisoryList(401, 'Your session has expired.');
    }

    if ($actor['role'] !== 'Admin') {
        failAdvisoryList(403, 'Only a Class Adviser can review students.');
    }

    $sectionQuery = $db->prepare(
        "SELECT
            sec.id,
            sec.name,
            sec.grade,
            sec.assignment_version,
            sec.created_at,
            strand.name AS strand,
            COALESCE(roster.total_count, 0) AS total_count,
            COALESCE(roster.pending_count, 0) AS pending_count,
            roster.latest_pending_at
         FROM official_sections AS sec
         INNER JOIN strands AS strand ON strand.id = sec.strand_id
         LEFT JOIN (
            SELECT
                membership.section_id,
                COUNT(*) AS total_count,
                SUM(
                    membership.verification_status = 'Pending'
                ) AS pending_count,
                MAX(
                    CASE
                        WHEN membership.verification_status = 'Pending'
                        THEN membership.requested_at
                    END
                ) AS latest_pending_at
            FROM student_section_memberships AS membership
            INNER JOIN users AS student
                ON student.id = membership.student_id
            WHERE student.role = 'Student'
              AND student.deleted_at IS NULL
              AND student.suspended_at IS NULL
            GROUP BY membership.section_id
         ) AS roster ON roster.section_id = sec.id
         WHERE sec.adviser_id = ?
           AND sec.deleted_at IS NULL
           AND strand.is_active = 1
         ORDER BY sec.grade, strand.name, sec.name"
    );
    $sectionQuery->execute([$actorId]);
    $sections = $sectionQuery->fetchAll();

    foreach ($sections as &$section) {
        $section['assignment_version'] =
            (int) $section['assignment_version'];
        $section['total_count'] = (int) $section['total_count'];
        $section['pending_count'] = (int) $section['pending_count'];
    }
    unset($section);

    $students = [];

    if ($sectionId !== '') {
        $allowed = array_filter(
            $sections,
            static fn(array $section): bool =>
                strcasecmp($section['id'], $sectionId) === 0
        );

        if (!$allowed) {
            failAdvisoryList(
                404,
                'This active section is not assigned to you.'
            );
        }

        $studentQuery = $db->prepare(
            "SELECT
                student.id,
                student.email,
                CONCAT_WS(
                    ' ',
                    NULLIF(student.first_name, ''),
                    NULLIF(student.middle_name, ''),
                    NULLIF(student.last_name, ''),
                    NULLIF(student.name_suffix, '')
                ) AS name,
                strand.name AS strand,
                membership.verification_status,
                membership.membership_version,
                membership.requested_at,
                membership.verified_at
             FROM student_section_memberships AS membership
             INNER JOIN users AS student
                ON student.id = membership.student_id
             INNER JOIN official_sections AS sec
                ON sec.id = membership.section_id
             INNER JOIN strands AS strand
                ON strand.id = sec.strand_id
             WHERE membership.section_id = ?
               AND sec.adviser_id = ?
               AND sec.deleted_at IS NULL
               AND strand.is_active = 1
               AND student.role = 'Student'
               AND student.deleted_at IS NULL
               AND student.suspended_at IS NULL
             ORDER BY
                membership.verification_status = 'Pending' DESC,
                student.last_name,
                student.first_name,
                student.id"
        );
        $studentQuery->execute([$sectionId, $actorId]);
        $students = $studentQuery->fetchAll();

        foreach ($students as &$student) {
            $student['membership_version'] =
                (int) $student['membership_version'];
        }
        unset($student);
    }

    echo json_encode([
        'sections' => $sections,
        'students' => $students,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    failAdvisoryList(
        500,
        'Advisory classes are temporarily unavailable.'
    );
}