<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function failActivity(int $status, string $message): never
{
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    failActivity(405, 'Use GET to retrieve activity logs.');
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
    failActivity(401, 'Please sign in.');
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
        failActivity(401, 'Your session has expired.');
    }

    if ($actor['role'] !== 'Superadmin') {
        failActivity(403, 'Only Super Admin can view these activity logs.');
    }

    $query = $db->query(
        "SELECT
            events.event_id,
            events.event_action,
            events.previous_role,
            events.new_role,
            events.changed_at,
            reviewer.email AS actor_email,
            CONCAT_WS(
                ' ',
                NULLIF(reviewer.first_name, ''),
                NULLIF(reviewer.middle_name, ''),
                NULLIF(reviewer.last_name, ''),
                NULLIF(reviewer.name_suffix, '')
            ) AS actor_name,
            target.email AS target_email,
            CONCAT_WS(
                ' ',
                NULLIF(target.first_name, ''),
                NULLIF(target.middle_name, ''),
                NULLIF(target.last_name, ''),
                NULLIF(target.name_suffix, '')
            ) AS target_name
         FROM (
            SELECT
                CONCAT('status-', id) AS event_id,
                user_id,
                changed_by,
                CAST(action AS CHAR) AS event_action,
                NULL AS previous_role,
                NULL AS new_role,
                changed_at
            FROM account_status_audit

            UNION ALL

            SELECT
                CONCAT('role-', id) AS event_id,
                user_id,
                changed_by,
                'Role changed' AS event_action,
                CAST(previous_role AS CHAR),
                CAST(new_role AS CHAR),
                changed_at
            FROM account_role_audit
         ) AS events
         JOIN users AS reviewer ON reviewer.id = events.changed_by
         JOIN users AS target ON target.id = events.user_id
         ORDER BY events.changed_at DESC, events.event_id DESC
         LIMIT 201"
    );

    $rows = $query->fetchAll();
    $hasMore = count($rows) > 200;
    $rows = array_slice($rows, 0, 200);

    $actionLabels = [
        'Suspended' => 'Suspend account',
        'Resumed' => 'Resume account',
        'Deleted' => 'Delete account',
        'Restored' => 'Restore account',
        'Role changed' => 'Demote access',
    ];

    $logs = [];

    foreach ($rows as $row) {
        $targetName = trim($row['target_name']);
        $target = $targetName !== ''
            ? $targetName . ' (' . $row['target_email'] . ')'
            : $row['target_email'];

        $detail = $target;

        if ($row['event_action'] === 'Role changed') {
            $detail .= ': ' . $row['previous_role']
                . ' to ' . $row['new_role'];
        }

        $actorName = trim($row['actor_name']);

        $logs[] = [
            'id' => $row['event_id'],
            'name' => $actorName !== ''
                ? $actorName
                : $row['actor_email'],
            'email' => $row['actor_email'],
            'role' => 'Superadmin',
            'action' => $actionLabels[$row['event_action']]
                ?? $row['event_action'],
            'detail' => $detail,
            'occurred_at' => $row['changed_at'],
            'environment' => 'Local Hub',
        ];
    }

        $activityQuery = $db->query(
        "SELECT
            activity.id,
            activity.actor_role,
            activity.action,
            activity.detail,
            activity.environment,
            activity.occurred_at,
            actor.email,
            CONCAT_WS(
                ' ',
                NULLIF(actor.first_name, ''),
                NULLIF(actor.middle_name, ''),
                NULLIF(actor.last_name, ''),
                NULLIF(actor.name_suffix, '')
            ) AS actor_name
         FROM activity_logs AS activity
         INNER JOIN users AS actor ON actor.id = activity.actor_id
         ORDER BY activity.occurred_at DESC, activity.id DESC
         LIMIT 201"
    );

    foreach ($activityQuery->fetchAll() as $activity) {
        $actorName = trim($activity['actor_name']);

        $logs[] = [
            'id' => 'activity-' . $activity['id'],
            'name' => $actorName !== ''
                ? $actorName
                : $activity['email'],
            'email' => $activity['email'],
            'role' => $activity['actor_role'],
            'action' => $activity['action'],
            'detail' => $activity['detail'],
            'occurred_at' => $activity['occurred_at'],
            'environment' => $activity['environment'],
        ];
    }

    // Combine account-management events and user activities.
    usort($logs, static function (array $left, array $right): int {
        return strcmp($right['occurred_at'], $left['occurred_at'])
            ?: strcmp($right['id'], $left['id']);
    });

    $hasMore = $hasMore || count($logs) > 200;
    $logs = array_slice($logs, 0, 200);
    
    echo json_encode([
        'logs' => $logs,
        'has_more' => $hasMore,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    failActivity(500, 'Activity logs are temporarily unavailable.');
}