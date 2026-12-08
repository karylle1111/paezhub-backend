<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['error' => 'Use POST to save academic details.']);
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

require __DIR__ . '/database.php';
require_once __DIR__ . '/activity_log.php';
require_once __DIR__ . '/section_membership.php';

$db = null;

try {
    if (!$actorId || $sessionVersion === null) {
        throw new RuntimeException('Please sign in.', 401);
    }

    $input = json_decode(file_get_contents('php://input'), true);
    $academic = is_array($input)
        ? ($input['academic'] ?? null)
        : null;

    if (!is_array($academic)) {
        throw new RuntimeException('Invalid academic details.', 400);
    }

    $usesSectionId = array_key_exists('section_id', $academic);

    if ($usesSectionId) {
        if (!is_string($academic['section_id'])
            || !preg_match(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
                $academic['section_id']
            )) {
            throw new RuntimeException('Choose an official section.', 400);
        }

        $selectionWhere = 'sec.id = ?';
        $selectionValues = [$academic['section_id']];
    } else {
        // Supports the existing grade/strand/section dropdown form.
        foreach (['grade', 'strand', 'section'] as $field) {
            if (!isset($academic[$field])
                || !is_string($academic[$field])
                || trim($academic[$field]) === '') {
                throw new RuntimeException(
                    'Choose your grade, strand, and official section.',
                    400
                );
            }

            $academic[$field] = trim($academic[$field]);
        }

        $selectionWhere =
            'sec.grade = ? AND strand.name = ? AND sec.name = ?';

        $selectionValues = [
            $academic['grade'],
            $academic['strand'],
            $academic['section'],
        ];
    }

    $db = connectDatabase();
    $db->beginTransaction();

    $authQuery = $db->prepare(
        'SELECT id, role, session_version, suspended_at, deleted_at
         FROM users
         WHERE id = ?
         LIMIT 1 FOR UPDATE'
    );
    $authQuery->execute([$actorId]);
    $actor = $authQuery->fetch();

    if (!$actor
        || (int) $actor['session_version'] !== (int) $sessionVersion
        || $actor['suspended_at'] !== null
        || $actor['deleted_at'] !== null) {
        throw new RuntimeException('Your session has expired.', 401);
    }

    if ($actor['role'] !== 'Student') {
        throw new RuntimeException(
            'Only students can save student academic details.',
            403
        );
    }

    $sectionQuery = $db->prepare(
        "SELECT sec.id, sec.grade, sec.name, strand.name AS strand
         FROM official_sections AS sec
         INNER JOIN strands AS strand ON strand.id = sec.strand_id
         INNER JOIN users AS adviser ON adviser.id = sec.adviser_id
         WHERE {$selectionWhere}
           AND sec.deleted_at IS NULL
           AND strand.is_active = 1
           AND adviser.role = 'Admin'
           AND adviser.suspended_at IS NULL
           AND adviser.deleted_at IS NULL
         LIMIT 1 FOR SHARE"
    );
    $sectionQuery->execute($selectionValues);
    $section = $sectionQuery->fetch();

    if (!$section) {
        throw new RuntimeException(
            'This official section is unavailable. Reload the choices.',
            400
        );
    }

    $membershipQuery = $db->prepare(
        'SELECT section_id
         FROM student_section_memberships
         WHERE student_id = ?
         LIMIT 1 FOR UPDATE'
    );
    $membershipQuery->execute([$actorId]);
    $previous = $membershipQuery->fetch();

    $changed = !$previous
        || strcasecmp($previous['section_id'], $section['id']) !== 0;

    if ($changed) {
        $now = (new DateTimeImmutable(
            'now',
            new DateTimeZone('Asia/Manila')
        ))->format('Y-m-d H:i:s');

        if ($previous) {
            $saveMembership = $db->prepare(
                "UPDATE student_section_memberships
                 SET section_id = ?,
                     verification_status = 'Pending',
                     membership_version = membership_version + 1,
                     requested_at = ?,
                     verified_by = NULL,
                     verified_at = NULL
                 WHERE student_id = ?"
            );
            $saveMembership->execute([
                $section['id'],
                $now,
                $actorId,
            ]);
        } else {
            $saveMembership = $db->prepare(
                "INSERT INTO student_section_memberships
                    (student_id, section_id,
                     verification_status, requested_at)
                 VALUES (?, ?, 'Pending', ?)"
            );
            $saveMembership->execute([
                $actorId,
                $section['id'],
                $now,
            ]);
        }
    }

    $saveAcademic = $db->prepare(
        'INSERT INTO student_academic_details
            (user_id, grade, strand, section)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            grade = ?, strand = ?, section = ?'
    );
    $saveAcademic->execute([
        $actorId,
        $section['grade'],
        $section['strand'],
        $section['name'],
        $section['grade'],
        $section['strand'],
        $section['name'],
    ]);

    if ($changed) {
        recordActivity(
            $db,
            $actorId,
            'Requested section verification',
            'Section ID: ' . $section['id']
        );
    }

    $savedAcademic = studentAcademicDetails($db, $actorId);

    $db->commit();

    echo json_encode([
        'message' => $changed
            ? 'Section saved. Follow up with your Class Adviser for verification.'
            : 'Academic details saved. Your verification status was preserved.',
        'academic' => $savedAcademic,
    ]);
} catch (Throwable $error) {
    if ($db && $db->inTransaction()) {
        $db->rollBack();
    }

    $conflict = $error instanceof PDOException
        && in_array(
            (int) ($error->errorInfo[1] ?? 0),
            [1205, 1213],
            true
        );

    $status = $conflict
        ? 409
        : (
            !($error instanceof PDOException)
            && in_array($error->getCode(), [400, 401, 403], true)
                ? $error->getCode()
                : 500
        );

    http_response_code($status);

    echo json_encode([
        'error' => $conflict
            ? 'Another update is in progress. Reload and try again.'
            : (
                $status === 500
                    ? 'Could not save your academic details.'
                    : $error->getMessage()
            ),
    ]);
}