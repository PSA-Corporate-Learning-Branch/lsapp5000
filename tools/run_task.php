<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Run a single scheduled task by key and record the result.
 *
 * Used by the admin UI "Run Now" button to execute a task in the
 * background while still capturing exit code, duration, and output
 * back to the scheduled_tasks table.
 *
 * Usage:
 *   php tools/run_task.php email_queue
 *   php tools/run_task.php github_docs_sync
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/scheduler.php';

$taskKey = $argv[1] ?? '';
if (!$taskKey) {
    echo "Usage: php tools/run_task.php <task_key>\n";
    exit(1);
}

$db = new PDO('sqlite:' . DATABASE_PATH);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA journal_mode = WAL');
$db->exec('PRAGMA busy_timeout = 5000');

$db->sqliteCreateFunction('audit_actor', fn () => 'run_task', 0);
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

$stmt = $db->prepare("SELECT * FROM scheduled_tasks WHERE key = ?");
$stmt->execute([$taskKey]);
$task = $stmt->fetch();
$taskDefinition = scheduledTaskDefinition($taskKey);

if (!$task) {
    echo "Task not found: $taskKey\n";
    exit(1);
}

if ($taskDefinition === null) {
    echo "Task is not in the trusted registry: $taskKey\n";
    exit(1);
}

$projectRoot = dirname(__DIR__) . '/';
$schedule = $task['schedule'];
$now = new DateTimeImmutable();

// Take the same per-task lock run_scheduler.php takes. Without it, "Run Now"
// during a scheduler tick starts a second copy of the task against the same
// rows — for email_queue that means sending the pending batch twice, since the
// queue leaves rows 'pending' for the duration of the CHES call.
$taskLock = acquireScheduledTaskLock(STORAGE_DIR . 'scheduler/locks/', $taskKey);
if ($taskLock === false) {
    echo "Already running: {$task['label']}. Skipped.\n";
    exit(0);
}

// Close DB before running subprocess to avoid "database is locked"
$db = null;

echo "Running: {$task['label']} (" . scheduledTaskCommandDisplay($taskDefinition) . ")\n";

$startTime = microtime(true);

$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];

$process = proc_open($taskDefinition['command'], $descriptors, $pipes, $projectRoot, null, ['bypass_shell' => true]);
if (!is_resource($process)) {
    echo "Failed to start process.\n";
    releaseScheduledTaskLock($taskLock);
    exit(1);
}

fclose($pipes[0]);
$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);

$exitCode = proc_close($process);
$duration = round(microtime(true) - $startTime, 2);

$output = trim($stdout . ($stderr ? "\n--- STDERR ---\n" . $stderr : ''));
$lastOutput = mb_strlen($output) > 4096 ? '...' . mb_substr($output, -4093) : $output;

// Append to per-task log file
$logFile = STORAGE_DIR . 'sync/logs/' . $task['key'] . '.log';
if ($output) {
    file_put_contents($logFile, "--- " . $now->format('Y-m-d H:i:s') . " (manual) ---\n" . $output . "\n\n", FILE_APPEND);
}

// Reopen DB to record results
$db = new PDO('sqlite:' . DATABASE_PATH);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA journal_mode = WAL');
$db->exec('PRAGMA busy_timeout = 5000');
$db->sqliteCreateFunction('audit_actor', fn () => 'run_task', 0);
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

// Update task record
$nextRun = nextRunTime($schedule, $now);
$db->prepare("UPDATE scheduled_tasks SET last_run_at = ?, last_duration_seconds = ?, last_exit_code = ?, last_output = ?, next_run_at = ? WHERE key = ?")
    ->execute([$now->format('Y-m-d H:i:s'), $duration, $exitCode, $lastOutput, $nextRun->format('Y-m-d H:i:s'), $taskKey]);

releaseScheduledTaskLock($taskLock);

echo "Complete: exit=$exitCode ({$duration}s)\n";
exit($exitCode);
