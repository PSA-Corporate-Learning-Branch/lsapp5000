<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use DateTimeImmutable;

class ScheduledTasksTest extends TestCase
{
    /** Opens the database by path (CLI tool or second connection), so needs a file (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('PHP_CLI')) {
            define('PHP_CLI', PHP_BINARY);
        }
        require_once __DIR__ . '/../../includes/scheduler.php';
    }

    // ── Schema tests ───────────────────────────────────────

    public function testScheduledTasksTableExists(): void
    {
        $tables = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='scheduled_tasks'")->fetchColumn();
        $this->assertSame('scheduled_tasks', $tables);
    }

    public function testScheduledTasksSeedsExpectedCount(): void
    {
        $count = (int)$this->db->query("SELECT COUNT(*) FROM scheduled_tasks")->fetchColumn();
        $this->assertSame(25, $count);
    }

    public function testScheduledTasksSeedKeys(): void
    {
        $keys = $this->db->query("SELECT key FROM scheduled_tasks ORDER BY sort_order")->fetchAll(\PDO::FETCH_COLUMN);
        $expected = [
            'email_queue',
            'newsletter_email_queue',
            'scheduled_campaigns',
            'subscriber_audit',
            'people_audit',
            'github_docs_sync',
            'unassigned_reminder',
            'content_folder_scan',
            'content_inventory_trash',
            'content_inventory_purge',
            'sqlite_backup',
            'sqlite_backup_health',
            'leave_digest',
            'daily_notification_digest',
            'page_feedback_push',
            'page_feedback_pull',
            'page_feedback_repair',
            'page_feedback_auto_close',
            'open_access_publish',
            'course_repo_conversion',
            'ical_publish',
            'content_index',
            'repo_index',
            'survey_course_sync',
            'ministry_sync',
        ];
        $this->assertSame($expected, $keys);
    }

    public function testScheduledTaskRegistryMatchesSeededKeys(): void
    {
        $registryKeys = array_keys(scheduledTaskRegistry());
        $dbKeys = $this->db->query("SELECT key FROM scheduled_tasks ORDER BY sort_order")->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertSame($dbKeys, $registryKeys);
    }

    public function testKnownTaskReturnsTrustedCommandArguments(): void
    {
        $task = scheduledTaskRegistry()['email_queue'];
        $projectRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;

        $this->assertSame('Process Email Queue', $task['label']);
        $this->assertSame([PHP_BINARY, $projectRoot . 'tools/process_email_queue.php', '--batch=30'], $task['command']);
    }

    public function testNewsletterQueueTaskReturnsTrustedCommandArguments(): void
    {
        $task = scheduledTaskRegistry()['newsletter_email_queue'];
        $projectRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;

        $this->assertSame('Process Newsletter Email Queue', $task['label']);
        $this->assertSame([PHP_BINARY, $projectRoot . 'newsletters/process_email_queue.php'], $task['command']);
    }

    public function testMinistrySyncRunsWeeklyOnAllPlatforms(): void
    {
        $task = scheduledTaskRegistry()['ministry_sync'];
        $projectRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;

        $this->assertSame([PHP_BINARY, $projectRoot . 'tools/ministry-sync.php'], $task['command']);
        $this->assertSame('0 5 * * 1', $task['schedule']);
        $this->assertSame('any', $task['platform']);
        $row = $this->db->query("SELECT schedule, enabled FROM scheduled_tasks WHERE key = 'ministry_sync'")->fetch();
        $this->assertSame($task['schedule'], $row['schedule']);
        $this->assertSame(1, (int)$row['enabled']);
    }

    public function testSqliteBackupTaskReturnsTrustedCommandArguments(): void
    {
        $task = scheduledTaskRegistry()['sqlite_backup'];
        $projectRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;

        $this->assertSame('SQLite Backup', $task['label']);
        $this->assertSame([PHP_BINARY, $projectRoot . 'tools/sqlite-backup.php'], $task['command']);
    }

    public function testUnknownTaskKeyHasNoTrustedCommandDefinition(): void
    {
        $this->assertNull(scheduledTaskDefinition('not_a_real_task'));
    }

    public function testScheduledTasksDefaultValues(): void
    {
        $task = $this->db->query("SELECT * FROM scheduled_tasks WHERE key = 'email_queue'")->fetch();
        $this->assertSame(1, (int)$task['enabled']);
        $this->assertNull($task['last_run_at']);
        $this->assertNull($task['last_exit_code']);
        $this->assertNull($task['last_output']);
        $this->assertSame('any', $task['platform']);
    }

    public function testScheduledTasksPlatformCheckConstraint(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO scheduled_tasks (key, label, command, schedule, platform) VALUES ('test', 'Test', 'test.php', '* * * * *', 'invalid')");
    }

    public function testScheduledTasksAcceptsAllPlatformValues(): void
    {
        foreach (['any', 'linux', 'windows'] as $i => $platform) {
            $this->db->prepare("INSERT INTO scheduled_tasks (key, label, command, schedule, platform, sort_order) VALUES (?, ?, 'test.php', '* * * * *', ?, ?)")
                ->execute(["test_$platform", "Test $platform", $platform, 100 + $i]);
        }
        $count = (int)$this->db->query("SELECT COUNT(*) FROM scheduled_tasks WHERE key LIKE 'test_%'")->fetchColumn();
        $this->assertSame(3, $count);
    }

    public function testWindowsTasksExist(): void
    {
        $count = (int)$this->db->query("SELECT COUNT(*) FROM scheduled_tasks WHERE platform = 'windows'")->fetchColumn();
        $this->assertSame(4, $count);
    }

    // ── isDue() tests ──────────────────────────────────────

    public function testEveryMinuteIsAlwaysDue(): void
    {
        $this->assertTrue(isDue('* * * * *', new DateTimeImmutable('2026-04-07 14:23:00')));
        $this->assertTrue(isDue('* * * * *', new DateTimeImmutable('2026-01-01 00:00:00')));
        $this->assertTrue(isDue('* * * * *', new DateTimeImmutable('2026-12-31 23:59:00')));
    }

    public function testEveryFifteenMinutes(): void
    {
        $this->assertTrue(isDue('*/15 * * * *', new DateTimeImmutable('2026-04-07 10:00:00')));
        $this->assertTrue(isDue('*/15 * * * *', new DateTimeImmutable('2026-04-07 10:15:00')));
        $this->assertTrue(isDue('*/15 * * * *', new DateTimeImmutable('2026-04-07 10:30:00')));
        $this->assertTrue(isDue('*/15 * * * *', new DateTimeImmutable('2026-04-07 10:45:00')));
        $this->assertFalse(isDue('*/15 * * * *', new DateTimeImmutable('2026-04-07 10:07:00')));
        $this->assertFalse(isDue('*/15 * * * *', new DateTimeImmutable('2026-04-07 10:22:00')));
    }

    public function testHourlyAtMinuteZero(): void
    {
        $this->assertTrue(isDue('0 * * * *', new DateTimeImmutable('2026-04-07 08:00:00')));
        $this->assertTrue(isDue('0 * * * *', new DateTimeImmutable('2026-04-07 23:00:00')));
        $this->assertFalse(isDue('0 * * * *', new DateTimeImmutable('2026-04-07 08:01:00')));
        $this->assertFalse(isDue('0 * * * *', new DateTimeImmutable('2026-04-07 08:30:00')));
    }

    public function testDailyAtSixAm(): void
    {
        $this->assertTrue(isDue('0 6 * * *', new DateTimeImmutable('2026-04-07 06:00:00')));
        $this->assertFalse(isDue('0 6 * * *', new DateTimeImmutable('2026-04-07 07:00:00')));
        $this->assertFalse(isDue('0 6 * * *', new DateTimeImmutable('2026-04-07 06:01:00')));
        $this->assertFalse(isDue('0 6 * * *', new DateTimeImmutable('2026-04-07 05:00:00')));
    }

    public function testEverySixHours(): void
    {
        $this->assertTrue(isDue('0 */6 * * *', new DateTimeImmutable('2026-04-07 00:00:00')));
        $this->assertTrue(isDue('0 */6 * * *', new DateTimeImmutable('2026-04-07 06:00:00')));
        $this->assertTrue(isDue('0 */6 * * *', new DateTimeImmutable('2026-04-07 12:00:00')));
        $this->assertTrue(isDue('0 */6 * * *', new DateTimeImmutable('2026-04-07 18:00:00')));
        $this->assertFalse(isDue('0 */6 * * *', new DateTimeImmutable('2026-04-07 03:00:00')));
        $this->assertFalse(isDue('0 */6 * * *', new DateTimeImmutable('2026-04-07 09:00:00')));
    }

    public function testWeeklyMondayNineAm(): void
    {
        // 2026-04-06 is a Monday
        $this->assertTrue(isDue('0 9 * * 1', new DateTimeImmutable('2026-04-06 09:00:00')));
        // Tuesday
        $this->assertFalse(isDue('0 9 * * 1', new DateTimeImmutable('2026-04-07 09:00:00')));
        // Monday wrong hour
        $this->assertFalse(isDue('0 9 * * 1', new DateTimeImmutable('2026-04-06 10:00:00')));
        // Monday wrong minute
        $this->assertFalse(isDue('0 9 * * 1', new DateTimeImmutable('2026-04-06 09:01:00')));
    }

    public function testWeeklySunday(): void
    {
        // 0 4 * * 0 — Sunday at 4am (content_inventory_purge schedule)
        // 2026-04-05 is a Sunday (wait, need to verify)
        // Actually 2026-04-05 is a Sunday, 2026-04-12 is a Sunday
        $this->assertTrue(isDue('0 4 * * 0', new DateTimeImmutable('2026-04-05 04:00:00')));
        $this->assertFalse(isDue('0 4 * * 0', new DateTimeImmutable('2026-04-06 04:00:00'))); // Monday
        $this->assertFalse(isDue('0 4 * * 0', new DateTimeImmutable('2026-04-05 05:00:00'))); // Sunday wrong hour
    }

    public function testSpecificMinute(): void
    {
        $this->assertTrue(isDue('30 * * * *', new DateTimeImmutable('2026-04-07 10:30:00')));
        $this->assertFalse(isDue('30 * * * *', new DateTimeImmutable('2026-04-07 10:31:00')));
    }

    public function testDayOfMonth(): void
    {
        // First of the month at midnight
        $this->assertTrue(isDue('0 0 1 * *', new DateTimeImmutable('2026-04-01 00:00:00')));
        $this->assertFalse(isDue('0 0 1 * *', new DateTimeImmutable('2026-04-02 00:00:00')));
    }

    public function testSpecificMonth(): void
    {
        // January 1st at midnight
        $this->assertTrue(isDue('0 0 1 1 *', new DateTimeImmutable('2026-01-01 00:00:00')));
        $this->assertFalse(isDue('0 0 1 1 *', new DateTimeImmutable('2026-02-01 00:00:00')));
    }

    // ── nextRunTime() tests ────────────────────────────────

    public function testNextRunForEveryMinute(): void
    {
        $next = nextRunTime('* * * * *', new DateTimeImmutable('2026-04-07 10:30:00'));
        $this->assertSame('2026-04-07 10:31', $next->format('Y-m-d H:i'));
    }

    public function testNextRunForHourly(): void
    {
        $next = nextRunTime('0 * * * *', new DateTimeImmutable('2026-04-07 10:30:00'));
        $this->assertSame('2026-04-07 11:00', $next->format('Y-m-d H:i'));
    }

    public function testNextRunForDailyWhenPastToday(): void
    {
        $next = nextRunTime('0 6 * * *', new DateTimeImmutable('2026-04-07 10:00:00'));
        $this->assertSame('2026-04-08 06:00', $next->format('Y-m-d H:i'));
    }

    public function testNextRunForDailyWhenBeforeToday(): void
    {
        $next = nextRunTime('0 6 * * *', new DateTimeImmutable('2026-04-07 05:00:00'));
        $this->assertSame('2026-04-07 06:00', $next->format('Y-m-d H:i'));
    }

    public function testNextRunForWeeklyTask(): void
    {
        // From Tuesday, next Monday 9am
        $next = nextRunTime('0 9 * * 1', new DateTimeImmutable('2026-04-07 10:00:00'));
        $this->assertSame('2026-04-13 09:00', $next->format('Y-m-d H:i'));
    }

    // ── CRUD tests ─────────────────────────────────────────

    public function testUpdateTask(): void
    {
        $this->db->prepare("UPDATE scheduled_tasks SET label = ?, schedule = ? WHERE key = ?")
            ->execute(['Updated Label', '0 12 * * *', 'email_queue']);

        $task = $this->db->query("SELECT * FROM scheduled_tasks WHERE key = 'email_queue'")->fetch();
        $this->assertSame('Updated Label', $task['label']);
        $this->assertSame('0 12 * * *', $task['schedule']);
    }

    public function testToggleEnabled(): void
    {
        $this->db->prepare("UPDATE scheduled_tasks SET enabled = 0 WHERE key = ?")->execute(['email_queue']);
        $disabled = $this->db->query("SELECT enabled FROM scheduled_tasks WHERE key = 'email_queue'")->fetchColumn();
        $this->assertSame(0, (int)$disabled);

        $this->db->prepare("UPDATE scheduled_tasks SET enabled = 1 WHERE key = ?")->execute(['email_queue']);
        $enabled = $this->db->query("SELECT enabled FROM scheduled_tasks WHERE key = 'email_queue'")->fetchColumn();
        $this->assertSame(1, (int)$enabled);
    }

    // ── cronRunsPerDay ─────────────────────────────────────

    public function testCronRunsPerDayEveryMinute(): void
    {
        $this->assertSame(1440, cronRunsPerDay('* * * * *'));
    }

    public function testCronRunsPerDayHourly(): void
    {
        $this->assertSame(24, cronRunsPerDay('0 * * * *'));
    }

    public function testCronRunsPerDayDailyAtSpecificTime(): void
    {
        $this->assertSame(1, cronRunsPerDay('0 20 * * *'));
    }

    public function testCronRunsPerDayHourlyAtMinute20(): void
    {
        $this->assertSame(24, cronRunsPerDay('20 * * * *'));
    }

    public function testCronRunsPerDayWeeklyFiresOnceOnMatchingDay(): void
    {
        // cronRunsPerDay uses 2026-01-05 (a Monday), so '* * * 1' matches
        $this->assertSame(1, cronRunsPerDay('0 9 * * 1'));
        // Tuesday won't match Monday's window
        $this->assertSame(0, cronRunsPerDay('0 9 * * 2'));
    }

    // ── validateCronSchedule ───────────────────────────────

    public function testValidateCronScheduleAcceptsValid(): void
    {
        $this->assertNull(validateCronSchedule('0 20 * * *'));
        $this->assertNull(validateCronSchedule('*/15 * * * *'));
        $this->assertNull(validateCronSchedule('0 9 * * 1'));
    }

    public function testValidateCronScheduleRejectsBadFormat(): void
    {
        $this->assertNotNull(validateCronSchedule('not a cron'));
        $this->assertNotNull(validateCronSchedule('* * *'));
    }

    // ── Ranges and lists ───────────────────────────────────
    //
    // validateCronSchedule has always admitted ',' and '-', and
    // describeCronSchedule advertises them to admins as "Weekdays" /
    // "Weekends". fieldMatches did not implement either, so it fell through
    // to (int)$field === $value: '1-5' cast to 1 (Monday only) and '0,6'
    // cast to 0 (Sunday only). The task ran, silently, on the wrong days.

    public function testFieldMatchesRange(): void
    {
        $this->assertTrue(fieldMatches('1-5', 1));
        $this->assertTrue(fieldMatches('1-5', 3));
        $this->assertTrue(fieldMatches('1-5', 5));
        $this->assertFalse(fieldMatches('1-5', 0));
        $this->assertFalse(fieldMatches('1-5', 6));
    }

    public function testFieldMatchesList(): void
    {
        $this->assertTrue(fieldMatches('0,6', 0));
        $this->assertTrue(fieldMatches('0,6', 6));
        $this->assertFalse(fieldMatches('0,6', 1));
        $this->assertFalse(fieldMatches('0,6', 3));
    }

    public function testFieldMatchesMixedListAndRange(): void
    {
        $this->assertTrue(fieldMatches('1-3,5', 1));
        $this->assertTrue(fieldMatches('1-3,5', 3));
        $this->assertTrue(fieldMatches('1-3,5', 5));
        $this->assertFalse(fieldMatches('1-3,5', 4));
        $this->assertFalse(fieldMatches('1-3,5', 6));
    }

    public function testFieldMatchesStepWithinRange(): void
    {
        // '0-30/10' — every 10 minutes in the first half hour
        $this->assertTrue(fieldMatches('0-30/10', 0));
        $this->assertTrue(fieldMatches('0-30/10', 10));
        $this->assertTrue(fieldMatches('0-30/10', 30));
        $this->assertFalse(fieldMatches('0-30/10', 40));
        $this->assertFalse(fieldMatches('0-30/10', 15));
    }

    public function testWeekdayRangeFiresEveryWeekdayNotJustMonday(): void
    {
        // 2026-07-06 is a Monday.
        foreach ([6, 7, 8, 9, 10] as $day) {
            $this->assertTrue(
                isDue('0 9 * * 1-5', new DateTimeImmutable(sprintf('2026-07-%02d 09:00:00', $day))),
                "expected '0 9 * * 1-5' to fire on 2026-07-$day"
            );
        }
        $this->assertFalse(isDue('0 9 * * 1-5', new DateTimeImmutable('2026-07-11 09:00:00'))); // Sat
        $this->assertFalse(isDue('0 9 * * 1-5', new DateTimeImmutable('2026-07-12 09:00:00'))); // Sun
    }

    public function testWeekendListFiresBothWeekendDays(): void
    {
        $this->assertTrue(isDue('0 9 * * 0,6', new DateTimeImmutable('2026-07-11 09:00:00'))); // Sat
        $this->assertTrue(isDue('0 9 * * 0,6', new DateTimeImmutable('2026-07-12 09:00:00'))); // Sun
        $this->assertFalse(isDue('0 9 * * 0,6', new DateTimeImmutable('2026-07-13 09:00:00'))); // Mon
    }

    public function testDayOfMonthListFiresOnEveryListedDay(): void
    {
        $this->assertTrue(isDue('30 8 1,15 * *', new DateTimeImmutable('2026-07-01 08:30:00')));
        $this->assertTrue(isDue('30 8 1,15 * *', new DateTimeImmutable('2026-07-15 08:30:00')));
        $this->assertFalse(isDue('30 8 1,15 * *', new DateTimeImmutable('2026-07-02 08:30:00')));
    }

    public function testHourRangeFiresAcrossWholeRange(): void
    {
        $this->assertTrue(isDue('0 9-17 * * *', new DateTimeImmutable('2026-07-07 09:00:00')));
        $this->assertTrue(isDue('0 9-17 * * *', new DateTimeImmutable('2026-07-07 13:00:00')));
        $this->assertTrue(isDue('0 9-17 * * *', new DateTimeImmutable('2026-07-07 17:00:00')));
        $this->assertFalse(isDue('0 9-17 * * *', new DateTimeImmutable('2026-07-07 08:00:00')));
        $this->assertFalse(isDue('0 9-17 * * *', new DateTimeImmutable('2026-07-07 18:00:00')));
    }

    public function testDescribeCronScheduleAgreesWithIsDue(): void
    {
        // The contract that was broken: whatever the UI tells an admin a
        // schedule does, isDue must actually do. Both of these are rendered
        // by describeCronSchedule as human text, so they must fire that way.
        $this->assertSame('Weekdays at 09:00', describeCronSchedule('0 9 * * 1-5'));
        $weekdayHits = $this->daysFired('0 9 * * 1-5', '2026-07-06', 7);
        $this->assertSame(['Mon', 'Tue', 'Wed', 'Thu', 'Fri'], $weekdayHits);

        $this->assertSame('Weekends at 09:00', describeCronSchedule('0 9 * * 0,6'));
        $weekendHits = $this->daysFired('0 9 * * 0,6', '2026-07-06', 7);
        $this->assertSame(['Sat', 'Sun'], $weekendHits);
    }

    public function testEveryScheduleTheValidatorAcceptsFiresOnTheExpectedDays(): void
    {
        // The invariant: the validator must not admit syntax the matcher
        // silently misreads. Asserting merely that a schedule fires at all is
        // too weak to catch this class of bug — '0 9 * * 1-5' fired (on Monday)
        // even while broken. Pin the actual days instead.
        $expected = [
            '0 6 * * *'     => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
            '0 9 * * 1'     => ['Mon'],
            '0 9 * * 1-5'   => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
            '0 9 * * 0,6'   => ['Sat', 'Sun'],
            '0 9 * * 6,0'   => ['Sat', 'Sun'],
            '0 9 * * 1-3,5' => ['Mon', 'Tue', 'Wed', 'Fri'],
        ];

        foreach ($expected as $schedule => $days) {
            $this->assertNull(validateCronSchedule($schedule), "$schedule should validate");
            $this->assertSame($days, $this->daysFired($schedule, '2026-07-06', 7), "wrong firing days for '$schedule'");
        }
    }

    public function testValidateCronScheduleRejectsSyntaxTheMatcherCannotRead(): void
    {
        // Each of these passed the old character-class check and was then
        // misread by fieldMatches. Rejecting at save time is the contract.
        $this->assertNotNull(validateCronSchedule('0 9 * * 5-1'), 'reversed range');
        $this->assertNotNull(validateCronSchedule('9/2 * * * *'), 'bare number with a step');
        $this->assertNotNull(validateCronSchedule('0 9 * * 1,,3'), 'empty list element');
        $this->assertNotNull(validateCronSchedule('0 9 * * -'), 'lone dash');
        $this->assertNotNull(validateCronSchedule('*/0 * * * *'), 'zero step');
    }

    public function testValidateCronScheduleStillAcceptsEveryLiveSchedule(): void
    {
        // Every schedule currently seeded in scheduled_tasks must keep
        // validating — the tightened grammar must not lock an admin out of a
        // schedule that is already running in production.
        $live = $this->db->query("SELECT key, schedule FROM scheduled_tasks")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->assertNotEmpty($live);
        foreach ($live as $key => $schedule) {
            $this->assertNull(validateCronSchedule($schedule), "seeded schedule for '$key' ('$schedule') must stay valid");
        }
    }

    /**
     * Distinct weekday abbreviations a schedule fires on, scanning $days days
     * from $start. Used to pin what a schedule actually does, not what it claims.
     *
     * @return list<string>
     */
    private function daysFired(string $schedule, string $start, int $days): array
    {
        $hits = [];
        $from = new DateTimeImmutable($start);
        for ($d = 0; $d < $days; $d++) {
            $day = $from->modify("+$d day");
            for ($h = 0; $h < 24; $h++) {
                for ($m = 0; $m < 60; $m++) {
                    $ts = $day->setTime($h, $m);
                    if (isDue($schedule, $ts)) {
                        $hits[$ts->format('D')] = true;
                    }
                }
            }
        }
        return array_values(array_keys($hits));
    }

    // ── Task locking ───────────────────────────────────────
    //
    // run_scheduler.php took a per-task flock before running a task;
    // run_task.php (the "Run Now" button) took none. Both write to the same
    // lock directory, so Run Now on email_queue during a scheduler tick
    // started a second processor against the same unclaimed pending rows.

    public function testTaskLockIsExclusiveForTheSameKey(): void
    {
        $dir = $this->makeLockDir();
        $first = acquireScheduledTaskLock($dir, 'email_queue');
        $this->assertNotFalse($first, 'first acquisition should succeed');

        $second = acquireScheduledTaskLock($dir, 'email_queue');
        $this->assertFalse($second, 'a second holder must not get the same task lock');

        releaseScheduledTaskLock($first);
    }

    public function testTaskLockDoesNotBlockADifferentKey(): void
    {
        $dir = $this->makeLockDir();
        $a = acquireScheduledTaskLock($dir, 'email_queue');
        $b = acquireScheduledTaskLock($dir, 'people_audit');

        $this->assertNotFalse($a);
        $this->assertNotFalse($b, 'different tasks must run concurrently');

        releaseScheduledTaskLock($a);
        releaseScheduledTaskLock($b);
    }

    public function testTaskLockIsReacquirableAfterRelease(): void
    {
        $dir = $this->makeLockDir();
        $first = acquireScheduledTaskLock($dir, 'email_queue');
        $this->assertNotFalse($first);
        releaseScheduledTaskLock($first);

        $second = acquireScheduledTaskLock($dir, 'email_queue');
        $this->assertNotFalse($second, 'lock should be free once released');
        releaseScheduledTaskLock($second);
    }

    public function testTaskLockCreatesMissingLockDirectory(): void
    {
        $dir = sys_get_temp_dir() . '/lsapp-locks-' . bin2hex(random_bytes(6)) . '/nested/';
        $this->assertDirectoryDoesNotExist($dir);

        $lock = acquireScheduledTaskLock($dir, 'email_queue');
        $this->assertNotFalse($lock);
        $this->assertDirectoryExists($dir);

        releaseScheduledTaskLock($lock);
    }

    private function makeLockDir(): string
    {
        $dir = sys_get_temp_dir() . '/lsapp-locks-' . bin2hex(random_bytes(6)) . '/';
        mkdir($dir, 0777, true);
        return $dir;
    }
}
