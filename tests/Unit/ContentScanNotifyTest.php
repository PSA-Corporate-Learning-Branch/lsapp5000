<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

// Deliberately NOT requiring email_service.php at file scope:
// contentScanNotifyChanges() lazy-loads it at call time. A file-scope require
// here would pull in db_connection.php during PHPUnit's suite-loading phase,
// which consumes its one-shot require_once inside THIS file's load scope and
// leaves later-loaded test files (whose auth.php expects $db from a fresh
// db_connection.php include) with an undefined $db fatal.
require_once __DIR__ . '/../../includes/content_scan_service.php';
require_once __DIR__ . '/../../includes/content_inventory_service.php';

/**
 * Tests for the scan-changes notification (issue #282): when a scan run
 * completes with changes, a summary email is queued to the File System Audits
 * function group via the standard `content.scan_changes` template.
 *
 * Uses the full main-DB schema (tests/setup.sql) for the email machinery and a
 * throwaway content-inventory DB for the run + change log.
 */
class ContentScanNotifyTest extends TestCase
{
    /** Opens the database by path (CLI tool or second connection), so needs a file (#387). */
    protected bool $usesFileDatabase = true;

    private PDO $contentDb;

    protected function setUp(): void
    {
        parent::setUp(); // main DB from setup.sql

        $this->contentDb = new PDO('sqlite::memory:');
        $this->contentDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->contentDb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->contentDb->exec("CREATE TABLE scan_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            started_at TEXT NOT NULL,
            completed_at TEXT,
            scan_type TEXT NOT NULL DEFAULT 'incremental',
            files_added INTEGER DEFAULT 0,
            files_updated INTEGER DEFAULT 0,
            files_removed INTEGER DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'running',
            phase TEXT,
            source TEXT
        )");
        contentScanEnsureSchema($this->contentDb);
    }

    // ----- Helpers -------------------------------------------------------

    private function seedCompletedRun(string $source = 'learning'): int
    {
        $this->contentDb->exec("INSERT INTO scan_runs (started_at, completed_at, status, phase, source)
            VALUES ('2026-06-30 02:00:00', '2026-06-30 02:41:00', 'completed', 'completed', '$source')");
        return (int)$this->contentDb->lastInsertId();
    }

    private function seedChanges(int $runId, int $added, int $updated, int $removed): void
    {
        $ins = $this->contentDb->prepare("INSERT INTO scan_changes (run_id, source, change_type, full_path, root_folder, logged_at)
            VALUES (?, 'learning', ?, ?, 'course-x', '2026-06-30 02:30:00')");
        $n = 0;
        foreach (['added' => $added, 'updated' => $updated, 'removed' => $removed] as $type => $count) {
            for ($i = 0; $i < $count; $i++) {
                $ins->execute([$runId, $type, "/L/course-x/file{$type}{$i}.html"]);
                $n++;
            }
        }
    }

    /** Create the function group + one member, and wire the template to it. */
    private function wireFileSystemAudits(bool $activate = true): int
    {
        $this->db->exec("INSERT INTO functions (category, name, description)
            VALUES ('Technology Support', 'File System Audits', 'Receives content-inventory filesystem change reports.')");
        $functionId = (int)$this->db->lastInsertId();

        $this->db->exec("INSERT INTO people (idir, name, email, status, role_level)
            VALUES ('FSAUDIT', 'Audit Person', 'audit.person@gov.bc.ca', 'Active', 1)");
        $personId = (int)$this->db->lastInsertId();
        $this->db->prepare("INSERT INTO functions_people (function_id, person_id) VALUES (?, ?)")
                 ->execute([$functionId, $personId]);

        if ($activate) {
            $this->db->prepare("UPDATE email_templates SET recipient_function_id = ?, is_active = 1 WHERE slug = 'content-scan-changes'")
                     ->execute([$functionId]);
        }
        return $functionId;
    }

    // ----- Tests ---------------------------------------------------------

    public function testTemplateIsSeededDormant(): void
    {
        $row = $this->db->query("SELECT event_trigger, recipient_type, recipient_function_id, is_active
            FROM email_templates WHERE slug = 'content-scan-changes'")->fetch();

        $this->assertNotFalse($row, 'content-scan-changes template must be seeded by setup.sql');
        $this->assertSame('content.scan_changes', $row['event_trigger']);
        $this->assertSame('function', $row['recipient_type']);
        $this->assertNull($row['recipient_function_id']);
        $this->assertSame(0, (int)$row['is_active'], 'seeded dormant; the migration wires and activates it');
    }

    public function testNotifyQueuesSummaryEmailToFunctionGroup(): void
    {
        $this->wireFileSystemAudits();
        $runId = $this->seedCompletedRun();
        $this->seedChanges($runId, 2, 1, 3);

        $result = contentScanNotifyChanges($this->contentDb, $this->db, $runId, 'Learning (Intranet)');

        $this->assertSame('queued', $result['status']);
        $queued = $this->db->query("SELECT recipient_email, subject, body_html FROM email_queue")->fetchAll();
        $this->assertCount(1, $queued);
        $this->assertSame('audit.person@gov.bc.ca', $queued[0]['recipient_email']);
        $this->assertStringContainsString('6', $queued[0]['subject'], 'subject carries the total change count');
        $this->assertStringContainsString('Learning (Intranet)', $queued[0]['subject']);
        foreach (['2', '1', '3'] as $count) {
            $this->assertStringContainsString($count, $queued[0]['body_html']);
        }
        $this->assertStringContainsString('course-x', $queued[0]['body_html'], 'top folders listed');
        $this->assertStringContainsString('content-inventory/scan-changes.php?run=' . $runId, $queued[0]['body_html']);
    }

    public function testNotifySkipsWhenRunHasNoChanges(): void
    {
        $this->wireFileSystemAudits();
        $runId = $this->seedCompletedRun();

        $result = contentScanNotifyChanges($this->contentDb, $this->db, $runId, 'Learning (Intranet)');

        $this->assertSame('no_changes', $result['status']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn());
    }

    public function testNotifySendsNothingWhileTemplateIsDormant(): void
    {
        // Function group exists with a member, but the template was never
        // activated (the seeded state before the migration runs).
        $this->wireFileSystemAudits(false);
        $runId = $this->seedCompletedRun();
        $this->seedChanges($runId, 1, 0, 0);

        $result = contentScanNotifyChanges($this->contentDb, $this->db, $runId, 'Learning (Intranet)');

        $this->assertSame('skipped', $result['status']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn());
    }

    // ----- Pending-runs sweep (covers standalone-completed runs) ---------

    public function testPendingSweepNotifiesFreshRunOnceAndStampsIt(): void
    {
        $this->wireFileSystemAudits();
        $runId = $this->seedCompletedRun();
        $this->seedChanges($runId, 2, 0, 1);
        $now = new \DateTimeImmutable('2026-06-30 03:00:00');

        $outcomes = contentScanNotifyPendingRuns($this->contentDb, $this->db, ['learning' => 'Learning (Intranet)'], $now);

        $this->assertCount(1, $outcomes);
        $this->assertSame('queued', $outcomes[0]['status']);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn());
        $this->assertNotNull($this->contentDb->query("SELECT notified_at FROM scan_runs WHERE id = $runId")->fetchColumn());

        // A second sweep finds nothing pending — no duplicate email.
        $again = contentScanNotifyPendingRuns($this->contentDb, $this->db, ['learning' => 'Learning (Intranet)'], $now);
        $this->assertSame([], $again);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn());
    }

    public function testPendingSweepStampsStaleRunsWithoutEmailing(): void
    {
        $this->wireFileSystemAudits();
        $runId = $this->seedCompletedRun(); // completed 2026-06-30 02:41
        $this->seedChanges($runId, 5, 0, 0);

        // Sweep four days later: stale news must be stamped, never emailed.
        $outcomes = contentScanNotifyPendingRuns($this->contentDb, $this->db, [], new \DateTimeImmutable('2026-07-04 03:00:00'));

        $this->assertSame('expired', $outcomes[0]['status']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM email_queue")->fetchColumn());
        $this->assertNotNull($this->contentDb->query("SELECT notified_at FROM scan_runs WHERE id = $runId")->fetchColumn());
    }

    public function testPendingSweepIgnoresRunningRuns(): void
    {
        $this->wireFileSystemAudits();
        $this->contentDb->exec("INSERT INTO scan_runs (started_at, status, phase, source)
            VALUES ('2026-06-30 02:00:00', 'running', 'scanning', 'learning')");

        $outcomes = contentScanNotifyPendingRuns($this->contentDb, $this->db, [], new \DateTimeImmutable('2026-06-30 03:00:00'));

        $this->assertSame([], $outcomes);
        $this->assertNull($this->contentDb->query("SELECT notified_at FROM scan_runs")->fetchColumn());
    }
}
