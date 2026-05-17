<?php

/**
 * Scheduler — cron expression matching and next-run computation.
 *
 * Pure functions with no side effects. Used by tools/run_scheduler.php
 * and settings/scheduler.php.
 */

/**
 * Trusted scheduled task registry.
 *
 * Commands are defined in code, not the database, so the scheduler UI can
 * manage operational metadata without becoming a general-purpose command runner.
 *
 * @return array<string, array{label: string, command: list<string>, schedule: string, platform: string, sort_order: int}>
 */
function scheduledTaskRegistry(): array
{
    $projectRoot = defined('PROJECT_ROOT') ? PROJECT_ROOT : dirname(__DIR__) . DIRECTORY_SEPARATOR;

    return [
        'email_queue' => [
            'label' => 'Process Email Queue',
            'command' => [PHP_BINARY, $projectRoot . 'tools/process_email_queue.php', '--batch=30'],
            'schedule' => '* * * * *',
            'platform' => 'any',
            'sort_order' => 1,
        ],
        'newsletter_email_queue' => [
            'label' => 'Process Newsletter Email Queue',
            'command' => [PHP_BINARY, $projectRoot . 'newsletters/process_email_queue.php'],
            'schedule' => '* * * * *',
            'platform' => 'any',
            'sort_order' => 2,
        ],
        'scheduled_campaigns' => [
            'label' => 'Process Scheduled Campaigns',
            'command' => [PHP_BINARY, $projectRoot . 'tools/process-scheduled-campaigns.php'],
            'schedule' => '*/15 * * * *',
            'platform' => 'any',
            'sort_order' => 3,
        ],
        'subscriber_audit' => [
            'label' => 'Newsletter Subscriber Audit',
            'command' => [PHP_BINARY, $projectRoot . 'tools/newsletter-subscriber-audit.php'],
            'schedule' => '0 * * * *',
            'platform' => 'any',
            'sort_order' => 4,
        ],
        'people_audit' => [
            'label' => 'People Audit',
            'command' => [PHP_BINARY, $projectRoot . 'tools/people-audit.php'],
            'schedule' => '0 6 * * *',
            'platform' => 'any',
            'sort_order' => 5,
        ],
        'github_docs_sync' => [
            'label' => 'GitHub Docs Sync',
            'command' => [PHP_BINARY, $projectRoot . 'tools/github-docs-sync.php'],
            'schedule' => '0 */6 * * *',
            'platform' => 'any',
            'sort_order' => 6,
        ],
        'unassigned_reminder' => [
            'label' => 'Unassigned Changes Reminder',
            'command' => [PHP_BINARY, $projectRoot . 'tools/unassigned-changes-reminder.php'],
            'schedule' => '0 9 * * 1',
            'platform' => 'any',
            'sort_order' => 7,
        ],
        'content_folder_scan' => [
            'label' => 'Content Folder Scan',
            'command' => [PHP_BINARY, $projectRoot . 'tools/content-folder-scan.php'],
            'schedule' => '0 2 * * *',
            'platform' => 'windows',
            'sort_order' => 8,
        ],
        'content_inventory_trash' => [
            'label' => 'Content Inventory Trash Mover',
            'command' => [PHP_BINARY, $projectRoot . 'tools/content-inventory-trash.php'],
            'schedule' => '0 3 * * *',
            'platform' => 'windows',
            'sort_order' => 9,
        ],
        'content_inventory_purge' => [
            'label' => 'Content Inventory Purge',
            'command' => [PHP_BINARY, $projectRoot . 'tools/content-inventory-purge.php', '--days=30'],
            'schedule' => '0 4 * * 0',
            'platform' => 'windows',
            'sort_order' => 10,
        ],
        'sqlite_backup' => [
            'label' => 'SQLite Backup',
            'command' => [PHP_BINARY, $projectRoot . 'tools/sqlite-backup.php'],
            'schedule' => '15 1 * * *',
            'platform' => 'any',
            'sort_order' => 11,
        ],
        'sqlite_backup_health' => [
            'label' => 'SQLite Backup Health Monitor',
            'command' => [PHP_BINARY, $projectRoot . 'tools/sqlite-backup-health.php'],
            'schedule' => '0 20 * * *',
            'platform' => 'any',
            'sort_order' => 12,
        ],
        'leave_digest' => [
            'label' => 'Weekly Leave Digest',
            'command' => [PHP_BINARY, $projectRoot . 'tools/send_leave_digest.php'],
            'schedule' => '0 7 * * 1',
            'platform' => 'any',
            'sort_order' => 13,
        ],
        'daily_notification_digest' => [
            'label' => 'Daily Notification Digest',
            'command' => [PHP_BINARY, $projectRoot . 'tools/process_daily_notification_digests.php'],
            'schedule' => '* * * * *',
            'platform' => 'any',
            'sort_order' => 14,
        ],
        'page_feedback_push' => [
            'label' => 'Page Feedback Push',
            'command' => [PHP_BINARY, $projectRoot . 'tools/page-feedback-push.php'],
            'schedule' => '*/5 * * * *',
            'platform' => 'any',
            'sort_order' => 15,
        ],
        'page_feedback_pull' => [
            'label' => 'Page Feedback Pull',
            'command' => [PHP_BINARY, $projectRoot . 'tools/page-feedback-pull.php'],
            'schedule' => '*/15 * * * *',
            'platform' => 'any',
            'sort_order' => 16,
        ],
        'page_feedback_repair' => [
            'label' => 'Page Feedback Repair',
            'command' => [PHP_BINARY, $projectRoot . 'tools/page-feedback-repair.php'],
            'schedule' => '0 */2 * * *',
            'platform' => 'any',
            'sort_order' => 17,
        ],
        'page_feedback_auto_close' => [
            'label' => 'Page Feedback Auto-Close',
            'command' => [PHP_BINARY, $projectRoot . 'tools/page-feedback-auto-close.php'],
            'schedule' => '* * * * *',
            'platform' => 'any',
            'sort_order' => 18,
        ],
        'open_access_publish' => [
            'label' => 'Open Access Publisher',
            'command' => [PHP_BINARY, $projectRoot . 'tools/publish_open_access.php'],
            'schedule' => '*/30 * * * *',
            'platform' => 'any',
            'sort_order' => 19,
        ],
    ];
}

/**
 * Resolve a trusted scheduled task definition by key.
 *
 * @return array{label: string, command: list<string>, schedule: string, platform: string, sort_order: int}|null
 */
function scheduledTaskDefinition(string $key): ?array
{
    $registry = scheduledTaskRegistry();
    return $registry[$key] ?? null;
}

/**
 * Human-readable representation of a trusted scheduled task command.
 */
function scheduledTaskCommandDisplay(array $taskDefinition): string
{
    $parts = $taskDefinition['command'];
    $display = [];

    foreach ($parts as $index => $part) {
        if ($index === 0 && $part === PHP_BINARY) {
            $display[] = 'php';
            continue;
        }
        if (defined('PROJECT_ROOT') && str_starts_with($part, PROJECT_ROOT)) {
            $display[] = ltrim(substr($part, strlen(PROJECT_ROOT)), DIRECTORY_SEPARATOR);
            continue;
        }
        $display[] = $part;
    }

    return implode(' ', $display);
}

/**
 * Ensure the scheduled_tasks table contains the trusted task set.
 *
 * Inserts missing trusted tasks and refreshes code-owned metadata, while
 * preserving admin-managed fields like schedule, enabled state, and run history.
 */
function syncScheduledTaskDefinitions(\PDO $db): void
{
    $registry = scheduledTaskRegistry();

    $insert = $db->prepare("
        INSERT OR IGNORE INTO scheduled_tasks (key, label, command, schedule, platform, sort_order)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $update = $db->prepare("
        UPDATE scheduled_tasks
        SET label = ?, command = ?, platform = ?, sort_order = ?
        WHERE key = ?
    ");

    foreach ($registry as $key => $task) {
        $commandString = scheduledTaskCommandDisplay($task);
        $insert->execute([$key, $task['label'], $commandString, $task['schedule'], $task['platform'], $task['sort_order']]);
        $update->execute([$task['label'], $commandString, $task['platform'], $task['sort_order'], $key]);
    }
}

/**
 * Launch a trusted scheduled task in the background via tools/run_task.php.
 *
 * The task key must already have been resolved against the trusted registry.
 */
function launchTrustedScheduledTaskInBackground(string $taskKey): void
{
    $projectRoot = defined('PROJECT_ROOT') ? PROJECT_ROOT : dirname(__DIR__) . DIRECTORY_SEPARATOR;
    $runTaskScript = $projectRoot . 'tools' . DIRECTORY_SEPARATOR . 'run_task.php';
    $command = PHP_BINARY . ' ' . escapeshellarg($runTaskScript) . ' ' . escapeshellarg($taskKey);

    if (PHP_OS_FAMILY === 'Windows') {
        $bgCommand = "start /B $command > NUL 2>&1";
    } else {
        $bgCommand = "$command > /dev/null 2>&1 &";
    }

    exec($bgCommand);
}

/**
 * Check if a 5-field cron expression is due at a given time.
 *
 * Supports: * (any), N (exact), and * /N (step) syntax.
 * Fields: minute hour day-of-month month day-of-week (0=Sunday)
 */
function isDue(string $schedule, \DateTimeImmutable $now): bool
{
    $fields = preg_split('/\s+/', trim($schedule));
    if (count($fields) !== 5) {
        return false;
    }

    $checks = [
        (int)$now->format('i'), // minute 0-59
        (int)$now->format('G'), // hour 0-23
        (int)$now->format('j'), // day of month 1-31
        (int)$now->format('n'), // month 1-12
        (int)$now->format('w'), // day of week 0-6 (Sunday=0)
    ];

    for ($i = 0; $i < 5; $i++) {
        if (!fieldMatches($fields[$i], $checks[$i])) {
            return false;
        }
    }

    return true;
}

/**
 * Check if a single cron field matches a value.
 */
function fieldMatches(string $field, int $value): bool
{
    if ($field === '*') {
        return true;
    }

    // Step: */N
    if (str_starts_with($field, '*/')) {
        $step = (int)substr($field, 2);
        return $step > 0 && ($value % $step) === 0;
    }

    // Exact value
    return (int)$field === $value;
}

/**
 * Compute the next time a cron schedule will be due after the given time.
 *
 * Brute-force minute-by-minute scan. Adequate for admin UI display
 * since the worst case (yearly schedule) scans ~525,600 iterations
 * in under 100ms.
 */
function nextRunTime(string $schedule, \DateTimeImmutable $after): \DateTimeImmutable
{
    // Start from the next minute
    $candidate = $after->modify('+1 minute');
    // Zero out seconds
    $candidate = $candidate->setTime(
        (int)$candidate->format('G'),
        (int)$candidate->format('i'),
        0
    );

    // Scan up to 1 year ahead
    $limit = 366 * 24 * 60;
    for ($i = 0; $i < $limit; $i++) {
        if (isDue($schedule, $candidate)) {
            return $candidate;
        }
        $candidate = $candidate->modify('+1 minute');
    }

    // Fallback: shouldn't happen for valid schedules
    return $after->modify('+1 day');
}

/**
 * Count how many times a cron schedule fires in a 24-hour window.
 */
function cronRunsPerDay(string $schedule): int
{
    $start = new \DateTimeImmutable('2026-01-05 00:00:00'); // a Monday
    $end = $start->modify('+1 day');
    $candidate = $start;
    $count = 0;

    while ($candidate < $end) {
        if (isDue($schedule, $candidate)) {
            $count++;
        }
        $candidate = $candidate->modify('+1 minute');
    }

    return $count;
}

/**
 * Validate a cron schedule expression. Returns an error message or null if valid.
 */
function validateCronSchedule(string $schedule): ?string
{
    $fields = preg_split('/\s+/', trim($schedule));
    if (count($fields) !== 5) {
        return 'Cron expression must have exactly 5 fields.';
    }

    if (!preg_match('/^[0-9*\/,\- ]+$/', $schedule)) {
        return 'Cron expression contains invalid characters.';
    }

    $runsPerDay = cronRunsPerDay($schedule);
    if ($runsPerDay === 0) {
        return null; // weekly/monthly — fires less than daily, that's fine
    }
    if ($runsPerDay > 300) {
        return "This schedule fires ~{$runsPerDay}x/day (every minute). Verify this is intentional.";
    }

    return null;
}
