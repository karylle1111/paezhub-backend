<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$db = null;

function failExemptionToken($status, $message) {
    global $db;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failExemptionToken(405, 'Use POST to generate a token.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) ||
    !isset($_SESSION['session_version'])) {
    failExemptionToken(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    failExemptionToken(400, 'Invalid request data.');
}

$requestId = $input['request_id'] ?? '';
$startMs = $input['start_ms'] ?? null;
$endMs = $input['end_ms'] ?? null;

if (!is_string($requestId) ||
    !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $requestId
    )) {
    failExemptionToken(400, 'Invalid request ID.');
}

if (!is_int($startMs) || !is_int($endMs) ||
    $startMs < 946684800000 ||
    $endMs > 4102444800000 ||
    $endMs <= $startMs) {
    failExemptionToken(400, 'Choose a valid start and end time.');
}

require __DIR__ . '/database.php';

try {
    $db = connectDatabase();

    $userQuery = $db->prepare(
        'SELECT id, role, session_version
         FROM users WHERE id = ? LIMIT 1'
    );
    $userQuery->execute([$_SESSION['user_id']]);
    $user = $userQuery->fetch();

    if (!$user ||
        (int) $user['session_version'] !==
        (int) $_SESSION['session_version']) {
        failExemptionToken(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failExemptionToken(403, 'Only teachers can generate tokens.');
    }

    $db->beginTransaction();

    $requestQuery = $db->prepare(
        'SELECT
            r.id,
            r.assessment_id,
            r.student_id,
            r.status,
            a.start_at
         FROM assessment_exemption_requests AS r
         INNER JOIN assessments AS a ON a.id = r.assessment_id
         INNER JOIN assessment_classes AS ac
            ON ac.assessment_id = r.assessment_id
           AND ac.class_id = r.class_id
         INNER JOIN classes AS c ON c.id = r.class_id
         INNER JOIN class_enrollments AS e
            ON e.class_id = r.class_id
           AND e.student_id = r.student_id
         WHERE r.id = ?
           AND a.teacher_id = ?
           AND c.teacher_id = ?
           AND a.status = ?
           AND c.archived_at IS NULL
         LIMIT 1
         FOR UPDATE'
    );

    $requestQuery->execute([
        $requestId,
        $user['id'],
        $user['id'],
        'Published',
    ]);

    $request = $requestQuery->fetch();

    if (!$request) {
        failExemptionToken(
            404,
            'Request, enrollment, or published assessment not found.'
        );
    }

    if (!in_array($request['status'], ['Pending', 'Approved'], true)) {
        failExemptionToken(409, 'This request cannot receive a token.');
    }

    $attemptQuery = $db->prepare(
        'SELECT id FROM assessment_attempts
         WHERE assessment_id = ? AND student_id = ?
         LIMIT 1'
    );
    $attemptQuery->execute([
        $request['assessment_id'],
        $request['student_id'],
    ]);

    if ($attemptQuery->fetch()) {
        failExemptionToken(
            409,
            'The student already has an attempt. Use resume or answer recovery.'
        );
    }

    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);

    $startsAt = (new DateTimeImmutable(
        '@' . intdiv($startMs, 1000)
    ))->setTimezone($timezone);

    $expiresAt = (new DateTimeImmutable(
        '@' . intdiv($endMs, 1000)
    ))->setTimezone($timezone);

    $assessmentStart = new DateTimeImmutable(
        $request['start_at'],
        $timezone
    );

    if ($startsAt <= $now ||
        $startsAt < $assessmentStart ||
        $expiresAt <= $startsAt) {
        failExemptionToken(
            400,
            'Choose a future make-up window starting no earlier than the assessment start.'
        );
    }

    $tokenQuery = $db->prepare(
        'SELECT id, used_at
         FROM assessment_exemption_tokens
         WHERE request_id = ?
         LIMIT 1
         FOR UPDATE'
    );
    $tokenQuery->execute([$requestId]);
    $existingToken = $tokenQuery->fetch();

    if ($existingToken && $existingToken['used_at'] !== null) {
        failExemptionToken(409, 'This token has already been used.');
    }

    $token = bin2hex(random_bytes(16));
    $tokenHash = password_hash($token, PASSWORD_DEFAULT);

    if ($tokenHash === false) {
        throw new RuntimeException('Could not hash the token.');
    }

    $createdAt = $now->format('Y-m-d H:i:s');
    $startText = $startsAt->format('Y-m-d H:i:s');
    $endText = $expiresAt->format('Y-m-d H:i:s');

    if ($existingToken) {
        $tokenId = $existingToken['id'];

        $updateToken = $db->prepare(
            'UPDATE assessment_exemption_tokens
             SET token_hash = ?,
                 token_code = ?,
                 starts_at = ?,
                 expires_at = ?,
                 created_at = ?,
                 created_by = ?,
                 revoked_at = NULL
             WHERE id = ?'
        );

        $updateToken->execute([
            $tokenHash,
            $token,
            $startText,
            $endText,
            $createdAt,
            $user['id'],
            $tokenId,
        ]);
    } else {
        $tokenId = $db->query('SELECT UUID()')->fetchColumn();

        $insertToken = $db->prepare(
            'INSERT INTO assessment_exemption_tokens
                (id, request_id, token_hash, token_code, starts_at,
                 expires_at, created_at, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );

        $insertToken->execute([
            $tokenId,
            $requestId,
            $tokenHash,
            $token,
            $startText,
            $endText,
            $createdAt,
            $user['id'],
        ]);
    }

    $approve = $db->prepare(
        'UPDATE assessment_exemption_requests
         SET status = ?,
             reviewed_at = ?,
             reviewed_by = ?,
             review_note = ?
         WHERE id = ?'
    );

    $approve->execute([
        'Approved',
        $createdAt,
        $user['id'],
        '',
        $requestId,
    ]);

    $db->commit();

    echo json_encode([
        'id' => $tokenId,
        'request_id' => $requestId,
        'status' => 'Approved',
        'token' => $token,
        'starts_at' => $startText,
        'expires_at' => $endText,
        'reviewed_at' => $createdAt,
    ]);

} catch (Throwable $error) {
    failExemptionToken(500, 'Could not generate the exemption token.');
}