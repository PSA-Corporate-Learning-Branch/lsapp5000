<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Phase E.2 — compatibility view + INSTEAD OF triggers over `_classes`.
 *
 * Verifies the post-rename shape required by unmigrated PHP that still
 * queries `classes` with PascalCase column names. Once all readers/writers
 * have moved to `_classes`, the view + these tests can be retired (E.3).
 */
class ClassesPascalCaseCompatibilityViewTest extends TestCase
{
    public function testStorageTableAndCompatibilityViewBothExist(): void
    {
        $tables = $this->db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        $views = $this->db->query("SELECT name FROM sqlite_master WHERE type='view'")->fetchAll(PDO::FETCH_COLUMN);

        $this->assertContains('_classes', $tables, '_classes storage table should exist');
        $this->assertContains('classes', $views, 'classes compatibility view should exist');
        $this->assertNotContains('classes', $tables, 'classes should be a view, not a table');
    }

    public function testStorageColumnsAreSnakeCase(): void
    {
        $columns = $this->db->query("PRAGMA table_info(_classes)")->fetchAll(PDO::FETCH_COLUMN, 1);
        $expected = [
            'class_id', 'status', 'course_id', 'course_name', 'item_code',
            'start_date', 'end_date', 'min_enroll', 'max_enroll', 'enrolled',
            'venue_id', 'venue_name', 'venue_city', 'venue_address',
            'venue_postal_code', 'venue_contact_name', 'venue_phone',
            'venue_email', 'venue_attention', 'delivery_method',
            'course_category', 'region', 'venue_cost', 'venue_beo',
        ];
        foreach ($expected as $col) {
            $this->assertContains($col, $columns, "_classes should have $col");
        }

        $unexpected = ['ClassID', 'CourseID', 'CourseName', 'ItemCode',
            'StartDate', 'EndDate', 'VenueID', 'VenueName', 'DeliveryMethod',
            'venueCost', 'venueBEO'];
        foreach ($unexpected as $col) {
            $this->assertNotContains($col, $columns, "_classes must not still have PascalCase $col");
        }
    }

    public function testViewExposesPascalCaseAliases(): void
    {
        $columns = $this->db->query("PRAGMA table_info(classes)")->fetchAll(PDO::FETCH_COLUMN, 1);
        $expected = [
            'ClassID', 'Status', 'CourseID', 'CourseName', 'ItemCode',
            'StartDate', 'EndDate', 'VenueID', 'VenueName', 'VenueCity',
            'DeliveryMethod', 'Region', 'venueCost', 'venueBEO',
        ];
        foreach ($expected as $col) {
            $this->assertContains($col, $columns, "classes view should expose $col");
        }
    }

    public function testInsertThroughViewWritesToStorage(): void
    {
        $this->db->exec(
            "INSERT INTO classes (ClassID, Status, CourseName, ItemCode, StartDate, MaxEnroll) "
            . "VALUES ('VIEWTEST1', 'Active', 'View Test', 'VT-1', '2026-06-01', 20)"
        );

        $row = $this->db->query(
            "SELECT class_id, status, course_name, item_code, start_date, max_enroll "
            . "FROM _classes WHERE class_id = 'VIEWTEST1'"
        )->fetch();

        $this->assertSame('VIEWTEST1', $row['class_id']);
        $this->assertSame('Active', $row['status']);
        $this->assertSame('View Test', $row['course_name']);
        $this->assertSame('VT-1', $row['item_code']);
        $this->assertSame('2026-06-01', $row['start_date']);
        $this->assertSame(20, (int)$row['max_enroll']);
    }

    public function testUpdateThroughViewWritesToStorage(): void
    {
        $this->db->exec("INSERT INTO classes (ClassID, Status, Enrolled) VALUES ('VIEWTEST2', 'Active', 5)");
        $this->db->exec("UPDATE classes SET Enrolled = 15, Status = 'Closed' WHERE ClassID = 'VIEWTEST2'");

        $row = $this->db->query("SELECT enrolled, status FROM _classes WHERE class_id = 'VIEWTEST2'")->fetch();
        $this->assertSame(15, (int)$row['enrolled']);
        $this->assertSame('Closed', $row['status']);
    }

    public function testDeleteThroughViewRemovesFromStorage(): void
    {
        $this->db->exec("INSERT INTO classes (ClassID, Status) VALUES ('VIEWTEST3', 'Cancelled')");
        $this->db->exec("DELETE FROM classes WHERE ClassID = 'VIEWTEST3'");

        $count = $this->db->query("SELECT COUNT(*) FROM _classes WHERE class_id = 'VIEWTEST3'")->fetchColumn();
        $this->assertSame(0, (int)$count);
    }

    public function testAuditTriggerOnInsertCapturesSnakeCaseKeys(): void
    {
        $this->db->exec(
            "INSERT INTO classes (ClassID, Status, CourseName, ItemCode, MaxEnroll) "
            . "VALUES ('AUDIT_VIEW1', 'Active', 'Audit View', 'AV-001', 25)"
        );

        $row = $this->db->query(
            "SELECT context_json FROM audit_log "
            . "WHERE entity_type = 'classes' AND entity_id = 'AUDIT_VIEW1' AND action = 'insert' "
            . "ORDER BY id DESC LIMIT 1"
        )->fetch();
        $ctx = json_decode($row['context_json'], true);

        $this->assertArrayHasKey('class_id', $ctx);
        $this->assertArrayHasKey('course_name', $ctx);
        $this->assertArrayHasKey('item_code', $ctx);
        $this->assertArrayHasKey('max_enroll', $ctx);
        $this->assertArrayNotHasKey('ClassID', $ctx);
        $this->assertArrayNotHasKey('CourseName', $ctx);
        $this->assertArrayNotHasKey('ItemCode', $ctx);
        $this->assertArrayNotHasKey('MaxEnroll', $ctx);
        $this->assertSame('AUDIT_VIEW1', $ctx['class_id']);
        $this->assertSame('Audit View', $ctx['course_name']);
        $this->assertSame(25, $ctx['max_enroll']);
    }

    public function testForeignKeysFromDependentTablesPointAtStorage(): void
    {
        foreach (['classes_changes', 'classes_notes', 'classes_people'] as $child) {
            $fks = $this->db->query("PRAGMA foreign_key_list($child)")->fetchAll(PDO::FETCH_ASSOC);
            $classesFk = null;
            foreach ($fks as $fk) {
                if ($fk['from'] === 'ClassID' && $fk['table'] === '_classes') {
                    $classesFk = $fk;
                    break;
                }
            }
            $this->assertNotNull($classesFk, "$child.ClassID FK must reference _classes");
            $this->assertSame('class_id', $classesFk['to'], "$child FK should target class_id");
        }
    }
}
