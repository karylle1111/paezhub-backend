<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function rejectSectionApproval(int $status, string $message): never {
    throw new RuntimeException($message, $status);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['error' => 'Use POST to approve students.']);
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
    $uuidPattern =
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    if (!is_array($input)
        || !isset(
            $input['section_id'],
            $input['expected_assignment_version'],
            $input['students']
        )
        || !is_string($input['section_id'])
        || !preg_match($uuidPattern, $input['section_id'])
        || !is_int($input['expected_assignment_version'])
        || $input['expected_assignment_version'] < 1
        || !is_array($input['students'])
        || !array_is_list($input['students'])
        || count($input['students']) < 1
        || count($input['students']) > 1000) {
        rejectSectionApproval(400, 'Invalid student approval request.');
    }

    $sectionId = $input['section_id'];
    $requested = [];
    $seen = [];

    foreach ($input['students'] as $student) {
        if (!is_array($student)
            || !isset($student['id'], $student['membership_version'])
            || !is_string($student['id'])
            || !preg_match($uuidPattern, $student['id'])
            || !is_int($student['membership_version'])
            || $student['membership_version'] < 1) {
            rejectSectionApproval(
                400,
                'Reload the advisory roster before approving students.'
            );
        }

        $studentId = strtolower($student['id']);

        if (isset($seen[$studentId])) {
            rejectSectionApproval(400, 'A student was selected twice.');
        }

        $seen[$studentId] = true;
        $requested[] = [
            'id' => $studentId,
            'membership_version' => $student['membership_version'],
        ];
    }

    usort(
        $requested,
        static fn(array $a, array $b): int =>
            strcmp($a['id'], $b['id'])
    );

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
        rejectSectionApproval(401, 'Your session has expired.');
    }

    if ($actor['role'] !== 'Admin') {
        rejectSectionApproval(
            403,
            'Only the assigned Class Adviser can approve students.'
        );
    }

    $sectionQuery = $db->prepare(
        'SELECT sec.id, sec.name, sec.assignment_version
         FROM official_sections AS sec
         INNER JOIN strands AS strand ON strand.id = sec.strand_id
         WHERE sec.id = ?
           AND sec.adviser_id = ?
           AND sec.deleted_at IS NULL
           AND strand.is_active = 1
         LIMIT 1 FOR UPDATE'
    );
    $sectionQuery->execute([$sectionId, $actorId]);
    $section = $sectionQuery->fetch();

    if (!$section) {
        rejectSectionApproval(
            403,
            'This active section is not assigned to you.'
        );
    }

    if ((int) $section['assignment_version']
        !== $input['expected_assignment_version']) {
        rejectSectionApproval(
            409,
            'The section assignment changed. Reload the advisory roster.'
        );
    }

    $membershipQuery = $db->prepare(
        "SELECT membership.verification_status,
                membership.membership_version
         FROM student_section_memberships AS membership
         INNER JOIN users AS student
            ON student.id = membership.student_id
         WHERE membership.student_id = ?
           AND membership.section_id = ?
           AND student.role = 'Student'
           AND student.deleted_at IS NULL
           AND student.suspended_at IS NULL
         LIMIT 1 FOR UPDATE"
    );

    $approve = $db->prepare(
        "UPDATE student_section_memberships
         SET verification_status = 'Verified',
             verified_by = ?,
             verified_at = ?
         WHERE student_id = ?
           AND section_id = ?
           AND membership_version = ?
           AND verification_status = 'Pending'"
    );

    $verifiedAt = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Manila')
    ))->format('Y-m-d H:i:s');

    $approvedIds = [];
    $alreadyVerified = 0;

    foreach ($requested as $student) {
        $membershipQuery->execute([$student['id'], $sectionId]);
        $membership = $membershipQuery->fetch();

        if (!$membership
            || (int) $membership['membership_version']
                !== $student['membership_version']) {
            rejectSectionApproval(
                409,
                'A student’s section membership changed. '
                    . 'Reload and review the roster again.'
            );
        }

        if ($membership['verification_status'] === 'Verified') {
            $alreadyVerified++;
            continue;
        }

        $approve->execute([
            $actorId,
            $verifiedAt,
            $student['id'],
            $sectionId,
            $student['membership_version'],
        ]);

        if ($approve->rowCount() !== 1) {
            rejectSectionApproval(
                409,
                'A student’s status changed. Reload the roster.'
            );
        }

        recordActivity(
            $db,
            $actorId,
            'Verified section student',
            'Section: ' . $section['name']
                . ' | Section ID: ' . $sectionId
                . ' | Student ID: ' . $student['id']
        );

        $approvedIds[] = $student['id'];
    }

    $db->commit();

    echo json_encode([
        'message' => count($approvedIds) . ' student(s) approved.',
        'section_id' => $sectionId,
        'approved_student_ids' => $approvedIds,
        'already_verified_count' => $alreadyVerified,
    ]);
} catch (Throwable $error) {
    if ($db && $db->inTransaction()) {
        $db->rollBack();
    }

    if ($error instanceof PDOException
        && in_array(
            (int) ($error->errorInfo[1] ?? 0),
            [1205, 1213],
            true
        )) {
        http_response_code(409);
        echo json_encode([
            'error' => 'Another update is in progress. Reload and try again.',
        ]);
        exit;
    }

    $status = $error instanceof RuntimeException
        && !($error instanceof PDOException)
        && in_array($error->getCode(), [400, 401, 403, 409], true)
            ? $error->getCode()
            : 500;

    http_response_code($status);
    echo json_encode([
        'error' => $status === 500
            ? 'Student approval is temporarily unavailable.'
            : $error->getMessage(),
    ]);
}