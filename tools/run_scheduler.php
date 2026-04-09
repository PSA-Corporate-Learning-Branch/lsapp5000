<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Unified Task Scheduler
 *
 * Single cron entry point that manages all scheduled tasks. Replaces
 * individual crontab entries with a database-driven schedule.
 *
 * Usage:
 *   php tools/run_scheduler.php              # Normal run
 *   php tools/run_scheduler.php --dry-run    # Show what would run without executing
 *
 * Cron (every minute):
 *   * * * * * cd /path/to/lsapp5000 && php tools/run_scheduler.php >> storage/sync/logs/scheduler.log 2>&1
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/scheduler.php';

$dryRun = in_array('--dry-run', $argv ?? []);
$projectRoot = dirname(__DIR__) . '/';
$lockDir = STORAGE_DIR . 'scheduler/locks/';
$now = new DateTimeImmutable();

echo "Scheduler run — " . $now->format('Y-m-d H:i:s') . ($dryRun ? ' [DRY RUN]' : '') . "\n";

// Ensure lock directory exists
if (!is_dir($lockDir) && !mkdir($lockDir, 0777, true) && !is_dir($lockDir)) {
    echo "ERROR: Cannot create lock directory: $lockDir\n";
    exit(1);
}

// Global scheduler lock — prevent overlapping runs
$globalLockFile = $lockDir . 'scheduler.lock';
$globalLock = fopen($globalLockFile, 'c');
if (!$globalLock || !flock($globalLock, LOCK_EX | LOCK_NB)) {
    echo "Scheduler already running, skipping.\n";
    exit(0);
}

// Open database
$db = new PDO('sqlite:' . DATABASE_PATH);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA journal_mode = WAL');
$db->exec('PRAGMA busy_timeout = 5000');

// Register audit functions for triggers
$db->sqliteCreateFunction('audit_actor', fn () => 'scheduler', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    if ($oldJson === null || $newJson === null) {
        return null;
    }
    $old = json_decode($oldJson, true) ?? [];
    $new = json_decode($newJson, true) ?? [];
    $diff = [];
    foreach ($old as $key => $val) {
        $newVal = $new[$key] ?? null;
        if ((string)($val ?? '') !== (string)($newVal ?? '')) {
            $diff[$key] = ['old' => $val, 'new' => $newVal];
        }
    }
    foreach ($new as $key => $val) {
        if (!array_key_exists($key, $old)) {
            $diff[$key] = ['old' => null, 'new' => $val];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

// Determine current platform
$currentPlatform = PHP_OS_FAMILY === 'Windows' ? 'windows' : 'linux';

syncScheduledTaskDefinitions($db);

// Load enabled tasks for this platform
$stmt = $db->prepare("
    SELECT * FROM scheduled_tasks
    WHERE enabled = 1 AND (platform = 'any' OR platform = :platform)
    ORDER BY sort_order
");
$stmt->execute([':platform' => $currentPlatform]);
$tasks = $stmt->fetchAll();

$ran = 0;
$skipped = 0;

foreach ($tasks as $task) {
    if (!isDue($task['schedule'], $now)) {
        continue;
    }

    $key = $task['key'];
    $taskDefinition = scheduledTaskDefinition($key);

    if ($taskDefinition === null) {
        echo "  SKIP (untrusted task key): {$key}\n";
        $skipped++;
        continue;
    }

    if ($dryRun) {
        echo "  WOULD RUN: {$task['label']} (" . scheduledTaskCommandDisplay($taskDefinition) . ")\n";
        $ran++;
        continue;
    }

    // Per-task lock — prevent concurrent execution of the same task
    $taskLockFile = $lockDir . $key . '.lock';
    $taskLock = fopen($taskLockFile, 'c');
    if (!$taskLock || !flock($taskLock, LOCK_EX | LOCK_NB)) {
        echo "  SKIP (locked): {$task['label']}\n";
        $skipped++;
        continue;
    }

    echo "  RUN: {$task['label']}... ";

    $startTime = microtime(true);

    // Execute as subprocess, capture output
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $process = proc_open($taskDefinition['command'], $descriptors, $pipes, $projectRoot, null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        echo "FAILED (could not start process)\n";
        flock($taskLock, LOCK_UN);
        fclose($taskLock);
        continue;
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exitCode = proc_close($process);
    $duration = round(microtime(true) - $startTime, 2);

    // Combine output, keep tail 4KB for storage
    $output = trim($stdout . ($stderr ? "\n--- STDERR ---\n" . $stderr : ''));
    $lastOutput = mb_strlen($output) > 4096 ? '...' . mb_substr($output, -4093) : $output;

    // Append to per-task log file
    $logFile = STORAGE_DIR . 'sync/logs/' . $key . '.log';
    if ($output) {
        file_put_contents($logFile, "--- " . $now->format('Y-m-d H:i:s') . " ---\n" . $output . "\n\n", FILE_APPEND);
    }

    // Update task record
    $nextRun = nextRunTime($task['schedule'], $now);
    $updateStmt = $db->prepare("
        UPDATE scheduled_tasks SET
            last_run_at = :last_run_at,
            last_duration_seconds = :duration,
            last_exit_code = :exit_code,
            last_output = :last_output,
            next_run_at = :next_run_at
        WHERE key = :key
    ");
    $updateStmt->execute([
        ':last_run_at' => $now->format('Y-m-d H:i:s'),
        ':duration' => $duration,
        ':exit_code' => $exitCode,
        ':last_output' => $lastOutput,
        ':next_run_at' => $nextRun->format('Y-m-d H:i:s'),
        ':key' => $key,
    ]);

    echo "exit=$exitCode ({$duration}s)\n";
    $ran++;

    // Release task lock
    flock($taskLock, LOCK_UN);
    fclose($taskLock);
}

if ($dryRun) {
    echo "Dry run complete: $ran task(s) would run.\n";
} else {
    echo "Complete: $ran ran, $skipped skipped.\n";
}

// Release global lock
flock($globalLock, LOCK_UN);
fclose($globalLock);
