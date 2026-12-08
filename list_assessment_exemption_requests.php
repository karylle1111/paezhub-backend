<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function failExemptionList($status, $message) {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failExemptionList(405, 'Use GET to load exemption requests.');
}

session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
]);

session_start();

if (empty($_SESSION['user_id']) ||
    !isset($_SESSION['session_version'])) {
    failExemptionList(401, 'Please sign in.');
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
        (int) $user['session_version'] !==
        (int) $_SESSION['session_version']) {
        failExemptionList(401, 'Your session has expired.');
    }
    $tokenCodeColumn = $user['role'] === 'Student'
        ? 't.token_code'
        : 'NULL';
    if ($user['role'] === 'Student') {
        $accessCondition = 'r.student_id = ?';
    } elseif ($user['role'] === 'Admin') {
        $accessCondition = 'c.teacher_id = ?';
    } else {
        failExemptionList(403, 'Access denied.');
    }

    $requestsQuery = $db->prepare(
        'SELECT
            r.id,
            r.assessment_id,
            r.class_id,
            r.student_id,
            r.reason,
            r.status,
            r.requested_at,
            r.reviewed_at,
            r.review_note,
                        ' . $tokenCodeColumn . ' AS token_code,
                        t.starts_at AS token_starts_at,
            t.expires_at AS token_expires_at,
            t.used_at AS token_used_at,
            t.revoked_at AS token_revoked_at,
            r.supporting_file_name,
            r.supporting_file_mime,
            r.supporting_file_size,
            a.title AS assessment_title,
            c.subject,
            c.section,
            u.email AS student_email,
            u.first_name,
            u.last_name
         FROM assessment_exemption_requests AS r
         INNER JOIN assessments AS a ON a.id = r.assessment_id
         INNER JOIN classes AS c ON c.id = r.class_id
         INNER JOIN users AS u ON u.id = r.student_id
                  LEFT JOIN assessment_exemption_tokens AS t
            ON t.request_id = r.id
         WHERE ' . $accessCondition . '
         ORDER BY r.requested_at DESC, r.id DESC'
    );

    $requestsQuery->execute([$user['id']]);

        $requests = $requestsQuery->fetchAll();
    $timezone = new DateTimeZone('Asia/Manila');
    $now = new DateTimeImmutable('now', $timezone);

    foreach ($requests as &$request) {
        if (
            $request['status'] !== 'Approved' ||
            $request['token_used_at'] !== null ||
            $request['token_revoked_at'] !== null ||
            !$request['token_expires_at'] ||
            new DateTimeImmutable(
                $request['token_expires_at'],
                $timezone
            ) <= $now
        ) {
            $request['token_code'] = null;
        }
    }
    unset($request);

    echo json_encode([
        'requests' => $requests,
    ]);

} catch (Throwable $error) {
    failExemptionList(500, 'Could not load exemption requests.');
}