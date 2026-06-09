<?php

namespace App\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../tools/migrate_course_models.php';

/**
 * Verifies tools/migrate_course_models.php against a self-contained DB carrying
 * the OLD courses schema (course_model CHECK + external-content courses_fts).
 * The migration must: create the course_models lookup, drop the CHECK via a
 * table rebuild, and keep existing rows, rowids, and the FTS index intact.
 */
class MigrateCourseModelsTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->sqliteCreateFunction('audit_actor', static fn() => 'test', 0);
        $this->db->sqliteCreateFunction('audit_ip', static fn() => 'cli', 0);
        $this->db->sqliteCreateFunction('audit_diff', static fn($o, $n) => $o === $n ? null : json_encode(['old' => $o, 'new' => $n]), 2);

        $this->db->exec("CREATE TABLE audit_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT, event_type TEXT, entity_type TEXT, entity_id TEXT,
            action TEXT, actor TEXT, ip_address TEXT, context_json TEXT, changes_json TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )");

        // OLD-style courses: the legacy CHECK + the FTS columns.
        $this->db->exec("CREATE TABLE courses (
            course_id TEXT PRIMARY KEY,
            course_name TEXT,
            course_short TEXT,
            item_code TEXT,
            course_description TEXT,
            course_abstract TEXT,
            keywords TEXT,
            prerequisites TEXT,
            course_model TEXT DEFAULT 'catalog' CHECK(course_model IN ('catalog', 'simple', 'advanced', 'cohort'))
        )");

        // External-content FTS5 (mirrors schema.sql).
        $this->db->exec("CREATE VIRTUAL TABLE courses_fts USING fts5(
            course_id UNINDEXED, course_name, course_short, item_code,
            course_description, course_abstract, keywords, prerequisites,
            content='courses', content_rowid='rowid'
        )");
        $this->db->exec("CREATE TRIGGER courses_fts_insert AFTER INSERT ON courses BEGIN
            INSERT INTO courses_fts(rowid, course_id, course_name, course_short, item_code, course_description, course_abstract, keywords, prerequisites)
            VALUES (new.rowid, new.course_id, new.course_name, new.course_short, new.item_code, new.course_description, new.course_abstract, new.keywords, new.prerequisites);
        END");
        $this->db->exec("CREATE TRIGGER courses_fts_delete AFTER DELETE ON courses BEGIN
            INSERT INTO courses_fts(courses_fts, rowid, course_id, course_name, course_short, item_code, course_description, course_abstract, keywords, prerequisites)
            VALUES ('delete', old.rowid, old.course_id, old.course_name, old.course_short, old.item_code, old.course_description, old.course_abstract, old.keywords, old.prerequisites);
        END");

        $this->db->exec("INSERT INTO courses (course_id, course_name, course_model) VALUES
            ('C1', 'Alpha Onboarding', 'catalog'),
            ('C2', 'Beta Privacy Awareness', 'simple')");
    }

    private function migrate(): array
    {
        $schema = file_get_contents(__DIR__ . '/../../database/schema.sql');
        return runCourseModelsMigration($this->db, $schema);
    }

    public function testCreatesAndSeedsCourseModels(): void
    {
        $this->migrate();
        $slugs = $this->db->query("SELECT slug FROM course_models ORDER BY display_order")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['catalog', 'simple', 'advanced', 'cohort', 'resource'], $slugs);
    }

    public function testDropsTheCourseModelCheck(): void
    {
        $this->migrate();
        $sql = (string)$this->db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='courses'")->fetchColumn();
        $this->assertStringNotContainsStringIgnoringCase('CHECK(course_model', $sql);
        // (That inserts of 'resource'/arbitrary slugs then succeed is covered against the
        // full schema — with FK parent tables present — in CourseModelServiceTest.)
    }

    public function testPreservesExistingRowsAndRowids(): void
    {
        $before = $this->db->query("SELECT rowid, course_id, course_model FROM courses ORDER BY course_id")->fetchAll(PDO::FETCH_ASSOC);
        $this->migrate();
        $after = $this->db->query("SELECT rowid, course_id, course_model FROM courses ORDER BY course_id")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame($before, $after, 'rows and rowids must survive the rebuild');
    }

    public function testFtsStillSearchesAfterRebuild(): void
    {
        $this->migrate();
        $rows = $this->db->query("SELECT course_id FROM courses_fts WHERE courses_fts MATCH 'Alpha'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['C1'], $rows, 'FTS index must resolve to the original course after rebuild');
    }

    public function testIsIdempotent(): void
    {
        $this->migrate();
        $report = $this->migrate(); // second pass
        $joined = implode(' ', $report);
        $this->assertStringContainsString('already present', $joined);
        $this->assertStringContainsString('already absent', $joined);
        // Still exactly 5 seed rows, no duplicates.
        $this->assertSame('5', (string)$this->db->query("SELECT COUNT(*) FROM course_models")->fetchColumn());
    }
}
