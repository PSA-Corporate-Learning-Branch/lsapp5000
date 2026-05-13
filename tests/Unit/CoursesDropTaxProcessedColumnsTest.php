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
        }
    }

    public function testClassesTableDoesNotHaveDroppedColumns(): void
    {
        $columns = $this->db->query('PRAGMA table_info(classes)')->fetchAll(PDO::FETCH_COLUMN, 1);

        $this->assertNotContains('avAssigned', $columns, 'avAssigned column should be dropped (defunct, never read)');
        $this->assertNotContains('Facilitating', $columns, 'Facilitating column should be dropped (migrated to classes_people Role = Facilitator)');
    }

    public function testClassesAuditTriggersDoNotReferenceDroppedColumns(): void
    {
        $stmt = $this->db->query(
            "SELECT name, sql FROM sqlite_master "
            . "WHERE type = 'trigger' AND tbl_name = 'classes' AND name LIKE 'audit_classes_%'"
        );
        $triggers = $stmt->fetchAll();

        $this->assertNotEmpty($triggers, 'Expected audit_classes_* triggers to exist');

        foreach ($triggers as $trigger) {
            $sql = (string)$trigger['sql'];
            $this->assertStringNotContainsString('NEW.avAssigned', $sql, "Trigger {$trigger['name']} should not reference NEW.avAssigned");
            $this->assertStringNotContainsString('OLD.avAssigned', $sql, "Trigger {$trigger['name']} should not reference OLD.avAssigned");
            $this->assertStringNotContainsString('NEW.Facilitating', $sql, "Trigger {$trigger['name']} should not reference NEW.Facilitating");
            $this->assertStringNotContainsString('OLD.Facilitating', $sql, "Trigger {$trigger['name']} should not reference OLD.Facilitating");
        }
    }
}
