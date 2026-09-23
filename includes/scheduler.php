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
            'command' => [PHP_CLI, $projectRoot . 'tools/process_email_queue.php', '--batch=30'],
            'schedule' => '* * * * *',
            'platform' => 'any',
            'sort_order' => 1,
        ],
        'newsletter_email_queue' => [
            'label' => 'Process Newsletter Email Queue',
            'command' => [PHP_CLI, $projectRoot . 'newsletters/process_email_queue.php'],
            'schedule' => '* * * * *',
            'platform' => 'any',
            'sort_order' => 2,
        ],
        'scheduled_campaigns' => [
            'label' => 'Process Scheduled Campaigns',
            'command' => [PHP_CLI, $projectRoot . 'tools/process-scheduled-campaigns.php'],
            'schedule' => '*/15 * * * *',
            'platform' => 'any',
            'sort_order' => 3,
        ],
        'subscriber_audit' => [
            'label' => 'Newsletter Subscriber Audit',
            'command' => [PHP_CLI, $projectRoot . 'tools/newsletter-subscriber-audit.php'],
            'schedule' => '0 * * * *',
            'platform' => 'any',
            'sort_order' => 4,
        ],
        'people_audit' => [
            'label' => 'People Audit',
            'command' => [PHP_CLI, $projectRoot . 'tools/people-audit.php'],
            'schedule' => '0 6 * * *',
            'platform' => 'any',
            'sort_order' => 5,
        ],
        'github_docs_sync' => [
            'label' => 'GitHub Docs Sync',
            'command' => [PHP_CLI, $projectRoot . 'tools/github-docs-sync.php'],
            'schedule' => '0 */6 * * *',
            'platform' => 'any',
            'sort_order' => 6,
        ],
        'unassigned_reminder' => [
            'label' => 'Unassigned Changes Reminder',
            'command' => [PHP_CLI, $projectRoot . 'tools/unassigned-changes-reminder.php'],
            'schedule' => '0 9 * * 1',
            'platform' => 'any',
            'sort_order' => 7,
        ],
        'content_folder_scan' => [
            'label' => 'Content Folder Scan',
            // Fires every 5 min and resumes across invocations so the daily
            // pass finishes promptly; a fresh full pass is gated to once per day
            // (default 02:00) inside the scanner, and the between-pass firings
            // are cheap no-ops.
            'command' => [PHP_CLI, $projectRoot . 'tools/content-folder-scan.php'],
            'schedule' => '*/5 * * * *',
            'platform' => 'windows',
            'sort_order' => 8,
        ],
        'content_inventory_trash' => [
            'label' => 'Content Inventory Trash Mover',
            'command' => [PHP_CLI, $projectRoot . 'tools/content-inventory-trash.php'],
            'schedule' => '0 3 * * *',
            'platform' => 'windows',
            'sort_order' => 9,
        ],
        'content_inventory_purge' => [
            'label' => 'Content Inventory Purge',
            'command' => [PHP_CLI, $projectRoot . 'tools/content-inventory-purge.php', '--days=30'],
            'schedule' => '0 4 * * 0',
            'platform' => 'windows',
            'sort_order' => 10,
        ],
        'sqlite_backup' => [
            'label' => 'SQLite Backup',
            'command' => [PHP_CLI, $projectRoot . 'tools/sqlite-backup.php'],
            'schedule' => '15 1 * * *',
            'platform' => 'any',
            'sort_order' => 11,
        ],
        'sqlite_backup_health' => [
            'label' => 'SQLite Backup Health Monitor',
            'command' => [PHP_CLI, $projectRoot . 'tools/sqlite-backup-health.php'],
            'schedule' => '0 20 * * *',
            'platform' => 'any',
            'sort_order' => 12,
        ],
        'leave_digest' => [
            'label' => 'Weekly Leave Digest',
            'command' => [PHP_CLI, $projectRoot . 'tools/send_leave_digest.php'],
            'schedule' => '0 7 * * 1',
            'platform' => 'any',
            'sort_order' => 13,
        ],
        'daily_notification_digest' => [
            'label' => 'Daily Notification Digest',
            'command' => [PHP_CLI, $projectRoot . 'tools/process_daily_notification_digests.php'],
            'schedule' => '* * * * *',
            'platform' => 'any',
            'sort_order' => 14,
        ],
        'page_feedback_push' => [
            'label' => 'Page Feedback Push',
            'command' => [PHP_CLI, $projectRoot . 'tools/page-feedback-push.php'],
            'schedule' => '*/5 * * * *',
            'platform' => 'any',
            'sort_order' => 15,
        ],
        'page_feedback_pull' => [
            'label' => 'Page Feedback Pull',
            'command' => [PHP_CLI, $projectRoot . 'tools/page-feedback-pull.php'],
            'schedule' => '*/15 * * * *',
            'platform' => 'any',
            'sort_order' => 16,
        ],
        'page_feedback_repair' => [
            'label' => 'Page Feedback Repair',
            'command' => [PHP_CLI, $projectRoot . 'tools/page-feedback-repair.php'],
            'schedule' => '0 */2 * * *',
            'platform' => 'any',
            'sort_order' => 17,
        ],
        'page_feedback_auto_close' => [
            'label' => 'Page Feedback Auto-Close',
            'command' => [PHP_CLI, $projectRoot . 'tools/page-feedback-auto-close.php'],
            'schedule' => '* * * * *',
            'platform' => 'any',
            'sort_order' => 18,
        ],
        'open_access_publish' => [
            'label' => 'Open Access Publisher',
            'command' => [PHP_CLI, $projectRoot . 'tools/publish_open_access.php'],
            'schedule' => '*/30 * * * *',
            'platform' => 'any',
            'sort_order' => 19,
        ],
        'course_repo_conversion' => [
            'label' => 'Course Repo Conversion',
            'command' => [PHP_CLI, $projectRoot . 'tools/process_course_repo_conversions.php'],
            'schedule' => '* * * * *',
            'platform' => 'any',
            'sort_order' => 20,
        ],
        'ical_publish' => [
            'label' => 'Calendar Feed Publisher',
            'command' => [PHP_CLI, $projectRoot . 'tools/publish_ical_feeds.php'],
            'schedule' => '*/5 * * * *',
            'platform' => 'any',
            'sort_order' => 21,
        ],
        'content_index' => [
            'label' => 'Content Index',
            // Fires every 10 min and processes a budgeted slice of the content
            // index worklist (all configured sources); between-backlog firings
            // are cheap no-ops. Indexing a source is gated inside the engine
            // on a completed scan run for that source.
            'command' => [PHP_CLI, $projectRoot . 'tools/content-index.php'],
            'schedule' => '*/10 * * * *',
            'platform' => 'windows',
            'sort_order' => 22,
        ],
        'repo_index' => [
            'label' => 'GitHub Repo Index',
            // Enumerates the org daily (gated inside the engine) and indexes
            // repos whose pushed_at moved, a budgeted batch per firing.
            // No-ops quickly when GitHub is not configured or nothing pushed.
            'command' => [PHP_CLI, $projectRoot . 'tools/repo-index.php'],
            'schedule' => '*/15 * * * *',
            'platform' => 'any',
            'sort_order' => 23,
        ],
        'analytics_ingest' => [
            'label' => 'Analytics Log Ingest',
            // Tails each configured IIS site's access logs into analytics.db
            // (#424): a budgeted, resumable slice per firing, so dashboards lag
            // the logs by minutes. No-ops quickly when no source is configured.
            'command' => [PHP_CLI, $projectRoot . 'tools/analytics-ingest.php'],
            'schedule' => '*/5 * * * *',
            'platform' => 'any',
            'sort_order' => 24,
        ],
        'analytics_resolve_visitors' => [
            'label' => 'Analytics Visitor Resolver',
            // Resolves pending IDIRs to ministry/division/branch via the
            // demographic API (rate-limited, budgeted) and deletes the IDIR.
            // Exits immediately when nothing is pending.
            'command' => [PHP_CLI, $projectRoot . 'tools/analytics-resolve-visitors.php'],
            'schedule' => '* * * * *',
            'platform' => 'any',
            'sort_order' => 25,
        ],
        'analytics_maintenance' => [
            'label' => 'Analytics Maintenance',
            // Nightly: retention prune, period rollups, de-identification of
            // hits older than the horizon (only once their month is rolled up).
            'command' => [PHP_CLI, $projectRoot . 'tools/analytics-maintenance.php'],
            'schedule' => '30 3 * * *',
            'platform' => 'any',
            'sort_order' => 26,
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
        if ($index === 0 && $part === PHP_CLI) {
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
    $command = escapeshellarg(PHP_CLI) . ' ' . escapeshellarg($runTaskScript) . ' ' . escapeshellarg($taskKey);

    if (PHP_OS_FAMILY === 'Windows') {
        $bgCommand = "start /B $command > NUL 2>&1";
    } else {
        $bgCommand = "$command > /dev/null 2>&1 &";
    }

    exec($bgCommand);
}

/**
 * Take the exclusive per-task lock, or return false if another process holds it.
 *
 * This is the only thing preventing two copies of the same task from running at
 * once — the scheduler tick and the admin "Run Now" button both reach the same
 * task, and neither coordinates with the other except through this lock. Callers
 * MUST hold the returned handle for the whole lifetime of the task and release
 * it afterwards; the OS drops it if the process dies, so it cannot go stale.
 *
 * @return resource|false Lock handle to hold, or false if the task is running.
 */
function acquireScheduledTaskLock(string $lockDir, string $key)
{
    if (!is_dir($lockDir) && !mkdir($lockDir, 0777, true) && !is_dir($lockDir)) {
        return false;
    }

    $handle = fopen(rtrim($lockDir, '/\\') . DIRECTORY_SEPARATOR . $key . '.lock', 'c');
    if (!$handle) {
        return false;
    }

    if (!flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return false;
    }

    return $handle;
}

/**
 * Release a lock taken by acquireScheduledTaskLock().
 *
 * @param resource $handle
 */
function releaseScheduledTaskLock($handle): void
{
    flock($handle, LOCK_UN);
    fclose($handle);
}

/**
 * Check if a 5-field cron expression is due at a given time.
 *
 * Supports: * (any), N (exact), * /N (step), N-M (range), N-M/S (stepped
 * range), and comma-separated lists of any of those.
 * Fields: minute hour day-of-month month day-of-week (0=Sunday)
 *
 * The grammar accepted here and the grammar accepted by validateCronSchedule()
 * must stay identical — see cronPartSyntaxValid(). If the validator admits
 * something this cannot read, the schedule is saved, described to the admin in
 * the UI, and then silently fires on the wrong days.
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
 *
 * A field is a comma-separated list of parts; the field matches if any part
 * does. Kept in lockstep with cronPartSyntaxValid().
 */
function fieldMatches(string $field, int $value): bool
{
    if ($field === '*') {
        return true;
    }

    foreach (explode(',', $field) as $part) {
        if (cronPartMatches(trim($part), $value)) {
            return true;
        }
    }

    return false;
}

/**
 * Match one comma-free cron part: *, N, * /S, N-M, or N-M/S.
 */
function cronPartMatches(string $part, int $value): bool
{
    $step = 1;
    if (str_contains($part, '/')) {
        [$part, $stepRaw] = explode('/', $part, 2);
        $step = (int)$stepRaw;
        if ($step < 1) {
            return false;
        }
    }

    if ($part === '*') {
        return ($value % $step) === 0;
    }

    if (str_contains($part, '-')) {
        [$lo, $hi] = explode('-', $part, 2);
        $lo = (int)$lo;
        $hi = (int)$hi;
        if ($lo > $hi) {
            return false;
        }
        return $value >= $lo && $value <= $hi && (($value - $lo) % $step) === 0;
    }

    // A bare number carries no step — 'N/S' is rejected by the validator
    // rather than guessed at, since its meaning depends on the field's max.
    return (int)$part === $value;
}

/**
 * Is one comma-free cron part syntax the matcher can actually read?
 *
 * This is the contract between validateCronSchedule() and fieldMatches().
 * Anything returning false here must be rejected at save time.
 */
function cronPartSyntaxValid(string $part): bool
{
    if ($part === '') {
        return false;
    }

    $hasStep = false;
    if (str_contains($part, '/')) {
        [$part, $stepRaw] = explode('/', $part, 2);
        if (!ctype_digit($stepRaw) || (int)$stepRaw < 1) {
            return false;
        }
        $hasStep = true;
    }

    if ($part === '*') {
        return true;
    }

    if (str_contains($part, '-')) {
        [$lo, $hi] = explode('-', $part, 2);
        if (!ctype_digit($lo) || !ctype_digit($hi)) {
            return false;
        }
        return (int)$lo <= (int)$hi;
    }

    // Bare number: valid alone, but 'N/S' has no meaning the matcher can read.
    return ctype_digit($part) && !$hasStep;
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
 * Compute the next N times a cron schedule will fire after the given time.
 *
 * @return list<\DateTimeImmutable>
 */
function nextRunTimes(string $schedule, \DateTimeImmutable $after, int $count = 5): array
{
    $times = [];
    $cursor = $after;
    for ($i = 0; $i < $count; $i++) {
        $next = nextRunTime($schedule, $cursor);
        // Guard against the +1 day fallback returning a non-matching time
        // by stopping if we don't make forward progress.
        if (!empty($times) && $next <= end($times)) {
            break;
        }
        $times[] = $next;
        $cursor = $next;
    }
    return $times;
}

/**
 * Render a cron expression as a human-readable description.
 *
 * Covers common shapes (every N minutes/hours, hourly at :MM, daily at HH:MM,
 * weekday at HH:MM, weekdays-only at HH:MM, day-of-month at HH:MM). Falls
 * back to the raw expression for patterns it doesn't recognize.
 */
function describeCronSchedule(string $schedule): string
{
    $fields = preg_split('/\s+/', trim($schedule));
    if (count($fields) !== 5) {
        return $schedule;
    }
    [$min, $hour, $dom, $month, $dow] = $fields;

    $weekdayNames = [
        0 => 'Sundays', 1 => 'Mondays', 2 => 'Tuesdays', 3 => 'Wednesdays',
        4 => 'Thursdays', 5 => 'Fridays', 6 => 'Saturdays',
    ];

    $isStar = fn(string $f): bool => $f === '*';
    $isNum  = fn(string $f): bool => ctype_digit($f);
    $stepOf = function (string $f): ?int {
        return preg_match('/^\*\/(\d+)$/', $f, $m) ? (int)$m[1] : null;
    };

    // Everything-but-time wildcards: monthly/weekly fields all '*'
    $unrestricted = $isStar($dom) && $isStar($month) && $isStar($dow);

    if ($unrestricted) {
        if ($isStar($min) && $isStar($hour)) {
            return 'Every minute';
        }
        if (($step = $stepOf($min)) !== null && $isStar($hour)) {
            return $step === 1 ? 'Every minute' : "Every {$step} minutes";
        }
        if ($min === '0' && $isStar($hour)) {
            return 'Hourly, on the hour';
        }
        if ($isNum($min) && $isStar($hour)) {
            return 'Hourly at :' . str_pad($min, 2, '0', STR_PAD_LEFT);
        }
        if ($min === '0' && ($step = $stepOf($hour)) !== null) {
            return $step === 1 ? 'Hourly, on the hour' : "Every {$step} hours";
        }
        if ($isNum($min) && $isNum($hour)) {
            return sprintf('Daily at %02d:%02d', (int)$hour, (int)$min);
        }
    }

    // Restricted by day-of-week only
    if ($isStar($dom) && $isStar($month) && !$isStar($dow)) {
        if ($isNum($min) && $isNum($hour)) {
            $time = sprintf('%02d:%02d', (int)$hour, (int)$min);
            if ($dow === '1-5') {
                return "Weekdays at {$time}";
            }
            if ($dow === '0,6' || $dow === '6,0') {
                return "Weekends at {$time}";
            }
            if ($isNum($dow) && isset($weekdayNames[(int)$dow])) {
                return $weekdayNames[(int)$dow] . " at {$time}";
            }
        }
    }

    // Restricted by day-of-month
    if (!$isStar($dom) && $isStar($month) && $isStar($dow)) {
        if ($isNum($min) && $isNum($hour) && $isNum($dom)) {
            return sprintf('Day %d of each month at %02d:%02d', (int)$dom, (int)$hour, (int)$min);
        }
    }

    return $schedule;
}

/**
 * Common cron-expression presets surfaced in the scheduler editor.
 *
 * Order matters — presets render in the listed order, grouped by frequency.
 *
 * @return array<string, string> Map of cron expression → human label.
 */
function cronPresets(): array
{
    return [
        '* * * * *'     => 'Every minute',
        '*/5 * * * *'   => 'Every 5 minutes',
        '*/15 * * * *'  => 'Every 15 minutes',
        '*/30 * * * *'  => 'Every 30 minutes',
        '0 * * * *'     => 'Hourly',
        '0 */2 * * *'   => 'Every 2 hours',
        '0 */6 * * *'   => 'Every 6 hours',
        '0 2 * * *'     => 'Daily at 02:00',
        '0 6 * * *'     => 'Daily at 06:00',
        '0 9 * * 1'     => 'Mondays at 09:00',
        '0 17 * * 5'    => 'Fridays at 17:00',
        '0 4 * * 0'     => 'Sundays at 04:00',
    ];
}

/**
 * Validate a cron schedule expression. Returns an error message or null if valid.
 *
 * Hard errors only — high-frequency schedules (e.g. every minute) are valid
 * and supported, but get a non-blocking warning via warnCronSchedule().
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

    // Reject anything fieldMatches() cannot read. A character-class check alone
    // used to admit '9/2' and '5-1', which were then silently misread.
    $names = ['minute', 'hour', 'day-of-month', 'month', 'day-of-week'];
    foreach ($fields as $i => $field) {
        foreach (explode(',', $field) as $part) {
            if (!cronPartSyntaxValid(trim($part))) {
                return sprintf('Invalid %s field: "%s".', $names[$i], $field);
            }
        }
    }

    return null;
}

/**
 * Non-blocking warning for a cron expression — e.g. "fires very frequently".
 * Returns null when there's nothing to flag.
 */
function warnCronSchedule(string $schedule): ?string
{
    $runsPerDay = cronRunsPerDay($schedule);
    if ($runsPerDay > 300) {
        return "Fires roughly every minute ({$runsPerDay}x/day). Make sure this is intentional.";
    }
    return null;
}
