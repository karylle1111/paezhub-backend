<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failPin($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failPin(405, 'Use POST to generate a PIN.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) || !isset($_SESSION['session_version'])) {
    failPin(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);
$assessmentId = is_array($input) ? ($input['assessment_id'] ?? '') : '';
$classId = is_array($input) ? ($input['class_id'] ?? '') : '';

$uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

if (!is_string($assessmentId) || !preg_match($uuidPattern, $assessmentId) ||
    !is_string($classId) || !preg_match($uuidPattern, $classId)) {
    failPin(400, 'Invalid assessment or class.');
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
        failPin(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failPin(403, 'Only teachers can generate a PIN.');
    }

    $db->beginTransaction();

    $assessmentQuery = $db->prepare(
        'SELECT a.start_at, a.end_at, a.closed_at
         FROM assessments AS a
         INNER JOIN assessment_classes AS ac ON ac.assessment_id = a.id
         INNER JOIN classes AS c ON c.id = ac.class_id
         WHERE a.id = ?
           AND c.id = ?
           AND a.teacher_id = ?
           AND c.teacher_id = ?
           AND a.status = ?
           AND c.archived_at IS NULL
         LIMIT 1
         FOR UPDATE'
    );

    $assessmentQuery->execute([
        $assessmentId,
        $classId,
        $user['id'],
        $user['id'],
        'Published',
    ]);

    $assessment = $assessmentQuery->fetch();

    if (!$assessment ||
        empty($assessment['start_at']) ||
        empty($assessment['end_at'])) {
        $db->rollBack();
        failPin(404, 'Published assessment or class not found.');
    }
    if ($assessment['closed_at'] !== null) {
    $db->rollBack();
    failPin(403, 'This assessment has been closed by the teacher.');
}

    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);
    $assessmentStart = new DateTimeImmutable($assessment['start_at'], $timezone);
    $assessmentEnd = new DateTimeImmutable($assessment['end_at'], $timezone);

    if ($now >= $assessmentEnd) {
        $db->rollBack();
        failPin(400, 'The assessment has already ended.');
    }

    $untilEnd = $input['until_assessment_end'] ?? false;

    if (!is_bool($untilEnd)) {
        $db->rollBack();
        failPin(400, 'Choose a valid PIN availability option.');
    }

    if ($untilEnd) {
        $startsAt = $now < $assessmentStart
            ? $assessmentStart
            : $now;

        $expiresAt = $assessmentEnd;
    } else {
        $startMs = $input['start_ms'] ?? null;
        $endMs = $input['end_ms'] ?? null;

        if (!is_int($startMs) || !is_int($endMs)) {
            $db->rollBack();
            failPin(400, 'Choose a valid PIN start and end time.');
        }

        $startsAt = (
            new DateTimeImmutable('@' . intdiv($startMs, 1000))
        )->setTimezone($timezone);

        $expiresAt = (
            new DateTimeImmutable('@' . intdiv($endMs, 1000))
        )->setTimezone($timezone);

        if (
            $startsAt < $now ||
            $startsAt < $assessmentStart ||
            $expiresAt <= $startsAt ||
            $expiresAt > $assessmentEnd ||
            $expiresAt > $startsAt->modify('+15 minutes')
        ) {
            $db->rollBack();
            failPin(
                400,
                'Choose a future PIN window within the assessment, up to 15 minutes.'
            );
        }
    }

    $pin = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    $pinHash = password_hash($pin, PASSWORD_DEFAULT);

    if ($pinHash === false) {
        throw new RuntimeException('Could not hash PIN.');
    }

    $revoke = $db->prepare(
        'UPDATE assessment_pins
         SET revoked_at = ?
         WHERE assessment_id = ?
           AND class_id = ?
           AND revoked_at IS NULL'
    );

    $revoke->execute([
        $now->format('Y-m-d H:i:s'),
        $assessmentId,
        $classId,
    ]);

    $id = $db->query('SELECT UUID()')->fetchColumn();

    $insert = $db->prepare(
        'INSERT INTO assessment_pins
            (id, assessment_id, class_id, teacher_id,
             pin_hash, starts_at, expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );

    $insert->execute([
        $id,
        $assessmentId,
        $classId,
        $user['id'],
        $pinHash,
        $startsAt->format('Y-m-d H:i:s'),
        $expiresAt->format('Y-m-d H:i:s'),
    ]);

    $db->commit();

    echo json_encode([
        'message' => 'Assessment PIN generated.',
        'pin' => $pin,
        'starts_at' => $startsAt->format('Y-m-d H:i:s'),
        'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
    ]);

} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code(500);
    echo json_encode(['error' => 'Could not generate the assessment PIN.']);
}