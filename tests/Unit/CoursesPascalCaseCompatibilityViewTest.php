<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Phase E.1 — compatibility view + INSTEAD OF triggers over `_courses`.
 *
 * Verifies the post-rename shape required by unmigrated PHP that still
 * queries `courses` with PascalCase column names. Once all readers/writers
 * have moved to `_courses`, the view + these tests can be retired (E.3).
 */
class CoursesPascalCaseCompatibilityViewTest extends TestCase
{
    public function testStorageTableAndCompatibilityViewBothExist(): void
    {
        $tables = $this->db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        $views = $this->db->query("SELECT name FROM sqlite_master WHERE type='view'")->fetchAll(PDO::FETCH_COLUMN);

        $this->assertContains('_courses', $tables, '_courses storage table should exist');
        $this->assertContains('courses', $views, 'courses compatibility view should exist');
        $this->assertNotContains('courses', $tables, 'courses should be a view, not a table');
    }

    public function testStorageColumnsAreSnakeCase(): void
    {
        $columns = $this->db->query("PRAGMA table_info(_courses)")->fetchAll(PDO::FETCH_COLUMN, 1);
        $expected = [
            'course_id', 'course_name', 'course_short', 'item_code',
            'effective_date', 'course_description', 'min_enroll', 'max_enroll',
            'evaluations_link', 'learninghub_partner_id', 'is_moodle',
            'elm_course_id', 'modified_at', 'registration_link',
            'course_name_slug', 'open_access_optin', 'hub_include_sync',
            'chefs_form_id',
        ];
        foreach ($expected as $col) {
            $this->assertContains($col, $columns, "_courses should have $col");
        }

        $unexpected = ['CourseID', 'CourseName', 'ItemCode', 'isMoodle', 'CHEFSFormID', 'LearningHubPartner', 'Modified'];
        foreach ($unexpected as $col) {
            $this->assertNotContains($col, $columns, "_courses must not still have PascalCase $col");
        }
    }

    public function testViewExposesPascalCaseAliases(): void
    {
        $columns = $this->db->query("PRAGMA table_info(courses)")->fetchAll(PDO::FETCH_COLUMN, 1);
        $expected = [
            'rowid', 'CourseID', 'Status', 'CourseName', 'CourseShort',
            'ItemCode', 'Featured', 'isMoodle', 'CHEFSFormID',
            'LearningHubPartner', 'Modified',
        ];
        foreach ($expected as $col) {
            $this->assertContains($col, $columns, "courses view should expose $col");
        }
    }

    public function testInsertThroughViewWritesToStorage(): void
    {
        $this->db->exec("INSERT INTO courses (CourseID, Status, CourseName) VALUES ('VIEWTEST1', 'Draft', 'View Test 1')");

        $row = $this->db->query("SELECT course_id, status, course_name, featured, is_moodle, hub_published, hub_persistent, legacy_content_source, course_model, revoke_access_on_completion FROM _courses WHERE course_id = 'VIEWTEST1'")->fetch();

        $this->assertSame('VIEWTEST1', $row['course_id']);
        $this->assertSame('Draft', $row['status']);
        $this->assertSame('View Test 1', $row['course_name']);
        // INSTEAD OF INSERT must apply column defaults via COALESCE
        $this->assertSame(0, (int)$row['featured']);
        $this->assertSame(0, (int)$row['is_moodle']);
        $this->assertSame(0, (int)$row['hub_published']);
        $this->assertSame(0, (int)$row['hub_persistent']);
        $this->assertSame('learning', $row['legacy_content_source']);
        $this->assertSame('catalog', $row['course_model']);
        $this->assertSame(0, (int)$row['revoke_access_on_completion']);
    }

    public function testUpdateThroughViewWritesToStorage(): void
    {
        $this->db->exec("INSERT INTO courses (CourseID, CourseName) VALUES ('VIEWTEST2', 'Original')");
        $this->db->exec("UPDATE courses SET CourseName = 'Updated', Featured = 1, hub_published = 1 WHERE CourseID = 'VIEWTEST2'");

        $row = $this->db->query("SELECT course_name, featured, hub_published FROM _courses WHERE course_id = 'VIEWTEST2'")->fetch();
        $this->assertSame('Updated', $row['course_name']);
        $this->assertSame(1, (int)$row['featured']);
        $this->assertSame(1, (int)$row['hub_published']);
    }

    public function testDeleteThroughViewRemovesFromStorage(): void
    {
        $this->db->exec("INSERT INTO courses (CourseID, CourseName) VALUES ('VIEWTEST3', 'Doomed')");
        $this->db->exec("DELETE FROM courses WHERE CourseID = 'VIEWTEST3'");

        $count = $this->db->query("SELECT COUNT(*) FROM _courses WHERE course_id = 'VIEWTEST3'")->fetchColumn();
        $this->assertSame(0, (int)$count);
    }

    public function testAuditTriggerOnInsertCapturesSnakeCaseKeys(): void
    {
        // The audit trigger uses json_patch, which drops any key whose value is
        // null (RFC 7396 merge-patch semantics). Set values explicitly so the
        // keys we want to assert on actually appear in the captured payload.
        $this->db->exec(
            "INSERT INTO courses (CourseID, CourseName, ItemCode, LearningHubPartner) "
            . "VALUES ('AUDIT_VIEW1', 'Audit View', 'AV-001', NULL)"
        );
        // Then UPDATE so course_model gets picked up under its default
        $this->db->exec("UPDATE courses SET ItemCode = 'AV-002' WHERE CourseID = 'AUDIT_VIEW1'");

        $row = $this->db->query("SELECT context_json FROM audit_log WHERE entity_type = 'courses' AND entity_id = 'AUDIT_VIEW1' AND action = 'insert' ORDER BY id DESC LIMIT 1")->fetch();
        $ctx = json_decode($row['context_json'], true);

        // Snake_case keys, not PascalCase. Only keys with non-null values are present.
        $this->assertArrayHasKey('course_id', $ctx);
        $this->assertArrayHasKey('course_name', $ctx);
        $this->assertArrayHasKey('item_code', $ctx);
        $this->assertArrayHasKey('course_model', $ctx);
        $this->assertArrayNotHasKey('CourseID', $ctx);
        $this->assertArrayNotHasKey('CourseName', $ctx);
        $this->assertArrayNotHasKey('ItemCode', $ctx);
        $this->assertSame('AUDIT_VIEW1', $ctx['course_id']);
        $this->assertSame('catalog', $ctx['course_model']);
    }

    public function testFtsTriggersStaySyncedThroughView(): void
    {
        $this->db->exec("INSERT INTO courses (CourseID, CourseName, CourseDescription) VALUES ('FTSTEST1', 'Searchable Title', 'Distinctive haystack word zorblix')");

        $hit = $this->db->query("SELECT CourseID FROM courses_fts WHERE courses_fts MATCH 'zorblix'")->fetchColumn();
        $this->assertSame('FTSTEST1', $hit);
    }

    public function testForeignKeysFromDependentTablesPointAtStorage(): void
    {
        $fks = $this->db->query("PRAGMA foreign_key_list(classes)")->fetchAll(PDO::FETCH_ASSOC);
        $coursesFk = null;
        foreach ($fks as $fk) {
            if ($fk['from'] === 'CourseID') {
                $coursesFk = $fk;
                break;
            }
        }
        $this->assertNotNull($coursesFk, 'classes.CourseID FK must exist');
        $this->assertSame('_courses', $coursesFk['table'], 'classes.CourseID FK must reference _courses (not the courses view)');
        $this->assertSame('course_id', $coursesFk['to']);
    }
}
