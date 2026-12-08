<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/backup_config.php';

$config = paezBackupConfig();
$failed = false;

$report = function (string $name, bool $passed) use (&$failed): void {
    echo ($passed ? '[PASS] ' : '[FAIL] ') . $name . PHP_EOL;

    if (!$passed) {
        $failed = true;
    }
};

$report('ZIP extension', class_exists('ZipArchive'));
$report('Process execution available', is_callable('proc_open'));

$dumpPath = $config['mysqldump_executable'];

$report(
    'MySQL dump executable exists',
    is_file($dumpPath) && is_executable($dumpPath)
);

foreach ([
    'Module storage' => $config['module_directory'],
    'Exemption storage' => $config['exemption_directory'],
] as $label => $path) {
    $report($label . ' readable', is_dir($path) && is_readable($path));
}

$backupDirectory = $config['backup_directory'];

if (is_link($backupDirectory)) {
    $report('Backup directory must not be a symbolic link', false);
    exit(1);
}

if (!is_dir($backupDirectory)) {
    $created = @mkdir($backupDirectory, 0700);

    if (!$created && !is_dir($backupDirectory)) {
        $report('Create backup directory', false);
        exit(1);
    }
}

$report(
    'Backup directory writable',
    is_writable($backupDirectory)
);

$probePath = null;
$zip = null;

try {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('ZIP extension is missing.');
    }

    $probePath = $backupDirectory
        . '/check-' . bin2hex(random_bytes(16)) . '.zip';

    $zip = new ZipArchive();

    if ($zip->open($probePath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Cannot create test archive.');
    }

    if (!$zip->addFromString('check.txt', 'PAEZ Hub backup check')) {
        throw new RuntimeException('Cannot write test archive.');
    }

    if (!$zip->close()) {
        throw new RuntimeException('Cannot finish test archive.');
    }

    $zip = null;
    $zip = new ZipArchive();

    if ($zip->open($probePath, ZipArchive::CHECKCONS) !== true) {
        throw new RuntimeException('Cannot reopen test archive.');
    }

    if ($zip->getFromName('check.txt') !== 'PAEZ Hub backup check') {
        throw new RuntimeException('Test archive contents do not match.');
    }

    $report('ZIP creation and read-back', true);
} catch (Throwable $error) {
    $report('ZIP creation and read-back', false);
    echo $error->getMessage() . PHP_EOL;
} finally {
    if ($zip instanceof ZipArchive && $zip->numFiles >= 0) {
        $zip->close();
    }

    if ($probePath !== null && is_file($probePath)) {
        $report('Remove temporary test archive', @unlink($probePath));
    }
}

echo PHP_EOL;
echo $failed
    ? 'Backup prerequisite checks failed.' . PHP_EOL
    : 'Backup prerequisite checks passed.' . PHP_EOL;

exit($failed ? 1 : 0);