<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

class CoursesDropTaxProcessedColumnsTest extends TestCase
{
    public function testCoursesTableDoesNotHaveDroppedColumns(): void
    {
        $columns = $this->db->query('PRAGMA table_info(courses)')->fetchAll(PDO::FETCH_COLUMN, 1);

        $this->assertNotContains('TaxProcessed', $columns, 'TaxProcessed column should be dropped');
        $this->assertNotContains('TaxProcessedBy', $columns, 'TaxProcessedBy column should be dropped');
        $this->assertNotContains('Developer', $columns, 'Developer column should be dropped (superseded by courses_people Role)');
        $this->assertNotContains('CourseOwner', $columns, 'CourseOwner column should be dropped (superseded by courses_people Role = Course Steward)');
        $this->assertNotContains('PathTeams', $columns, 'PathTeams column should be dropped (never populated)');
        $this->assertNotContains('folder_path', $columns, 'folder_path column should be dropped (never populated; legacy_content_folder is the active one)');
        $this->assertNotContains('Category', $columns, 'Category column should be dropped (ancient text taxonomy; Topics/Audience replaced it)');
        $this->assertNotContains('elearning', $columns, 'elearning column should be dropped (migrated to courses_links with title "eLearning / Webinar Link")');
        $this->assertNotContains('Method', $columns, 'Method column should be dropped (FK delivery_method_id is canonical)');
        $this->assertNotContains('Audience', $columns, 'Audience column should be dropped (FK audience_id is canonical)');
        $this->assertNotContains('Topics', $columns, 'Topics column should be dropped (FK topic_id is canonical)');
        $this->assertNotContains('WeShip', $columns, 'WeShip column should be dropped (CLB no longer ships physical materials)');
        $this->assertNotContains('RequestedBy', $columns, 'RequestedBy column should be dropped (replaced by requested_by_person_id FK)');
        $this->assertNotContains('modifiedby', $columns, 'modifiedby column should be dropped (replaced by modified_by_person_id FK)');
    }

    public function testCoursesTableHasPersonFkColumns(): void
    {
        $columns = $this->db->query('PRAGMA table_info(courses)')->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($columns as $col) {
            $byName[$col['name']] = $col;
        }

        $this->assertArrayHasKey('requested_by_person_id', $byName, 'requested_by_person_id FK column must exist');
        $this->assertSame('INTEGER', $byName['requested_by_person_id']['type']);

        $this->assertArrayHasKey('modified_by_person_id', $byName, 'modified_by_person_id FK column must exist');
        $this->assertSame('INTEGER', $byName['modified_by_person_id']['type']);

        $fkList = $this->db->query("PRAGMA foreign_key_list(courses)")->fetchAll(PDO::FETCH_ASSOC);
        $fkColumns = array_column($fkList, 'from');
        $this->assertContains('requested_by_person_id', $fkColumns, 'requested_by_person_id must declare a foreign key');
        $this->assertContains('modified_by_person_id', $fkColumns, 'modified_by_person_id must declare a foreign key');
        foreach ($fkList as $fk) {
            if (in_array($fk['from'], ['requested_by_person_id', 'modified_by_person_id'], true)) {
                $this->assertSame('people', $fk['table'], "FK from {$fk['from']} must reference people");
                $this->assertSame('id', $fk['to'], "FK from {$fk['from']} must reference people.id");
            }
        }
    }

    public function testCoursesAuditTriggersDoNotReferenceDroppedColumns(): void
    {
        $stmt = $this->db->query(
            "SELECT name, sql FROM sqlite_master "
            . "WHERE type = 'trigger' AND tbl_name = 'courses' AND name LIKE 'audit_courses_%'"
        );
        $triggers = $stmt->fetchAll();

        $this->assertNotEmpty($triggers, 'Expected audit_courses_* triggers to exist');

        foreach ($triggers as $trigger) {
            $sql = (string)$trigger['sql'];
            $this->assertStringNotContainsString('TaxProcessed', $sql, "Trigger {$trigger['name']} should not reference TaxProcessed columns");
            $this->assertStringNotContainsString('NEW.Developer', $sql, "Trigger {$trigger['name']} should not reference NEW.Developer");
            $this->assertStringNotContainsString('OLD.Developer', $sql, "Trigger {$trigger['name']} should not reference OLD.Developer");
            $this->assertStringNotContainsString('NEW.CourseOwner', $sql, "Trigger {$trigger['name']} should not reference NEW.CourseOwner");
            $this->assertStringNotContainsString('OLD.CourseOwner', $sql, "Trigger {$trigger['name']} should not reference OLD.CourseOwner");
            $this->assertStringNotContainsString('NEW.PathTeams', $sql, "Trigger {$trigger['name']} should not reference NEW.PathTeams");
            $this->assertStringNotContainsString('OLD.PathTeams', $sql, "Trigger {$trigger['name']} should not reference OLD.PathTeams");
            $this->assertStringNotContainsString('NEW.folder_path', $sql, "Trigger {$trigger['name']} should not reference NEW.folder_path");
            $this->assertStringNotContainsString('OLD.folder_path', $sql, "Trigger {$trigger['name']} should not reference OLD.folder_path");
            $this->assertStringNotContainsString('NEW.Category', $sql, "Trigger {$trigger['name']} should not reference NEW.Category");
            $this->assertStringNotContainsString('OLD.Category', $sql, "Trigger {$trigger['name']} should not reference OLD.Category");
            $this->assertStringNotContainsString('NEW.elearning', $sql, "Trigger {$trigger['name']} should not reference NEW.elearning");
            $this->assertStringNotContainsString('OLD.elearning', $sql, "Trigger {$trigger['name']} should not reference OLD.elearning");
            $this->assertStringNotContainsString('NEW.Method', $sql, "Trigger {$trigger['name']} should not reference NEW.Method");
            $this->assertStringNotContainsString('OLD.Method', $sql, "Trigger {$trigger['name']} should not reference OLD.Method");
            $this->assertStringNotContainsString('NEW.Audience', $sql, "Trigger {$trigger['name']} should not reference NEW.Audience");
            $this->assertStringNotContainsString('OLD.Audience', $sql, "Trigger {$trigger['name']} should not reference OLD.Audience");
            $this->assertStringNotContainsString('NEW.Topics', $sql, "Trigger {$trigger['name']} should not reference NEW.Topics");
            $this->assertStringNotContainsString('OLD.Topics', $sql, "Trigger {$trigger['name']} should not reference OLD.Topics");
            $this->assertStringNotContainsString('NEW.WeShip', $sql, "Trigger {$trigger['name']} should not reference NEW.WeShip");
            $this->assertStringNotContainsString('OLD.WeShip', $sql, "Trigger {$trigger['name']} should not reference OLD.WeShip");
            $this->assertStringNotContainsString('NEW.RequestedBy', $sql, "Trigger {$trigger['name']} should not reference NEW.RequestedBy");
            $this->assertStringNotContainsString('OLD.RequestedBy', $sql, "Trigger {$trigger['name']} should not reference OLD.RequestedBy");
            $this->assertStringNotContainsString('NEW.modifiedby', $sql, "Trigger {$trigger['name']} should not reference NEW.modifiedby");
            $this->assertStringNotContainsString('OLD.modifiedby', $sql, "Trigger {$trigger['name']} should not reference OLD.modifiedby");
        }
    }

    public function testCoursesAuditTriggersReferenceNewPersonFkColumns(): void
    {
        $stmt = $this->db->query(
            "SELECT name, sql FROM sqlite_master "
            . "WHERE type = 'trigger' AND tbl_name = 'courses' AND name LIKE 'audit_courses_%'"
        );
        $triggers = $stmt->fetchAll();

        $this->assertNotEmpty($triggers, 'Expected audit_courses_* triggers to exist');

        foreach ($triggers as $trigger) {
            $sql = (string)$trigger['sql'];
            $hasNew = in_array($trigger['name'], ['audit_courses_ins', 'audit_courses_upd'], true);
            $hasOld = in_array($trigger['name'], ['audit_courses_upd', 'audit_courses_del'], true);

            if ($hasNew) {
                $this->assertStringContainsString(
                    "'requested_by_person_id', NEW.requested_by_person_id",
                    $sql,
                    "Trigger {$trigger['name']} must capture NEW.requested_by_person_id"
                );
                $this->assertStringContainsString(
                    "'modified_by_person_id', NEW.modified_by_person_id",
                    $sql,
                    "Trigger {$trigger['name']} must capture NEW.modified_by_person_id"
                );
            }
            if ($hasOld) {
                $this->assertStringContainsString(
                    "'requested_by_person_id', OLD.requested_by_person_id",
                    $sql,
                    "Trigger {$trigger['name']} must capture OLD.requested_by_person_id"
                );
                $this->assertStringContainsString(
                    "'modified_by_person_id', OLD.modified_by_person_id",
                    $sql,
                    "Trigger {$trigger['name']} must capture OLD.modified_by_person_id"
                );
            }
        }
    }

    public function testClassesTableDoesNotHaveDroppedColumns(): void
    {
        $columns = $this->db->query('PRAGMA table_info(classes)')->fetchAll(PDO::FETCH_COLUMN, 1);

        $this->assertNotContains('avAssigned', $columns, 'avAssigned column should be dropped (defunct, never read)');
        $this->assertNotContains('Facilitating', $columns, 'Facilitating column should be dropped (migrated to classes_people Role = Facilitator)');
        $this->assertNotContains('Assigned', $columns, 'Assigned column should be dropped (replaced by assigned_person_id FK)');
        $this->assertNotContains('RequestedBy', $columns, 'RequestedBy column should be dropped (replaced by requested_by_person_id FK)');
        $this->assertNotContains('ModifiedBy', $columns, 'ModifiedBy column should be dropped (replaced by modified_by_person_id FK)');
        $this->assertNotContains('CheckedBy', $columns, 'CheckedBy column should be dropped (vestigial, 1 real-person row in history)');
        $this->assertNotContains('Shipper', $columns, 'Shipper column should be dropped (vestigial, 2 real-person rows in history)');
    }

    public function testClassesTableHasPersonFkColumns(): void
    {
        $columns = $this->db->query('PRAGMA table_info(classes)')->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($columns as $col) {
            $byName[$col['name']] = $col;
        }

        foreach (['requested_by_person_id', 'modified_by_person_id', 'assigned_person_id'] as $fk) {
            $this->assertArrayHasKey($fk, $byName, "$fk FK column must exist on classes");
            $this->assertSame('INTEGER', $byName[$fk]['type'], "$fk must be INTEGER");
        }

        // Phase E.2 — FKs live on `_classes` storage table; `classes` is a view.
        $fkList = $this->db->query("PRAGMA foreign_key_list(_classes)")->fetchAll(PDO::FETCH_ASSOC);
        $fkColumns = array_column($fkList, 'from');
        foreach (['requested_by_person_id', 'modified_by_person_id', 'assigned_person_id'] as $fk) {
            $this->assertContains($fk, $fkColumns, "$fk must declare a foreign key");
        }
        foreach ($fkList as $fk) {
            if (in_array($fk['from'], ['requested_by_person_id', 'modified_by_person_id', 'assigned_person_id'], true)) {
                $this->assertSame('people', $fk['table'], "FK from {$fk['from']} must reference people");
                $this->assertSame('id', $fk['to'], "FK from {$fk['from']} must reference people.id");
            }
        }
    }

    public function testClassesAuditTriggersDoNotReferenceDroppedColumns(): void
    {
        // Phase E.2 — audit triggers fire on `_classes` storage table.
        $stmt = $this->db->query(
            "SELECT name, sql FROM sqlite_master "
            . "WHERE type = 'trigger' AND tbl_name = '_classes' AND name LIKE 'audit_classes_%'"
        );
        $triggers = $stmt->fetchAll();

        $this->assertNotEmpty($triggers, 'Expected audit_classes_* triggers to exist');

        $droppedCols = ['avAssigned', 'Facilitating', 'Assigned', 'RequestedBy', 'ModifiedBy', 'CheckedBy', 'Shipper'];
        foreach ($triggers as $trigger) {
            $sql = (string)$trigger['sql'];
            foreach ($droppedCols as $col) {
                $this->assertStringNotContainsString("NEW.$col", $sql, "Trigger {$trigger['name']} should not reference NEW.$col");
                $this->assertStringNotContainsString("OLD.$col", $sql, "Trigger {$trigger['name']} should not reference OLD.$col");
            }
        }
    }

    public function testClassesAuditTriggersReferenceNewPersonFkColumns(): void
    {
        // Phase E.2 — audit triggers fire on `_classes` storage table.
        $stmt = $this->db->query(
            "SELECT name, sql FROM sqlite_master "
            . "WHERE type = 'trigger' AND tbl_name = '_classes' AND name LIKE 'audit_classes_%'"
        );
        $triggers = $stmt->fetchAll();

        $this->assertNotEmpty($triggers, 'Expected audit_classes_* triggers to exist');

        $fkCols = ['requested_by_person_id', 'modified_by_person_id', 'assigned_person_id'];
        foreach ($triggers as $trigger) {
            $sql = (string)$trigger['sql'];
            $hasNew = in_array($trigger['name'], ['audit_classes_ins', 'audit_classes_upd'], true);
            $hasOld = in_array($trigger['name'], ['audit_classes_upd', 'audit_classes_del'], true);

            foreach ($fkCols as $col) {
                if ($hasNew) {
                    $this->assertStringContainsString(
                        "'$col', NEW.$col",
                        $sql,
                        "Trigger {$trigger['name']} must capture NEW.$col"
                    );
                }
                if ($hasOld) {
                    $this->assertStringContainsString(
                        "'$col', OLD.$col",
                        $sql,
                        "Trigger {$trigger['name']} must capture OLD.$col"
                    );
                }
            }
        }
    }
}
