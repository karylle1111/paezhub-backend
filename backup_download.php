<?php

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Use GET to download a backup.']);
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

$handle = null;

try {
    if (!$actorId || $sessionVersion === null) {
        throw new RuntimeException('Please sign in.', 401);
    }

    $jobId = $_GET['job_id'] ?? '';

    if (!is_string($jobId)
        || !preg_match(
            '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i',
            $jobId
        )) {
        throw new RuntimeException('Invalid backup ID.', 400);
    }

    $db = connectDatabase();

    $auth = $db->prepare(
        'SELECT role, session_version, suspended_at, deleted_at
         FROM users
         WHERE id = ?
         LIMIT 1'
    );

    $auth->execute([$actorId]);
    $actor = $auth->fetch();

    if (!$actor
        || (int) $actor['session_version'] !== (int) $sessionVersion
        || $actor['suspended_at'] !== null
        || $actor['deleted_at'] !== null) {
        throw new RuntimeException('Your session has expired.', 401);
    }

    if ($actor['role'] !== 'Superadmin') {
        throw new RuntimeException(
            'Only Superadmin can download backups.',
            403
        );
    }

    set_time_limit(0);

    $config = paezBackupConfig();

    $query = $db->prepare(
        'SELECT status, archive_name, archive_bytes, archive_sha256
         FROM backup_jobs
         WHERE id = ? AND environment = ?
         LIMIT 1'
    );

    $query->execute([$jobId, $config['environment']]);
    $job = $query->fetch();

    if (!$job) {
        throw new RuntimeException('Backup not found.', 404);
    }

    if ($job['status'] !== 'Completed') {
        throw new RuntimeException(
            'This backup is not ready for download.',
            409
        );
    }

    $archiveName = strtolower($jobId) . '.zip';

    if ($job['archive_name'] !== $archiveName
        || (int) $job['archive_bytes'] < 1
        || !is_string($job['archive_sha256'])
        || !preg_match('/^[0-9a-f]{64}$/', $job['archive_sha256'])) {
        throw new RuntimeException(
            'Backup metadata is invalid. Create a new backup.',
            409
        );
    }

    $root = realpath($config['backup_directory']);
    $candidate = $config['backup_directory'] . '/' . $archiveName;
    $path = realpath($candidate);

    if ($root === false
        || $path === false
        || is_link($config['backup_directory'])
        || is_link($candidate)
        || dirname($path) !== $root
        || !is_file($path)
        || !is_readable($path)) {
        throw new RuntimeException(
            'Backup archive is missing or unavailable.',
            404
        );
    }

    $handle = @fopen($path, 'rb');

    if ($handle === false
        || !flock($handle, LOCK_SH | LOCK_NB)) {
        throw new RuntimeException(
            'Backup archive is temporarily unavailable.',
            409
        );
    }

    $stat = fstat($handle);
    $hash = hash_init('sha256');
    $bytesRead = hash_update_stream($hash, $handle);
    $checksum = hash_final($hash);

    if ($stat === false
        || $stat['size'] !== (int) $job['archive_bytes']
        || $bytesRead !== (int) $job['archive_bytes']
        || !hash_equals($job['archive_sha256'], $checksum)) {
        throw new RuntimeException(
            'Backup integrity check failed. Create a new backup.',
            409
        );
    }

    if (!rewind($handle)) {
        throw new RuntimeException(
            'Could not read backup archive.',
            409
        );
    }

    recordActivity(
        $db,
        $actorId,
        'Backup download requested',
        'Backup job: ' . $jobId
    );

    header('Content-Type: application/zip');

    header(
        'Content-Disposition: attachment; filename="paezhub-backup-'
        . $archiveName . '"'
    );

       header('Content-Length: ' . $stat['size']);

    if (fpassthru($handle) === false) {
        error_log(
            '[PAEZ Hub backup download] Archive streaming failed.'
        );
    }
} catch (Throwable $error) {
    error_log(
        '[PAEZ Hub backup download] ' . $error->getMessage()
    );

    if (!headers_sent()) {
        $status = $error instanceof RuntimeException
            ? (int) $error->getCode()
            : 500;

        if (!in_array($status, [400, 401, 403, 404, 409], true)) {
            $status = 500;
        }

        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');

        echo json_encode([
            'error' => $status === 500
                ? 'Backup download is temporarily unavailable.'
                : $error->getMessage(),
        ]);
    }
} finally {
    if (is_resource($handle)) {
        fclose($handle);
    }
}