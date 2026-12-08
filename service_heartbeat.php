<?php

function recordServiceHeartbeat(
    PDO $db,
    string $serviceName,
    string $instanceId,
    string $runMode,
    string $workerState,
    array $stats = []
): bool {
    try {
        if (!preg_match('/^[a-z][a-z0-9_]{0,79}$/D', $serviceName)
            || !preg_match('/^[a-f0-9]{32}$/D', $instanceId)
            || !in_array($runMode, ['continuous', 'once'], true)
            || !in_array(
                $workerState,
                ['starting', 'running', 'idle', 'busy', 'error', 'finished'],
                true
            )) {
            throw new InvalidArgumentException(
                'Invalid service heartbeat information.'
            );
        }

        $now = (new DateTimeImmutable(
            'now',
            new DateTimeZone('Asia/Manila')
        ))->format('Y-m-d H:i:s');

        $successAt = in_array(
            $workerState,
            ['idle', 'finished'],
            true
        ) ? $now : null;

        $errorAt = $workerState === 'error' ? $now : null;

        $errors = is_array($stats['errors'] ?? null)
            ? count($stats['errors'])
            : 0;

        $failed = $workerState === 'error'
            ? max(1, $errors)
            : $errors;

        $values = [
            $runMode,
            $workerState,
            $now,
            $successAt,
            $errorAt,
            max(0, (int) ($stats['checked'] ?? 0)),
            max(0, (int) ($stats['submitted'] ?? 0)),
            $failed,
        ];

        $query = $db->prepare(
            'INSERT INTO service_heartbeats
                (
                    service_name,
                    instance_id,
                    run_mode,
                    worker_state,
                    last_seen_at,
                    last_success_at,
                    last_error_at,
                    checked_count,
                    submitted_count,
                    failed_count
                )
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                run_mode = ?,
                worker_state = ?,
                last_seen_at = ?,
                last_success_at = COALESCE(?, last_success_at),
                last_error_at = COALESCE(?, last_error_at),
                checked_count = ?,
                submitted_count = ?,
                failed_count = ?'
        );

        $query->execute([
            $serviceName,
            $instanceId,
            ...$values,
            ...$values,
        ]);

        return true;
    } catch (Throwable $error) {
        // Monitoring failure must not stop assessment finalization.
        static $lastWarningAt = 0;

        if (time() - $lastWarningAt >= 60) {
            error_log(
                '[PAEZ Hub heartbeat] ' . $error->getMessage()
            );
            $lastWarningAt = time();
        }

        return false;
    }
}