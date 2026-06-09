<?php

namespace App\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/../../tools/migrate_course_repo_scaffold_jobs.php';

/**
 * Verifies tools/migrate_course_repo_scaffold_jobs.php against a self-contained
 * DB carrying the OLD course_repo_conversion_jobs schema (status CHECK without
 * 'awaiting_approval', no job_type column). The migration must add job_type,
 * widen the status CHECK, preserve existing rows/ids, and be idempotent.
 */
class MigrateCourseRepoScaffoldJobsTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->createOldTable();
    }

    private function createOldTable(): void
    {
        $this->db->exec("CREATE TABLE course_repo_conversion_jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            course_id TEXT NOT NULL,
            repo_name TEXT NOT NULL,
            description TEXT,
            status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending', 'running', 'done', 'error')),
            message TEXT,
            repo_url TEXT,
            requested_by TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            started_at TEXT,
            finished_at TEXT
        )");
        $this->db->exec("CREATE INDEX idx_course_repo_conversion_jobs_status ON course_repo_conversion_jobs(status)");
        $this->db->exec("CREATE INDEX idx_course_repo_conversion_jobs_course ON course_repo_conversion_jobs(course_id)");
    }

    private function schema(): string
    {
        $sql = file_get_contents(__DIR__ . '/../../database/schema.sql');
        $this->assertNotFalse($sql, 'could not read schema.sql');
        return (string)$sql;
    }

    public function testOldTableRejectsAwaitingApproval(): void
    {
        // Baseline: the migration is genuinely needed — the old CHECK blocks it.
        $this->expectException(\PDOException::class);
        $this->db->exec(
            "INSERT INTO course_repo_conversion_jobs (course_id, repo_name, status) VALUES ('C1', 'r', 'awaiting_approval')"
        );
    }

    public function testAddsJobTypeColumnWithConvertDefault(): void
    {
        runCourseRepoScaffoldJobsMigration($this->db, $this->schema());

        $cols = array_column(
            $this->db->query("PRAGMA table_info(course_repo_conversion_jobs)")->fetchAll(PDO::FETCH_ASSOC),
            'name'
        );
        $this->assertContains('job_type', $cols);

        $this->db->exec("INSERT INTO course_repo_conversion_jobs (course_id, repo_name) VALUES ('C1', 'r')");
        $this->assertSame(
            'convert',
            $this->db->query("SELECT job_type FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetchColumn()
        );
    }

    public function testWidensStatusCheckToAllowAwaitingApprovalAndScaffold(): void
    {
        runCourseRepoScaffoldJobsMigration($this->db, $this->schema());

        // Both new values must now be accepted.
        $this->db->exec(
            "INSERT INTO course_repo_conversion_jobs (course_id, repo_name, status, job_type)
             VALUES ('C1', 'r', 'awaiting_approval', 'scaffold')"
        );
        $row = $this->db->query("SELECT status, job_type FROM course_repo_conversion_jobs WHERE course_id = 'C1'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('awaiting_approval', $row['status']);
        $this->assertSame('scaffold', $row['job_type']);
    }

    public function testRejectsUnknownJobTypeAfterMigration(): void
    {
        runCourseRepoScaffoldJobsMigration($this->db, $this->schema());
        $this->expectException(\PDOException::class);
        $this->db->exec(
            "INSERT INTO course_repo_conversion_jobs (course_id, repo_name, job_type) VALUES ('C1', 'r', 'bogus')"
        );
    }

    public function testPreservesExistingRowsAndIds(): void
    {
        $this->db->exec(
            "INSERT INTO course_repo_conversion_jobs (id, course_id, repo_name, status, requested_by)
             VALUES (42, 'C9', 'legacy-repo', 'done', 'ahaggett')"
        );

        runCourseRepoScaffoldJobsMigration($this->db, $this->schema());

        $row = $this->db->query("SELECT * FROM course_repo_conversion_jobs WHERE course_id = 'C9'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(42, (int)$row['id'], 'id must be preserved across the rebuild');
        $this->assertSame('legacy-repo', $row['repo_name']);
        $this->assertSame('done', $row['status']);
        $this->assertSame('ahaggett', $row['requested_by']);
        $this->assertSame('convert', $row['job_type'], 'existing rows backfill to convert');
    }

    public function testIsIdempotent(): void
    {
        $first = runCourseRepoScaffoldJobsMigration($this->db, $this->schema());
        $this->assertStringContainsString('Rebuilt', implode("\n", $first));

        $second = runCourseRepoScaffoldJobsMigration($this->db, $this->schema());
        $this->assertStringContainsString('already extended', implode("\n", $second));

        // Indexes survive the rebuild.
        $idx = array_column(
            $this->db->query("SELECT name FROM sqlite_master WHERE type='index' AND tbl_name='course_repo_conversion_jobs'")->fetchAll(PDO::FETCH_ASSOC),
            'name'
        );
        $this->assertContains('idx_course_repo_conversion_jobs_status', $idx);
        $this->assertContains('idx_course_repo_conversion_jobs_course', $idx);
    }

    public function testThrowsWhenBaseTableMissing(): void
    {
        $this->db->exec('DROP TABLE course_repo_conversion_jobs');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/migrate_course_repo_conversions/');
        runCourseRepoScaffoldJobsMigration($this->db, $this->schema());
    }
}
