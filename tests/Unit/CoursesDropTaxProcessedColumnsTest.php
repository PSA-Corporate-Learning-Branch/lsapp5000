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
        }
    }
}
