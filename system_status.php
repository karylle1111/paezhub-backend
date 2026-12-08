<?php

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Use GET to check system status.']);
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

require __DIR__ . '/database.php';

try {
    if (!$actorId || $sessionVersion === null) {
        throw new RuntimeException('Please sign in.', 401);
    }

    $db = connectDatabase();

    $authQuery = $db->prepare(
        'SELECT role, session_version, suspended_at, deleted_at
         FROM users
         WHERE id = ?
         LIMIT 1'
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
            'Only Superadmin can view system diagnostics.',
            403
        );
    }

    $pingStarted = hrtime(true);
    $db->query('SELECT 1')->fetchColumn();
    $databaseResponseMs = round(
        (hrtime(true) - $pingStarted) / 1000000,
        2
    );

    $diskTotal = @disk_total_space(__DIR__);
    $diskFree = @disk_free_space(__DIR__);

    $diskAvailable =
        $diskTotal !== false &&
        $diskFree !== false &&
        $diskTotal > 0;

    $diskUsed = $diskAvailable
        ? max(0, $diskTotal - $diskFree)
        : null;

    $diskUsedPercent = $diskAvailable
        ? round(($diskUsed / $diskTotal) * 100, 2)
        : null;

    $diskStatus = !$diskAvailable
        ? 'unknown'
        : (
            $diskUsedPercent >= 95
                ? 'critical'
                : ($diskUsedPercent >= 85 ? 'warning' : 'ok')
        );

    $databaseBytes = null;

    try {
        $databaseBytes = (int) $db->query(
            'SELECT COALESCE(
                SUM(DATA_LENGTH + INDEX_LENGTH),
                0
             )
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()'
        )->fetchColumn();
    } catch (PDOException $error) {
        error_log(
            '[PAEZ Hub database storage] ' . $error->getMessage()
        );
    }

    $readFileTotals = static function (
        PDO $connection,
        string $sql
    ): array {
        try {
            $row = $connection->query($sql)->fetch();

            return [
                'available' => true,
                'files' => (int) $row['files'],
                'bytes' => (int) $row['bytes'],
            ];
        } catch (PDOException $error) {
            error_log(
                '[PAEZ Hub file totals] ' . $error->getMessage()
            );

            return [
                'available' => false,
                'files' => null,
                'bytes' => null,
            ];
        }
    };

    $modules = $readFileTotals(
        $db,
        'SELECT COUNT(*) AS files,
                COALESCE(SUM(file_size), 0) AS bytes
         FROM module_files'
    );

    $attachments = $readFileTotals(
        $db,
        'SELECT COUNT(*) AS files,
                COALESCE(SUM(supporting_file_size), 0) AS bytes
         FROM assessment_exemption_requests
         WHERE supporting_file_path IS NOT NULL'
    );

    $extensions = [];

    foreach (['pdo_mysql', 'mbstring', 'fileinfo'] as $extension) {
        $extensions[$extension] = extension_loaded($extension);
    }

    $storageDirectories = [];

    foreach ([
        'modules' => 'paezhub_module_storage',
        'exemption_attachments' => 'paezhub_exemption_storage',
    ] as $key => $folder) {
        $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . $folder;

        $storageDirectories[$key] = [
            'exists' => is_dir($path),
            'readable' => is_dir($path) && is_readable($path),
            'writable' => is_dir($path) && is_writable($path),
            'parent_writable' => is_writable(dirname($path)),
        ];
    }

    $requiredTables = [
        'users',
        'classes',
        'strands',
        'official_sections',
        'student_section_memberships',
        'assessments',
        'assessment_attempts',
        'module_files',
        'assessment_exemption_requests',
        'activity_logs',
    ];

    $missingTables = null;

    try {
        $tables = $db->query(
            'SELECT TABLE_NAME
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()'
        )->fetchAll(PDO::FETCH_COLUMN);

        $missingTables = array_values(
            array_diff($requiredTables, $tables)
        );
    } catch (PDOException $error) {
        error_log(
            '[PAEZ Hub schema check] ' . $error->getMessage()
        );
    }

    $checkedAt = new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Manila')
    );
        $deadlineWorker = [
        'status' => 'no_heartbeat',
        'message' => 'No continuous worker heartbeat received.',
        'last_seen_at' => null,
        'last_success_at' => null,
        'last_error_at' => null,
        'worker_state' => null,
        'age_seconds' => null,
        'checked_count' => null,
        'submitted_count' => null,
        'failed_count' => null,
    ];

    try {
        $heartbeatQuery = $db->prepare(
            "SELECT worker_state, last_seen_at,
                    last_success_at, last_error_at,
                    checked_count, submitted_count, failed_count
             FROM service_heartbeats
             WHERE service_name = ?
               AND run_mode = 'continuous'
             ORDER BY last_seen_at DESC, instance_id DESC
             LIMIT 1"
        );
        $heartbeatQuery->execute(['assessment_deadline_worker']);
        $heartbeat = $heartbeatQuery->fetch();

        if ($heartbeat) {
            $seenAt = new DateTimeImmutable(
                $heartbeat['last_seen_at'],
                $checkedAt->getTimezone()
            );

            $age = $checkedAt->getTimestamp()
                - $seenAt->getTimestamp();

            if ($age < -10) {
                $workerStatus = 'clock_mismatch';
                $workerMessage =
                    'Worker clock differs from the server. Check time settings.';
            } elseif ($age > 90) {
                $workerStatus = 'delayed';
                $workerMessage =
                    'Heartbeat is delayed. The worker may be stopped or busy.';
            } elseif ($heartbeat['worker_state'] === 'error') {
                $workerStatus = 'error';
                $workerMessage =
                    'Worker reported processing errors. Check its terminal.';
            } else {
                $workerStatus = 'recent';
                $workerMessage = $heartbeat['worker_state'] === 'busy'
                    ? 'Recent heartbeat; another worker holds the processing lock.'
                    : 'Recent heartbeat received.';
            }

            $deadlineWorker['status'] = $workerStatus;
            $deadlineWorker['message'] = $workerMessage;
            $deadlineWorker['worker_state'] =
                $heartbeat['worker_state'];
            $deadlineWorker['age_seconds'] = max(0, $age);

            foreach ([
                'last_seen_at',
                'last_success_at',
                'last_error_at',
            ] as $field) {
                $deadlineWorker[$field] = $heartbeat[$field] !== null
                    ? (new DateTimeImmutable(
                        $heartbeat[$field],
                        $checkedAt->getTimezone()
                    ))->format(DateTimeInterface::ATOM)
                    : null;
            }

            foreach ([
                'checked_count',
                'submitted_count',
                'failed_count',
            ] as $field) {
                $deadlineWorker[$field] = (int) $heartbeat[$field];
            }
        }
    } catch (Throwable $error) {
        error_log(
            '[PAEZ Hub heartbeat status] ' . $error->getMessage()
        );

        $deadlineWorker['status'] = 'unavailable';
        $deadlineWorker['message'] =
            'Unable to read worker heartbeat. Check migration 038 and server logs.';
    }

    echo json_encode([
        'checked_at' => $checkedAt->format(DateTimeInterface::ATOM),

        'environment' => getenv('PAEZ_ENVIRONMENT') === 'Cloud'
            ? 'Cloud'
            : 'Local Hub',

        'disk' => [
            'scope' => 'Filesystem containing the backend',
            'available' => $diskAvailable,
            'status' => $diskStatus,
            'total_bytes' => $diskAvailable ? $diskTotal : null,
            'free_bytes' => $diskAvailable ? $diskFree : null,
            'used_bytes' => $diskUsed,
            'used_percent' => $diskUsedPercent,
        ],

        'database' => [
            'connected' => true,
            'response_ms' => $databaseResponseMs,
            'estimated_bytes' => $databaseBytes,
        ],

        'registered_files' => [
            'modules' => $modules,
            'exemption_attachments' => $attachments,
        ],

        'runtime' => [
            'php_version' => PHP_VERSION,
            'os_family' => PHP_OS_FAMILY,
            'server_software' => $_SERVER['SERVER_SOFTWARE'] ?? PHP_SAPI,
            'extensions' => $extensions,
        ],

        'storage_directories' => $storageDirectories,

        'core_schema' => [
            'checked' => $missingTables !== null,
            'missing_tables' => $missingTables,
        ],

        'deadline_worker' => $deadlineWorker,

        'backups' => [
            'status' => 'not_configured',
        ],

        'cloud_sync' => [
            'status' => 'not_configured',
            'available' => false,
        ],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    $status = !($error instanceof PDOException)
        && in_array($error->getCode(), [401, 403], true)
            ? $error->getCode()
            : 503;

    if ($status === 503) {
        error_log('[PAEZ Hub system status] ' . $error->getMessage());
    }

    http_response_code($status);

    echo json_encode([
        'error' => $status === 503
            ? 'System diagnostics are temporarily unavailable.'
            : $error->getMessage(),
    ]);
}