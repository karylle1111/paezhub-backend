<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$db = null;

function failExemptionRejection($status, $message) {
    global $db;

    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    failExemptionRejection(405, 'Use POST to reject a request.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) ||
    !isset($_SESSION['session_version'])) {
    failExemptionRejection(401, 'Please sign in.');
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    failExemptionRejection(400, 'Invalid request data.');
}

$requestId = $input['request_id'] ?? '';
$note = $input['review_note'] ?? '';

if (!is_string($requestId) ||
    !preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
        $requestId
    ) ||
    !is_string($note)) {
    failExemptionRejection(400, 'Invalid request details.');
}

$note = trim($note);

if (mb_strlen($note) > 500) {
    failExemptionRejection(400, 'The review note must be 500 characters or fewer.');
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
        failExemptionRejection(401, 'Your session has expired.');
    }

    if ($user['role'] !== 'Admin') {
        failExemptionRejection(403, 'Only teachers can review requests.');
    }

    $db->beginTransaction();

    $requestQuery = $db->prepare(
        'SELECT r.id, r.status
         FROM assessment_exemption_requests AS r
         INNER JOIN classes AS c ON c.id = r.class_id
         WHERE r.id = ?
           AND c.teacher_id = ?
           AND c.archived_at IS NULL
         LIMIT 1
         FOR UPDATE'
    );
    $requestQuery->execute([$requestId, $user['id']]);
    $request = $requestQuery->fetch();

    if (!$request) {
        failExemptionRejection(404, 'Request or active class not found.');
    }

    if ($request['status'] === 'Rejected') {
        $db->commit();
        echo json_encode([
            'id' => $requestId,
            'status' => 'Rejected',
            'message' => 'This request was already rejected.',
        ]);
        exit;
    }

    if ($request['status'] !== 'Pending') {
        failExemptionRejection(409, 'This request has already been reviewed.');
    }

    $reviewedAt = (new DateTimeImmutable(
        'now', new DateTimeZone('Asia/Manila')
    ))->format('Y-m-d H:i:s');

    $update = $db->prepare(
        'UPDATE assessment_exemption_requests
         SET status = ?,
             reviewed_at = ?,
             reviewed_by = ?,
             review_note = ?
         WHERE id = ?'
    );

    $update->execute([
        'Rejected',
        $reviewedAt,
        $user['id'],
        $note,
        $requestId,
    ]);

    $db->commit();

    echo json_encode([
        'id' => $requestId,
        'status' => 'Rejected',
        'reviewed_at' => $reviewedAt,
        'review_note' => $note,
        'message' => 'Exemption request rejected.',
    ]);

} catch (Throwable $error) {
    failExemptionRejection(500, 'Could not reject the exemption request.');
}