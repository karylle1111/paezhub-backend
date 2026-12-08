<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/finalize_due_assessments.php';
require_once __DIR__ . '/service_heartbeat.php';

foreach (array_slice($argv, 1) as $argument) {
    if ($argument !== '--once') {
        fwrite(
            STDERR,
            "Usage: php assessment_deadline_worker.php [--once]" . PHP_EOL
        );
        exit(1);
    }
}

$once = in_array('--once', $argv, true);
$timezone = new DateTimeZone('Asia/Manila');
$instanceId = bin2hex(random_bytes(16));
$runMode = $once ? 'once' : 'continuous';
$lastStats = [];

set_time_limit(0);

echo "PAEZ Hub deadline worker started." . PHP_EOL;
echo $once
    ? "Processing one batch." . PHP_EOL
    : "Checking every 5 seconds. Press Ctrl+C to stop." . PHP_EOL;

do {
    $exitCode = 0;
    $db = null;

    try {
        $db = connectDatabase();

        recordServiceHeartbeat(
            $db,
            'assessment_deadline_worker',
            $instanceId,
            $runMode,
            'running',
            $lastStats
        );

        $stats = finalizeDueAssessmentAttempts($db);
        $lastStats = $stats;

        $workerState = !empty($stats['errors'])
            ? 'error'
            : (
                !empty($stats['busy'])
                    ? 'busy'
                    : ($once ? 'finished' : 'idle')
            );

        recordServiceHeartbeat(
            $db,
            'assessment_deadline_worker',
            $instanceId,
            $runMode,
            $workerState,
            $stats
        );
        $time = (new DateTimeImmutable('now', $timezone))
            ->format('Y-m-d H:i:s');

        if ($once || $stats['checked'] > 0 || $stats['busy']) {
            echo '[' . $time . ' PHT] ' .
                'Checked: ' . $stats['checked'] .
                ', submitted: ' . $stats['submitted'] .
                ', skipped: ' . $stats['skipped'] .
                ($stats['busy'] ? ', another worker is active' : '') .
                PHP_EOL;
        }

        foreach ($stats['errors'] as $error) {
            $exitCode = 1;

            fwrite(
                STDERR,
                'Attempt ' . $error['attempt_id'] . ': ' .
                $error['message'] . PHP_EOL
            );
        }

        $db = null;
    } catch (Throwable $error) {
        $exitCode = 1;
                if ($db instanceof PDO) {
            recordServiceHeartbeat(
                $db,
                'assessment_deadline_worker',
                $instanceId,
                $runMode,
                'error',
                ['errors' => [[]]]
            );
        }
        fwrite(STDERR, 'Worker error: ' . $error->getMessage() . PHP_EOL);
    }

    if ($once) {
        exit($exitCode);
    }

    sleep(5);
} while (true);