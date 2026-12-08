<?php

function paezBackupConfig(): array
{
    $parentDirectory = dirname(__DIR__);

    $configuredDump = getenv('PAEZ_MYSQLDUMP_PATH');

    $dumpExecutable = (
        is_string($configuredDump) &&
        trim($configuredDump) !== ''
    )
        ? trim($configuredDump)
        : (
            PHP_OS_FAMILY === 'Windows'
                ? 'C:/Program Files/MySQL/MySQL Server 8.4/bin/mysqldump.exe'
                : '/usr/bin/mysqldump'
        );

    return [
        'environment' => getenv('PAEZ_ENVIRONMENT') === 'Cloud'
            ? 'Cloud'
            : 'Local Hub',

        'backup_directory' =>
            $parentDirectory . '/paezhub_backup_storage',

        'module_directory' =>
            $parentDirectory . '/paezhub_module_storage',

        'exemption_directory' =>
            $parentDirectory . '/paezhub_exemption_storage',

        'mysqldump_executable' => $dumpExecutable,

        'format_version' => 1,
    ];
}