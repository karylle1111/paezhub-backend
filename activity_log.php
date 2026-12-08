<?php

function recordActivity(
    PDO $db,
    string $actorId,
    string $action,
    string $detail = ''
): void {
    $action = trim($action);
    $detail = trim($detail);

    if ($action === '' || mb_strlen($action) > 80) {
        throw new InvalidArgumentException('Invalid activity action.');
    }

    if (mb_strlen($detail) > 500) {
        throw new InvalidArgumentException('Activity detail is too long.');
    }

    $environment = getenv('PAEZ_ENVIRONMENT') === 'Cloud'
        ? 'Cloud'
        : 'Local Hub';

    $occurredAt = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Manila')
    ))->format('Y-m-d H:i:s');

    // Derive the role from the database, never from browser input.
    $query = $db->prepare(
        'INSERT INTO activity_logs
            (id, actor_id, actor_role, action, detail,
             environment, occurred_at)
         SELECT UUID(), id, role, ?, ?, ?, ?
         FROM users
         WHERE id = ?'
    );

    $query->execute([
        $action,
        $detail,
        $environment,
        $occurredAt,
        $actorId,
    ]);

    if ($query->rowCount() !== 1) {
        throw new RuntimeException('Could not identify the activity actor.');
    }
}