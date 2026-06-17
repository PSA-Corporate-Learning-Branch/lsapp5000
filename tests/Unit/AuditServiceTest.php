<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class AuditServiceTest extends TestCase
{
    /**
     * Clear seed-data audit entries so each test starts with an empty audit_log.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("DELETE FROM audit_log");
    }

    public function testInsertTriggerCreatesAuditRow(): void
    {
        $this->db->exec("INSERT INTO functions (category, name, description) VALUES ('Ops', 'Test Func', 'desc')");

        $row = $this->db->query("SELECT * FROM audit_log ORDER BY id DESC LIMIT 1")->fetch();

        $this->assertNotFalse($row);
        $this->assertEquals('functions.inserted', $row['event_type']);
        $this->assertEquals('functions', $row['entity_type']);
        $this->assertEquals('insert', $row['action']);
        $this->assertEquals('cli', $row['actor']);
        $this->assertEquals('cli', $row['ip_address']);
        $this->assertNotEmpty($row['created_at']);
    }

    public function testInsertTriggerStoresContextJson(): void
    {
        $this->db->exec("INSERT INTO functions (category, name, description) VALUES ('Ops', 'Context Test', 'some desc')");

        $row = $this->db->query("SELECT * FROM audit_log ORDER BY id DESC LIMIT 1")->fetch();

        $context = json_decode($row['context_json'], true);
        $this->assertEquals('Ops', $context['category']);
        $this->assertEquals('Context Test', $context['name']);
        $this->assertEquals('some desc', $context['description']);
    }

    public function testUpdateTriggerLogsChangedFields(): void
    {
        $this->db->exec("INSERT INTO functions (category, name, description) VALUES ('A', 'Original', 'desc')");
        $id = $this->db->lastInsertId();
        $this->db->exec("DELETE FROM audit_log"); // clear insert event

        $this->db->prepare("UPDATE functions SET name = ?, description = ? WHERE id = ?")
            ->execute(['Renamed', 'new desc', $id]);

        $row = $this->db->query("SELECT * FROM audit_log ORDER BY id DESC LIMIT 1")->fetch();

        $this->assertEquals('functions.updated', $row['event_type']);
        $this->assertEquals('update', $row['action']);

        $changes = json_decode($row['changes_json'], true);
        $this->assertEquals('Original', $changes['name']['old']);
        $this->assertEquals('Renamed', $changes['name']['new']);
        $this->assertEquals('desc', $changes['description']['old']);
        $this->assertEquals('new desc', $changes['description']['new']);
        // category was not changed — should not appear in diff
        $this->assertArrayNotHasKey('category', $changes);
    }

    public function testUpdateWithNoChangesStoresNullDiff(): void
    {
        $this->db->exec("INSERT INTO functions (category, name) VALUES ('A', 'Same')");
        $id = $this->db->lastInsertId();
        $this->db->exec("DELETE FROM audit_log");

        // Update with same values
        $this->db->prepare("UPDATE functions SET name = ? WHERE id = ?")->execute(['Same', $id]);

        $row = $this->db->query("SELECT * FROM audit_log ORDER BY id DESC LIMIT 1")->fetch();

        $this->assertEquals('functions.updated', $row['event_type']);
        $this->assertNull($row['changes_json']);
    }

    public function testDeleteTriggerLogsOldRow(): void
    {
        $this->db->exec("INSERT INTO functions (category, name, description) VALUES ('Del', 'To Delete', 'gone soon')");
        $id = $this->db->lastInsertId();
        $this->db->exec("DELETE FROM audit_log");

        $this->db->prepare("DELETE FROM functions WHERE id = ?")->execute([$id]);

        $row = $this->db->query("SELECT * FROM audit_log ORDER BY id DESC LIMIT 1")->fetch();

        $this->assertEquals('functions.deleted', $row['event_type']);
        $this->assertEquals('delete', $row['action']);

        $context = json_decode($row['context_json'], true);
        $this->assertEquals('To Delete', $context['name']);
        $this->assertEquals('Del', $context['category']);
    }

    public function testEntityIdCapturesPrimaryKey(): void
    {
        $this->db->exec("INSERT INTO teams (id, name, is_branch, sort_order) VALUES ('TestTeam', 'Test', 1, 99)");

        $row = $this->db->query("SELECT * FROM audit_log WHERE entity_type = 'teams' ORDER BY id DESC LIMIT 1")->fetch();

        $this->assertEquals('TestTeam', $row['entity_id']);
    }

    public function testCompositeKeyEntityId(): void
    {
        // Ensure prerequisite data exists
        $this->db->exec("INSERT OR IGNORE INTO people (id, IDIR, Name) VALUES (500, 'tuser', 'Test User')");
        $this->db->exec("INSERT INTO functions (id, category, name) VALUES (999, 'Test', 'TestFunc')");
        $this->db->exec("DELETE FROM audit_log");

        // Phase 4: entity_id is now function_id||':'||person_id (was ':'||person_idir).
        $this->db->exec("INSERT INTO functions_people (function_id, person_id) VALUES (999, 500)");

        $row = $this->db->query("SELECT * FROM audit_log WHERE entity_type = 'functions_people' ORDER BY id DESC LIMIT 1")->fetch();

        $this->assertEquals('999:500', $row['entity_id']);
    }

    public function testPartnerUpdateDiff(): void
    {
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (99, 'Old Name', 'old-slug', 'inactive')");
        $this->db->exec("DELETE FROM audit_log");

        $this->db->prepare("UPDATE partners SET name = ?, status = ? WHERE id = ?")
            ->execute(['New Name', 'active', 99]);

        $row = $this->db->query("SELECT * FROM audit_log ORDER BY id DESC LIMIT 1")->fetch();

        $changes = json_decode($row['changes_json'], true);
        $this->assertEquals('Old Name', $changes['name']['old']);
        $this->assertEquals('New Name', $changes['name']['new']);
        $this->assertEquals('inactive', $changes['status']['old']);
        $this->assertEquals('active', $changes['status']['new']);
        $this->assertArrayNotHasKey('slug', $changes);
    }

    public function testMultipleOperationsCreateMultipleEntries(): void
    {
        $this->db->exec("INSERT INTO functions (category, name) VALUES ('A', 'First')");
        $id = $this->db->lastInsertId();
        $this->db->prepare("UPDATE functions SET name = ? WHERE id = ?")->execute(['Updated', $id]);
        $this->db->prepare("DELETE FROM functions WHERE id = ?")->execute([$id]);

        $count = (int)$this->db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn();
        $this->assertEquals(3, $count);

        $rows = $this->db->query("SELECT action FROM audit_log ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertEquals(['insert', 'update', 'delete'], $rows);
    }

    public function testCourseAuditIncludesDeliveryColumns(): void
    {
        $this->db->exec("INSERT INTO courses (course_id, course_name, completion_model, legacy_content_folder, revoke_access_on_completion) VALUES ('AUD001', 'Audit Course', 'advanced', '/learning/test', 1)");

        $row = $this->db->query("SELECT * FROM audit_log WHERE entity_type = 'courses' AND entity_id = 'AUD001' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertEquals('insert', $row['action']);

        $ctx = json_decode($row['context_json'], true);
        $this->assertEquals('advanced', $ctx['completion_model']);
        $this->assertEquals('/learning/test', $ctx['legacy_content_folder']);
        $this->assertEquals(1, $ctx['revoke_access_on_completion']);
    }

    public function testCourseAuditTracksModelChange(): void
    {
        $this->db->exec("INSERT INTO courses (course_id, course_name) VALUES ('AUD002', 'Change Model')");
        $this->db->exec("DELETE FROM audit_log");

        $this->db->exec("UPDATE courses SET completion_model = 'cohort', legacy_content_folder = '/learning/cohort-test' WHERE course_id = 'AUD002'");

        $row = $this->db->query("SELECT * FROM audit_log WHERE entity_type = 'courses' AND entity_id = 'AUD002' ORDER BY id DESC LIMIT 1")->fetch();
        $changes = json_decode($row['changes_json'], true);

        $this->assertEquals('undefined', $changes['completion_model']['old']);
        $this->assertEquals('cohort', $changes['completion_model']['new']);
        $this->assertNull($changes['legacy_content_folder']['old']);
        $this->assertEquals('/learning/cohort-test', $changes['legacy_content_folder']['new']);
    }

    public function testActorAndIpFromCustomFunctions(): void
    {
        $this->db->exec("INSERT INTO functions (category, name) VALUES ('Test', 'Actor Test')");

        $row = $this->db->query("SELECT * FROM audit_log ORDER BY id DESC LIMIT 1")->fetch();

        $this->assertEquals('cli', $row['actor']);
        $this->assertEquals('cli', $row['ip_address']);
    }
}
