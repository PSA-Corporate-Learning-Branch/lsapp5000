<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Development Scheduler Loop
 *
 * Runs the task scheduler every 60 seconds in the foreground.
 * Use this during local development instead of setting up cron.
 *
 * Usage:
 *   php tools/dev_scheduler.php
 *
 * Runs until interrupted (Ctrl+C). Start in a second terminal
 * alongside the PHP dev server:
 *
 *   Terminal 1: php -S localhost:8383 dev_router.php
 *   Terminal 2: php tools/dev_scheduler.php
 */

date_default_timezone_set('America/Vancouver');

echo "Development scheduler started — running every 60 seconds (Ctrl+C to stop)\n";
echo str_repeat('-', 60) . "\n";

while (true) {
    $output = [];
    $exitCode = 0;
    exec(PHP_BINARY . ' ' . __DIR__ . '/run_scheduler.php 2>&1', $output, $exitCode);

    foreach ($output as $line) {
        echo $line . "\n";
    }

    if ($exitCode !== 0) {
        echo "  [WARNING] Scheduler exited with code $exitCode\n";
    }

    echo str_repeat('-', 60) . "\n";
    sleep(60);
}
