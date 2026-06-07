<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use DateTimeImmutable;

class ScheduledTasksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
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
        $this->assertSame(21, $count);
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
        $this->assertSame(3, $count);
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
}
