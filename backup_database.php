<?php

require_once __DIR__ . '/backup_config.php';

function paezExportBackupDatabase(
    string $workingDirectory,
    ?callable $heartbeat = null
): array {
    if (PHP_SAPI !== 'cli') {
        throw new RuntimeException('Database exports require the CLI worker.');
    }

    if (!is_callable('proc_open')) {
        throw new RuntimeException('Process execution is unavailable.');
    }

    $directory = realpath($workingDirectory);

    if ($directory === false || !is_dir($directory)) {
        throw new RuntimeException('Backup working directory is missing.');
    }

    $config = paezBackupConfig();
    $executable = $config['mysqldump_executable'];

    if (!is_file($executable) || !is_executable($executable)) {
        throw new RuntimeException('MySQL dump executable is unavailable.');
    }

    $sqlPath = $directory . DIRECTORY_SEPARATOR . 'database.sql';
    $errorPath = $directory . DIRECTORY_SEPARATOR . 'dump-errors.log';

    if (file_exists($sqlPath) || file_exists($errorPath)) {
        throw new RuntimeException('Backup working directory is not empty.');
    }

    $command = [
        $executable,
        '--no-defaults',
        '--login-path=paezhub_backup',
        '--host=localhost',
        '--user=paez_app',
        '--single-transaction',
        '--quick',
        '--skip-lock-tables',
        '--no-tablespaces',
        '--set-gtid-purged=OFF',
        '--hex-blob',
        '--default-character-set=utf8mb4',
        '--result-file=' . $sqlPath,
        'paez_hub',
    ];

    $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $nullDevice, 'wb'],
        2 => ['file', $errorPath, 'xb'],
    ];

    $process = null;
    $pipes = [];
    $completed = false;

    try {
        $process = proc_open(
            $command,
            $descriptors,
            $pipes,
            $directory,
            null,
            ['bypass_shell' => true]
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start database export.');
        }

        fclose($pipes[0]);
        unset($pipes[0]);

        $started = hrtime(true);
        $lastHeartbeat = 0.0;
        $exitCode = -1;

        while (true) {
            $status = proc_get_status($process);

            if ($status === false) {
                throw new RuntimeException('Could not check database export.');
            }

            if (!$status['running']) {
                $exitCode = (int) $status['exitcode'];
                break;
            }

            $elapsed = (hrtime(true) - $started) / 1000000000;

            if ($elapsed > 600) {
                throw new RuntimeException('Database export exceeded 10 minutes.');
            }

            if ($heartbeat !== null && $elapsed - $lastHeartbeat >= 5) {
                $heartbeat();
                $lastHeartbeat = $elapsed;
            }

            usleep(250000);
        }

        $closeCode = proc_close($process);
        $process = null;

        if ($exitCode < 0) {
            $exitCode = $closeCode;
        }

        if ($exitCode !== 0) {
            $details = is_file($errorPath)
                ? file_get_contents($errorPath, false, null, 0, 2000)
                : '';

            error_log(
                '[PAEZ Hub database export] Exit '
                . $exitCode . ': ' . trim((string) $details)
            );

            throw new RuntimeException(
                'Database export failed. Check the worker error log.'
            );
        }

        clearstatcache(true, $sqlPath);

        $bytes = is_file($sqlPath) ? filesize($sqlPath) : false;

        if ($bytes === false || $bytes === 0) {
            throw new RuntimeException('Database export is empty.');
        }

        $checksum = hash_file('sha256', $sqlPath);

        if ($checksum === false) {
            throw new RuntimeException('Could not checksum database export.');
        }

        $completed = true;

        return [
            'path' => $sqlPath,
            'bytes' => $bytes,
            'sha256' => $checksum,
        ];
    } finally {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        if (is_resource($process)) {
            $status = proc_get_status($process);

            if ($status !== false && $status['running']) {
                proc_terminate($process, 9);
            }

            proc_close($process);
        }

        if (is_file($errorPath)) {
            @unlink($errorPath);
        }

        if (!$completed && is_file($sqlPath)) {
            @unlink($sqlPath);
        }
    }
}