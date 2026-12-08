<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if (!in_array($method, ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    echo json_encode(['error' => 'Use GET or POST.']);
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

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/backup_config.php';
require_once __DIR__ . '/activity_log.php';

$db = null;
$queueLocked = false;

try {
    if (!$actorId || $sessionVersion === null) {
        throw new RuntimeException('Please sign in.', 401);
    }

    if ($method === 'POST') {
        $contentType = strtolower(
            trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])
        );

        if ($contentType !== 'application/json') {
            throw new RuntimeException('Send a JSON request.', 415);
        }

        if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
            throw new RuntimeException('Cross-site requests are not allowed.', 403);
        }

        $input = json_decode(file_get_contents('php://input'), true);

        if (!is_array($input) || ($input['action'] ?? '') !== 'create') {
            throw new RuntimeException('Invalid backup action.', 400);
        }
    }

    $db = connectDatabase();

    if ($method === 'POST') {
        $db->beginTransaction();
    }

    $authQuery = $db->prepare(
        'SELECT role, session_version, suspended_at, deleted_at
         FROM users
         WHERE id = ?
         LIMIT 1' . ($method === 'POST' ? ' FOR UPDATE' : '')
    );

    $authQuery->execute([$actorId]);
    $actor = $authQuery->fetch();

    if (!$actor
        || (int) $actor['session_version'] !== (int) $sessionVersion
        || $actor['suspended_at'] !== null
        || $actor['deleted_at'] !== null) {
        throw new RuntimeException('Your session has expired.', 401);
    }

    if ($actor['role'] !== 'Superadmin') {
        throw new RuntimeException(
            'Only Superadmin can manage backups.',
            403
        );
    }

    $config = paezBackupConfig();

    if ($method === 'GET') {
        $query = $db->prepare(
            'SELECT id, status, environment,
                    archive_bytes, archive_sha256,
                    requested_at, started_at, heartbeat_at,
                    finished_at, error_code
             FROM backup_jobs
             WHERE environment = ?
             ORDER BY requested_at DESC, id DESC
             LIMIT 50'
        );

        $query->execute([$config['environment']]);
        $jobs = $query->fetchAll();

        $timezone = new DateTimeZone('Asia/Manila');

        foreach ($jobs as &$job) {
            foreach ([
                'requested_at',
                'started_at',
                'heartbeat_at',
                'finished_at',
            ] as $field) {
                if ($job[$field] !== null) {
                    $job[$field] = (new DateTimeImmutable(
                        $job[$field],
                        $timezone
                    ))->format(DateTimeInterface::ATOM);
                }
            }
        }

        unset($job);

        echo json_encode(['jobs' => $jobs]);
    } else {
        $queueLocked = (int) $db->query(
            "SELECT GET_LOCK('paezhub_backup_queue', 0)"
        )->fetchColumn() === 1;

        if (!$queueLocked) {
            throw new RuntimeException(
                'Another backup request is being processed. Try again.',
                409
            );
        }

        $activeQuery = $db->prepare(
            "SELECT id
             FROM backup_jobs
             WHERE environment = ?
               AND status IN ('Queued', 'Running')
             LIMIT 1"
        );

        $activeQuery->execute([$config['environment']]);

        if ($activeQuery->fetch()) {
            throw new RuntimeException(
                'A backup is already queued or running.',
                409
            );
        }

        $jobId = $db->query('SELECT UUID()')->fetchColumn();

        $requestedAt = (new DateTimeImmutable(
            'now',
            new DateTimeZone('Asia/Manila')
        ))->format('Y-m-d H:i:s');

        $insert = $db->prepare(
            "INSERT INTO backup_jobs
                (id, requested_by, status, environment, requested_at)
             VALUES (?, ?, 'Queued', ?, ?)"
        );

        $insert->execute([
            $jobId,
            $actorId,
            $config['environment'],
            $requestedAt,
        ]);

        recordActivity(
            $db,
            $actorId,
            'Backup requested',
            'Backup job: ' . $jobId
        );

        $db->commit();

        http_response_code(202);

        echo json_encode([
            'job' => [
                'id' => $jobId,
                'status' => 'Queued',
            ],
        ]);
    }
} catch (Throwable $error) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }

    $status = $error instanceof RuntimeException
        ? (int) $error->getCode()
        : 500;

    if (!in_array($status, [400, 401, 403, 409, 415], true)) {
        $status = 500;
        error_log('[PAEZ Hub backup jobs] ' . $error->getMessage());
    }

    http_response_code($status);

    echo json_encode([
        'error' => $status === 500
            ? 'Backup requests are temporarily unavailable.'
            : $error->getMessage(),
    ]);
} finally {
    if ($queueLocked && $db instanceof PDO) {
        try {
            $db->query(
                "SELECT RELEASE_LOCK('paezhub_backup_queue')"
            );
        } catch (Throwable $error) {
            error_log('[PAEZ Hub backup queue] Could not release lock.');
        }
    }
}