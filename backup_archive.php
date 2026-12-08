<?php

require_once __DIR__ . '/backup_config.php';
require_once __DIR__ . '/backup_database.php';

function paezBuildBackupArchive(
    PDO $db,
    string $jobId,
    ?callable $heartbeat = null
): array {
    if (PHP_SAPI !== 'cli' || $db->inTransaction()) {
        throw new RuntimeException(
            'Use the CLI worker outside a transaction.'
        );
    }

    if (!preg_match(
        '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i',
        $jobId
    )) {
        throw new RuntimeException('Invalid backup job ID.');
    }

    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('ZIP support is unavailable.');
    }

    $unsupported = $db->query(
        "SELECT TABLE_NAME
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_TYPE = 'BASE TABLE'
           AND (ENGINE IS NULL OR ENGINE <> 'InnoDB')
         LIMIT 1"
    )->fetchColumn();

    if ($unsupported !== false) {
        throw new RuntimeException(
            'Backup requires InnoDB application tables.'
        );
    }

    $config = paezBackupConfig();
    $root = $config['backup_directory'];

    if (is_link($root)) {
        throw new RuntimeException(
            'Backup storage must not be a symbolic link.'
        );
    }

    if (!is_dir($root)
        && !@mkdir($root, 0700)
        && !is_dir($root)) {
        throw new RuntimeException('Could not create backup storage.');
    }

    $root = realpath($root);

    if ($root === false || !is_writable($root)) {
        throw new RuntimeException('Backup storage is unavailable.');
    }

    $archiveName = strtolower($jobId) . '.zip';
    $finalPath = $root . '/' . $archiveName;
    $work = $root . '/' . strtolower($jobId) . '.work';

    if (file_exists($finalPath)
        || is_link($finalPath)
        || file_exists($work)
        || is_link($work)) {
        throw new RuntimeException('Backup job storage already exists.');
    }

    if (!@mkdir($work, 0700)) {
        throw new RuntimeException(
            'Could not create backup working directory.'
        );
    }

    $partialPath = $work . '/archive.partial';
    $zip = null;
    $zipOpen = false;

    $readReferences = static function () use ($db): array {
        return $db->query(
            "SELECT 'modules' AS category,
                    storage_name AS filename,
                    file_size AS bytes
             FROM module_files

             UNION ALL

             SELECT 'exemptions' AS category,
                    supporting_file_path AS filename,
                    supporting_file_size AS bytes
             FROM assessment_exemption_requests
             WHERE supporting_file_path IS NOT NULL

             ORDER BY category, filename"
        )->fetchAll(PDO::FETCH_ASSOC);
    };

    try {
        $references = $readReferences();
        $sources = [];

        foreach ($references as $reference) {
            $name = $reference['filename'];

            if (!is_string($name)
                || !preg_match(
                    '/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,149}$/',
                    $name
                )) {
                throw new RuntimeException(
                    'A stored file has an invalid name.'
                );
            }

            $storage = $reference['category'] === 'modules'
                ? $config['module_directory']
                : $config['exemption_directory'];

            $storageRoot = realpath($storage);
            $candidate = $storage . '/' . $name;
            $source = realpath($candidate);

            if ($storageRoot === false
                || $source === false
                || is_link($storage)
                || is_link($candidate)
                || dirname($source) !== $storageRoot
                || !is_file($source)
                || !is_readable($source)) {
                throw new RuntimeException(
                    'A referenced upload is missing or unreadable.'
                );
            }

            $bytes = filesize($source);

            if ($reference['bytes'] === null
                || $bytes === false
                || $bytes !== (int) $reference['bytes']) {
                throw new RuntimeException(
                    'An upload size does not match its database record.'
                );
            }

            $entryName = $reference['category'] . '/' . $name;

            if (isset($sources[$entryName])) {
                throw new RuntimeException(
                    'Duplicate stored file reference.'
                );
            }

            $sources[$entryName] = $source;
        }

        $exportStartedAt = (new DateTimeImmutable(
            'now',
            new DateTimeZone('Asia/Manila')
        ))->format(DateTimeInterface::ATOM);

        $export = paezExportBackupDatabase($work, $heartbeat);

        if ($references !== $readReferences()) {
            throw new RuntimeException(
                'Uploads changed during export. Request a new backup.'
            );
        }

        $sources = ['database.sql' => $export['path']] + $sources;
        $entries = [];
        $zip = new ZipArchive();

        if ($zip->open(
            $partialPath,
            ZipArchive::CREATE | ZipArchive::EXCL
        ) !== true) {
            throw new RuntimeException(
                'Could not create backup archive.'
            );
        }

        $zipOpen = true;

        foreach ($sources as $entryName => $source) {
            clearstatcache(true, $source);

            $bytes = filesize($source);
            $checksum = hash_file('sha256', $source);

            if ($bytes === false
                || $checksum === false
                || !$zip->addFile($source, $entryName)) {
                throw new RuntimeException(
                    'Could not add a backup file.'
                );
            }

            $entries[] = [
                'name' => $entryName,
                'bytes' => $bytes,
                'sha256' => $checksum,
            ];

            if ($heartbeat !== null) {
                $heartbeat();
            }
        }

        $manifest = json_encode([
            'format_version' => $config['format_version'],
            'job_id' => $jobId,
            'environment' => $config['environment'],
            'database' => 'paez_hub',
            'export_started_at' => $exportStartedAt,
            'file_references_unchanged' => true,
            'files' => $entries,
        ], JSON_PRETTY_PRINT
            | JSON_UNESCAPED_SLASHES
            | JSON_THROW_ON_ERROR);

        if (!$zip->addFromString('manifest.json', $manifest)
            || !$zip->close()) {
            throw new RuntimeException(
                'Could not finish backup archive.'
            );
        }

        $zipOpen = false;
        $zip = new ZipArchive();

        if ($zip->open(
            $partialPath,
            ZipArchive::CHECKCONS
        ) !== true) {
            throw new RuntimeException(
                'Backup archive could not be reopened.'
            );
        }

        $zipOpen = true;

        if ($zip->numFiles !== count($entries) + 1
            || $zip->getFromName('manifest.json') !== $manifest) {
            throw new RuntimeException(
                'Backup manifest verification failed.'
            );
        }

        foreach ($entries as $entry) {
            $stream = $zip->getStream($entry['name']);

            if (!is_resource($stream)) {
                throw new RuntimeException(
                    'A backup entry could not be read.'
                );
            }

            try {
                $hash = hash_init('sha256');
                $bytesRead = hash_update_stream($hash, $stream);
                $checksum = hash_final($hash);
            } finally {
                fclose($stream);
            }

            if ($bytesRead !== $entry['bytes']
                || !hash_equals($entry['sha256'], $checksum)) {
                throw new RuntimeException(
                    'Backup file verification failed.'
                );
            }

            if ($heartbeat !== null) {
                $heartbeat();
            }
        }

        if (!$zip->close()) {
            throw new RuntimeException(
                'Could not close verified archive.'
            );
        }

        $zipOpen = false;
        $archiveBytes = filesize($partialPath);
        $archiveChecksum = hash_file('sha256', $partialPath);

        if ($archiveBytes === false
            || $archiveBytes === 0
            || $archiveChecksum === false) {
            throw new RuntimeException(
                'Could not verify archive metadata.'
            );
        }

        if (file_exists($finalPath)
            || !rename($partialPath, $finalPath)) {
            throw new RuntimeException(
                'Could not publish verified backup.'
            );
        }

        return [
            'archive_name' => $archiveName,
            'archive_bytes' => $archiveBytes,
            'archive_sha256' => $archiveChecksum,
        ];
    } finally {
        if ($zipOpen && $zip instanceof ZipArchive) {
            try {
                $zip->close();
            } catch (Throwable $error) {
                error_log(
                    '[PAEZ Hub backup] Archive cleanup failed.'
                );
            }
        }

        foreach ([
            $partialPath,
            $work . '/database.sql',
        ] as $temporary) {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        @rmdir($work);
    }
}