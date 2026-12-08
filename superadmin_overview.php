<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function failOverview(int $status, string $message): never
{
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failOverview(405, 'Use GET to retrieve the overview.');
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
    failOverview(401, 'Please sign in.');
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
        failOverview(401, 'Your session has expired.');
    }

    if ($actor['role'] !== 'Superadmin') {
        failOverview(403, 'Only Super Admin can view this overview.');
    }

    $query = $db->query(
        "SELECT
            (
                SELECT COUNT(*)
                FROM users
                WHERE suspended_at IS NULL
                  AND deleted_at IS NULL
            ) AS active_users,
            (
                SELECT COUNT(*)
                FROM classes
                WHERE archived_at IS NULL
            ) AS active_classes,
            (
                SELECT COUNT(*)
                FROM support_reports
                WHERE kind <> 'Feedback'
                  AND status IN ('Open', 'In Progress')
            ) AS open_bug_reports"
    );

    $counts = $query->fetch();

    $timezone = new DateTimeZone('Asia/Manila');

    echo json_encode([
        'overview' => [
            'active_users' => (int) $counts['active_users'],
            'active_classes' => (int) $counts['active_classes'],
            'open_bug_reports' => (int) $counts['open_bug_reports'],
        ],
        'generated_at' => (new DateTimeImmutable('now', $timezone))
            ->format('Y-m-d H:i:s'),
    ]);
} catch (Throwable $error) {
    failOverview(500, 'The overview is temporarily unavailable.');
}