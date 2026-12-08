<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function rejectSectionSave(int $status, string $message): never {
    throw new RuntimeException($message, $status);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['error' => 'Use POST for section actions.']);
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
require_once __DIR__ . '/activity_log.php';

$db = null;

try {
    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)) {
        rejectSectionSave(400, 'Invalid section data.');
    }

    $action = $input['action'] ?? null;

    if (!in_array($action, ['create', 'edit', 'delete', 'restore'], true)) {
        rejectSectionSave(400, 'Invalid section action.');
    }

    $uuidPattern =
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    $id = $input['id'] ?? null;

    if ($action !== 'create') {
        if (!is_string($id)
            || !preg_match($uuidPattern, $id)
            || !isset($input['expected_version'])
            || !is_int($input['expected_version'])
            || $input['expected_version'] < 1) {
            rejectSectionSave(
                400,
                'Reload the section list before making changes.'
            );
        }
    }

    $db = connectDatabase();
    $db->beginTransaction();

    $authQuery = $db->prepare(
        'SELECT role, session_version, suspended_at, deleted_at
         FROM users WHERE id = ? LIMIT 1 FOR UPDATE'
    );
    $authQuery->execute([$actorId]);
    $actor = $authQuery->fetch();

    if (!$actor
        || (int) $actor['session_version'] !== (int) $sessionVersion
        || $actor['suspended_at'] !== null
        || $actor['deleted_at'] !== null) {
        rejectSectionSave(401, 'Your session has expired.');
    }

    if ($actor['role'] !== 'Superadmin') {
        rejectSectionSave(
            403,
            'Only a Superadmin can manage official sections.'
        );
    }

    $section = null;

    if ($action !== 'create') {
        $query = $db->prepare(
            'SELECT * FROM official_sections
             WHERE id = ? LIMIT 1 FOR UPDATE'
        );
        $query->execute([$id]);
        $section = $query->fetch();

        if (!$section) {
            rejectSectionSave(404, 'Official section not found.');
        }

        if ((int) $section['assignment_version']
            !== $input['expected_version']) {
            rejectSectionSave(
                409,
                'This section changed. Reload the list and try again.'
            );
        }

        if ($action === 'delete' && $section['deleted_at'] !== null) {
            rejectSectionSave(409, 'This section is already deleted.');
        }

        if ($action === 'restore' && $section['deleted_at'] === null) {
            rejectSectionSave(409, 'This section is already active.');
        }
    }

    $now = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Manila')
    ))->format('Y-m-d H:i:s');

    if ($action !== 'delete') {
        $fields = $action === 'restore' ? $section : $input;

        foreach (['name', 'grade', 'strand_id', 'adviser_id'] as $field) {
            if (!isset($fields[$field]) || !is_string($fields[$field])) {
                rejectSectionSave(400, 'Complete the section information.');
            }
        }

        $name = trim($fields['name']);
        $grade = $fields['grade'];
        $strandId = $fields['strand_id'];
        $adviserId = $fields['adviser_id'];

        if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N} .-]{0,39}$/u', $name)
            || !in_array($grade, ['Grade 11', 'Grade 12'], true)
            || !preg_match($uuidPattern, $strandId)
            || !preg_match($uuidPattern, $adviserId)) {
            rejectSectionSave(400, 'Check the section information.');
        }

        $adviserQuery = $db->prepare(
            "SELECT id FROM users
             WHERE id = ? AND role = 'Admin'
               AND suspended_at IS NULL AND deleted_at IS NULL
             LIMIT 1 FOR UPDATE"
        );
        $adviserQuery->execute([$adviserId]);

        if (!$adviserQuery->fetch()) {
            rejectSectionSave(
                400,
                'Choose an available Admin as the Class Adviser.'
            );
        }

        $strandQuery = $db->prepare(
            'SELECT name FROM strands
             WHERE id = ? AND is_active = 1
             LIMIT 1 FOR SHARE'
        );
        $strandQuery->execute([$strandId]);
        $strandName = $strandQuery->fetchColumn();

        if ($strandName === false) {
            rejectSectionSave(400, 'Choose an active strand.');
        }
    }

    if ($action === 'create') {
        $id = $db->query('SELECT UUID()')->fetchColumn();

        $save = $db->prepare(
            'INSERT INTO official_sections
                (id, name, grade, strand_id, adviser_id, created_by)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $save->execute([
            $id, $name, $grade, $strandId, $adviserId, $actorId,
        ]);
    } elseif ($action === 'edit') {
                if ($section['name'] !== $name
            || $section['grade'] !== $grade
            || strcasecmp($section['strand_id'], $strandId) !== 0) {
            $syncClasses = $db->prepare(
                'UPDATE classes AS classroom
                 INNER JOIN strands AS old_strand
                    ON old_strand.id = ?
                 SET classroom.grade = ?,
                     classroom.strand = ?,
                     classroom.section = ?
                 WHERE classroom.grade = ?
                   AND classroom.strand = old_strand.name
                   AND classroom.section = ?'
            );
            $syncClasses->execute([
                $section['strand_id'],
                $grade,
                $strandName,
                $name,
                $section['grade'],
                $section['name'],
            ]);
        }
        $save = $db->prepare(
            'UPDATE official_sections
             SET name = ?, grade = ?, strand_id = ?, adviser_id = ?,
                 assignment_version = assignment_version + 1
             WHERE id = ?'
        );
        $save->execute([$name, $grade, $strandId, $adviserId, $id]);

        // Keep saved academic labels aligned with this official section.
        $sync = $db->prepare(
            'UPDATE student_academic_details AS academic
             INNER JOIN student_section_memberships AS membership
                ON membership.student_id = academic.user_id
             SET academic.grade = ?,
                 academic.strand = ?,
                 academic.section = ?
             WHERE membership.section_id = ?'
        );
        $sync->execute([$grade, $strandName, $name, $id]);
    } else {
        $save = $db->prepare(
            'UPDATE official_sections
             SET deleted_at = ?,
                 assignment_version = assignment_version + 1
             WHERE id = ?'
        );
        $save->execute([$action === 'delete' ? $now : null, $id]);
    }

    $labels = [
        'create' => 'Created official section',
        'edit' => 'Edited official section',
        'delete' => 'Deleted official section',
        'restore' => 'Restored official section',
    ];

    recordActivity($db, $actorId, $labels[$action], 'Section ID: ' . $id);

    $query = $db->prepare(
        'SELECT id, assignment_version, deleted_at
         FROM official_sections WHERE id = ?'
    );
    $query->execute([$id]);
    $saved = $query->fetch();
    $saved['assignment_version'] = (int) $saved['assignment_version'];

    $db->commit();

    echo json_encode([
        'message' => $labels[$action] . '.',
        'section' => $saved,
    ]);
} catch (Throwable $error) {
    if ($db && $db->inTransaction()) {
        $db->rollBack();
    }

    if ($error instanceof PDOException
        && (int) ($error->errorInfo[1] ?? 0) === 1062) {
        http_response_code(409);
        echo json_encode([
            'error' => 'This section already exists. Restore it if deleted.',
        ]);
        exit;
    }

    $status = $error instanceof RuntimeException
        && !($error instanceof PDOException)
        && in_array($error->getCode(), [400, 401, 403, 404, 409], true)
            ? $error->getCode()
            : 500;

    http_response_code($status);
    echo json_encode([
        'error' => $status === 500
            ? 'The section action is temporarily unavailable.'
            : $error->getMessage(),
    ]);
}