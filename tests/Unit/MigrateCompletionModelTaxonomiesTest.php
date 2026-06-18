<?php

namespace App\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../tools/migrate_completion_model_taxonomies.php';

/**
 * Verifies tools/migrate_completion_model_taxonomies.php against a self-contained
 * DB carrying the OLD courses schema (course_model CHECK + is_moodle, plus the
 * external-content courses_fts). The migration must:
 *   - create completion_models / hosting_platforms / course_technologies from schema,
 *   - rebuild courses: course_model -> completion_model (catalog -> undefined),
 *     drop is_moodle (no hosting_platform column survives — hosting is now a junction),
 *   - create the courses_course_technologies and courses_hosting_platforms junctions,
 *     porting is_moodle=1 -> a courses_hosting_platforms link to the 'moodle' platform,
 *   - keep rows, rowids, and the FTS index intact, and be idempotent.
 *
 * This exercises the "create from schema" path (no pre-existing course_models
 * table) — i.e. the production starting state.
 */
class MigrateCompletionModelTaxonomiesTest extends TestCase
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

        // OLD-style courses: legacy CHECK on course_model + the boolean is_moodle + FTS columns.
        $this->db->exec("CREATE TABLE courses (
            course_id TEXT PRIMARY KEY,
            course_name TEXT,
            course_short TEXT,
            item_code TEXT,
            course_description TEXT,
            course_abstract TEXT,
            keywords TEXT,
            prerequisites TEXT,
            is_moodle INTEGER NOT NULL DEFAULT 0 CHECK(is_moodle IN (0, 1)),
            course_model TEXT DEFAULT 'catalog' CHECK(course_model IN ('catalog', 'simple', 'advanced', 'cohort'))
        )");

        // External-content FTS5 (mirrors schema.sql) + insert/delete triggers.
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

        $this->db->exec("INSERT INTO courses (course_id, course_name, course_model, is_moodle) VALUES
            ('C1', 'Alpha Onboarding', 'catalog', 1),
            ('C2', 'Beta Privacy Awareness', 'simple', 0)");
    }

    private function migrate(): array
    {
        $schema = file_get_contents(__DIR__ . '/../../database/schema.sql');
        return runCompletionModelTaxonomiesMigration($this->db, $schema);
    }

    private function tableExists(string $name): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name = ?");
        $stmt->execute([$name]);
        return (bool)$stmt->fetchColumn();
    }

    /** @return string[] */
    private function courseColumns(): array
    {
        return array_column($this->db->query("PRAGMA table_info(courses)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    }

    public function testCreatesTaxonomyTables(): void
    {
        $this->migrate();

        $this->assertTrue($this->tableExists('completion_models'));
        $this->assertTrue($this->tableExists('hosting_platforms'));
        $this->assertTrue($this->tableExists('course_technologies'));
        $this->assertTrue($this->tableExists('courses_course_technologies'));
        $this->assertTrue($this->tableExists('courses_hosting_platforms'));

        $modelSlugs = $this->db->query("SELECT slug FROM completion_models ORDER BY display_order")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['undefined', 'simple', 'advanced', 'cohort', 'resource'], $modelSlugs);
        $this->assertSame('Undefined', $this->db->query("SELECT name FROM completion_models WHERE slug = 'undefined'")->fetchColumn());

        $this->assertSame(['moodle', 'website', 'github-pages'], $this->db->query("SELECT slug FROM hosting_platforms ORDER BY display_order")->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(['h5p', 'storyline', 'rise', 'scorm', 'custom-js'], $this->db->query("SELECT slug FROM course_technologies ORDER BY display_order")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testCoursesRebuiltWithRenamedColumns(): void
    {
        $this->migrate();

        $cols = $this->courseColumns();
        $this->assertContains('completion_model', $cols);
        $this->assertNotContains('hosting_platform', $cols); // hosting is now the courses_hosting_platforms junction
        $this->assertNotContains('course_model', $cols);
        $this->assertNotContains('is_moodle', $cols);

        // The legacy CHECK is gone (the column is now soft-validated only).
        $coursesSql = (string)$this->db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='courses'")->fetchColumn();
        $this->assertStringNotContainsStringIgnoringCase('CHECK(course_model', $coursesSql);
    }

    /** @return string[] hosting-platform slugs linked to $courseId via the junction */
    private function hostingSlugsForCourse(string $courseId): array
    {
        $stmt = $this->db->prepare("
            SELECT hp.slug
            FROM courses_hosting_platforms j
            JOIN hosting_platforms hp ON hp.id = j.hosting_platform_id
            WHERE j.course_id = ?
            ORDER BY hp.display_order
        ");
        $stmt->execute([$courseId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testCatalogRemappedToUndefinedAndMoodlePorted(): void
    {
        $this->migrate();

        // completion_model is renamed in place; hosting is now the junction.
        $this->assertSame('undefined', $this->db->query("SELECT completion_model FROM courses WHERE course_id = 'C1'")->fetchColumn()); // was 'catalog'
        $this->assertSame('simple', $this->db->query("SELECT completion_model FROM courses WHERE course_id = 'C2'")->fetchColumn());

        // C1 had is_moodle = 1 -> a courses_hosting_platforms link to the 'moodle' platform.
        $this->assertSame(['moodle'], $this->hostingSlugsForCourse('C1'));
        // C2 had is_moodle = 0 -> no hosting link.
        $this->assertSame([], $this->hostingSlugsForCourse('C2'));
    }

    public function testRowidsAndFtsPreserved(): void
    {
        $before = $this->db->query("SELECT rowid, course_id FROM courses ORDER BY course_id")->fetchAll(PDO::FETCH_ASSOC);
        $this->migrate();
        $after = $this->db->query("SELECT rowid, course_id FROM courses ORDER BY course_id")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame($before, $after);

        // FTS still resolves the rebuilt content.
        $this->assertSame('2', (string)$this->db->query("SELECT COUNT(*) FROM courses_fts")->fetchColumn());
        $hit = $this->db->query("SELECT course_id FROM courses_fts WHERE courses_fts MATCH 'Privacy'")->fetchColumn();
        $this->assertSame('C2', $hit);
    }

    public function testIdempotentSecondRun(): void
    {
        $this->migrate();
        $report = $this->migrate(); // must not throw or duplicate
        $this->assertSame('5', (string)$this->db->query("SELECT COUNT(*) FROM completion_models")->fetchColumn());
        $this->assertSame('2', (string)$this->db->query("SELECT COUNT(*) FROM courses")->fetchColumn());
        $this->assertNotEmpty($report);
    }
}
