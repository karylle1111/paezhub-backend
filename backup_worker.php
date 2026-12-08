<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/backup_archive.php';
require_once __DIR__ . '/activity_log.php';

foreach (array_slice($argv, 1) as $argument) {
    if ($argument !== '--once') {
        fwrite(
            STDERR,
            'Usage: php backup_worker.php [--once]' . PHP_EOL
        );
        exit(1);
    }
}

$once = in_array('--once', $argv, true);
$config = paezBackupConfig();
$timezone = new DateTimeZone('Asia/Manila');

$now = static function () use ($timezone): string {
    return (new DateTimeImmutable('now', $timezone))
        ->format('Y-m-d H:i:s');
};

$root = $config['backup_directory'];

if (is_link($root)
    || (!is_dir($root) && !@mkdir($root, 0700) && !is_dir($root))) {
    fwrite(STDERR, 'Backup storage is unavailable.' . PHP_EOL);
    exit(1);
}

$lockPath = $root . '/backup-worker.lock';

if (is_link($lockPath)) {
    fwrite(STDERR, 'Invalid backup worker lock file.' . PHP_EOL);
    exit(1);
}

$workerLock = @fopen($lockPath, 'c');

if ($workerLock === false
    || !flock($workerLock, LOCK_EX | LOCK_NB)) {
    fwrite(
        STDERR,
        'Another backup worker is active or storage is not writable.'
        . PHP_EOL
    );
    exit(1);
}

set_time_limit(0);

echo 'PAEZ Hub backup worker started.' . PHP_EOL;

echo $once
    ? 'Checking one queued request.' . PHP_EOL
    : 'Checking every 5 seconds. Press Ctrl+C to stop.' . PHP_EOL;

do {
    $db = null;
    $databaseLocked = false;
    $jobId = null;
    $exitCode = 0;

    try {
        $db = connectDatabase();

        $databaseLocked = (int) $db->query(
            "SELECT GET_LOCK('paezhub_backup_worker', 0)"
        )->fetchColumn() === 1;

        if (!$databaseLocked) {
            throw new RuntimeException(
                'Another database backup worker is active.'
            );
        }

        // Exclusive ownership means leftover Running jobs were interrupted.
        $interrupted = $db->prepare(
            "UPDATE backup_jobs
             SET status = 'Failed',
                 finished_at = ?,
                 error_code = 'WORKER_INTERRUPTED'
             WHERE environment = ?
               AND status = 'Running'"
        );

        $interrupted->execute([
            $now(),
            $config['environment'],
        ]);

        if ($interrupted->rowCount() > 0) {
            echo 'Marked interrupted backup jobs as Failed.' . PHP_EOL;
        }

        $db->beginTransaction();

        $query = $db->prepare(
            "SELECT id, requested_by
             FROM backup_jobs
             WHERE environment = ?
               AND status = 'Queued'
             ORDER BY requested_at, id
             LIMIT 1 FOR UPDATE"
        );

        $query->execute([$config['environment']]);
        $job = $query->fetch();

        if (!$job) {
            $db->commit();

            if ($once) {
                echo 'No queued backup requests.' . PHP_EOL;
            }
        } else {
            $auth = $db->prepare(
                'SELECT role, suspended_at, deleted_at
                 FROM users
                 WHERE id = ?
                 LIMIT 1'
            );

            $auth->execute([$job['requested_by']]);
            $requester = $auth->fetch();

            if (!$requester
                || $requester['role'] !== 'Superadmin'
                || $requester['suspended_at'] !== null
                || $requester['deleted_at'] !== null) {
                $reject = $db->prepare(
                    "UPDATE backup_jobs
                     SET status = 'Failed',
                         finished_at = ?,
                         error_code = 'REQUESTER_UNAVAILABLE'
                     WHERE id = ?
                       AND status = 'Queued'"
                );

                $reject->execute([$now(), $job['id']]);
                $db->commit();

                echo 'Rejected backup request: requester is no longer authorized.'
                    . PHP_EOL;

                $exitCode = 1;
            } else {
                $startedAt = $now();

                $start = $db->prepare(
                    "UPDATE backup_jobs
                     SET status = 'Running',
                         started_at = ?,
                         heartbeat_at = ?,
                         error_code = NULL
                     WHERE id = ?
                       AND status = 'Queued'"
                );

                $start->execute([
                    $startedAt,
                    $startedAt,
                    $job['id'],
                ]);

                if ($start->rowCount() !== 1) {
                    throw new RuntimeException(
                        'Could not claim backup request.'
                    );
                }

                $db->commit();

                $jobId = $job['id'];
                echo 'Creating backup: ' . $jobId . PHP_EOL;

                $lastHeartbeat = 0;

                $heartbeat = static function () use (
                    $db,
                    $jobId,
                    $now,
                    &$lastHeartbeat
                ): void {
                    $tick = hrtime(true);

                    if ($lastHeartbeat !== 0
                        && $tick - $lastHeartbeat < 5000000000) {
                        return;
                    }

                    $ownsLock = (int) $db->query(
                        "SELECT IS_USED_LOCK('paezhub_backup_worker')
                            = CONNECTION_ID()"
                    )->fetchColumn() === 1;

                    if (!$ownsLock) {
                        throw new RuntimeException(
                            'Backup worker lost database ownership.'
                        );
                    }

                    $update = $db->prepare(
                        "UPDATE backup_jobs
                         SET heartbeat_at = ?
                         WHERE id = ?
                           AND status = 'Running'"
                    );

                    $update->execute([$now(), $jobId]);
                    $lastHeartbeat = $tick;
                };

                $heartbeat();

                $archive = paezBuildBackupArchive(
                    $db,
                    $jobId,
                    $heartbeat
                );

                $db->beginTransaction();

                $finishedAt = $now();

                $finish = $db->prepare(
                    "UPDATE backup_jobs
                     SET status = 'Completed',
                         archive_name = ?,
                         archive_bytes = ?,
                         archive_sha256 = ?,
                         heartbeat_at = ?,
                         finished_at = ?,
                         error_code = NULL
                     WHERE id = ?
                       AND status = 'Running'"
                );

                $finish->execute([
                    $archive['archive_name'],
                    $archive['archive_bytes'],
                    $archive['archive_sha256'],
                    $finishedAt,
                    $finishedAt,
                    $jobId,
                ]);

                if ($finish->rowCount() !== 1) {
                    throw new RuntimeException(
                        'Could not record completed backup.'
                    );
                }

                recordActivity(
                    $db,
                    $job['requested_by'],
                    'Backup completed',
                    'Backup job: ' . $jobId
                );

                $db->commit();

                echo 'Backup completed: '
                    . $archive['archive_name'] . PHP_EOL;

                $jobId = null;
            }
        }
    } catch (Throwable $error) {
        $exitCode = 1;

        if ($db instanceof PDO && $db->inTransaction()) {
            try {
                $db->rollBack();
            } catch (Throwable $rollbackError) {
                fwrite(
                    STDERR,
                    'Could not roll back the database transaction.'
                    . PHP_EOL
                );
            }
        }

        if ($jobId !== null && $db instanceof PDO) {
            try {
                $failure = $db->prepare(
                    "UPDATE backup_jobs
                     SET status = 'Failed',
                         finished_at = ?,
                         error_code = 'BACKUP_FAILED'
                     WHERE id = ?
                       AND status = 'Running'"
                );

                $failure->execute([$now(), $jobId]);
            } catch (Throwable $saveError) {
                fwrite(
                    STDERR,
                    'Could not save job failure; next worker run will reconcile it.'
                    . PHP_EOL
                );
            }
        }

        fwrite(
            STDERR,
            'Backup worker error: '
                . $error->getMessage() . PHP_EOL
        );
    } finally {
        if ($databaseLocked && $db instanceof PDO) {
            try {
                $db->query(
                    "SELECT RELEASE_LOCK('paezhub_backup_worker')"
                );
            } catch (Throwable $error) {
                fwrite(
                    STDERR,
                    'Could not release database backup lock.'
                    . PHP_EOL
                );
            }
        }

        $db = null;
    }

    if ($once) {
        exit($exitCode);
    }

    sleep(5);
} while (true);