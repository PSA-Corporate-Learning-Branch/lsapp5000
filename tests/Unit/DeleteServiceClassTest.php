<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/delete_service.php';

/**
 * Phase 1 of #272: hard-deleting a class through the harness. Exercises the
 * parts the change-request canary did not: a manual teardown for the one child
 * that does NOT cascade (classes_people, NO ACTION), and a post-commit side
 * effect that republishes the public iCal feed so the deleted class drops out.
 */
class DeleteServiceClassTest extends TestCase
{
    private string $icalDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // Point the iCal publish dir at a temp location so the after_commit hook
        // actually runs (and we can prove it) without touching real paths.
        // ICAL_PUBLISH_DIR is a define(), so it must be stable across the run.
        if (!defined('ICAL_PUBLISH_DIR')) {
            define('ICAL_PUBLISH_DIR', sys_get_temp_dir() . '/lsapp-del-ical-test');
        }
        $this->icalDir = ICAL_PUBLISH_DIR;
        if (!is_dir($this->icalDir)) {
            mkdir($this->icalDir, 0777, true);
        }
        foreach (glob($this->icalDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
    }

    private function seedClass(string $classId): void
    {
        $this->db->prepare(
            "INSERT INTO classes (class_id, course_id, course_name, start_date, status)
             VALUES (?, 'COURSE001', 'ZZ Course', '2026-01-01', 'Active')"
        )->execute([$classId]);
        $this->db->prepare(
            "INSERT INTO classes_changes (id, class_id, status) VALUES (?, ?, 'Open')"
        )->execute([$classId . '-chg', $classId]);
        $this->db->prepare(
            "INSERT INTO classes_notes (id, class_id, note) VALUES (?, ?, 'a note')"
        )->execute([$classId . '-note', $classId]);
        $this->db->prepare(
            "INSERT INTO classes_people (class_id, role, person_id, date) VALUES (?, 'Facilitator', 1, '2026-01-01')"
        )->execute([$classId]);
    }

    private function rowCount(string $table, string $classId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM $table WHERE class_id = ?");
        $stmt->execute([$classId]);
        return (int)$stmt->fetchColumn();
    }

    public function testPlanCountsEveryDependent(): void
    {
        $this->seedClass('ZZCLSP');
        $plan = deletePlan($this->db, 'class', 'ZZCLSP');

        $this->assertTrue($plan['ok']);
        $this->assertSame('Class', $plan['label']);
        $this->assertSame('ZZCLSP', $plan['confirm_token']);
        $this->assertSame(1, $plan['counts']['participants']);
        $this->assertSame(1, $plan['counts']['change requests']);
        $this->assertSame(1, $plan['counts']['notes']);
    }

    public function testDeleteTearsDownEveryChildAndTheClass(): void
    {
        $this->seedClass('ZZCLSD');

        $result = executeDelete($this->db, 'class', 'ZZCLSD', 'ZZCLSD');

        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertSame(0, $this->rowCount('classes', 'ZZCLSD'));
        $this->assertSame(0, $this->rowCount('classes_changes', 'ZZCLSD'), 'cascade child');
        $this->assertSame(0, $this->rowCount('classes_notes', 'ZZCLSD'), 'cascade child');
        $this->assertSame(0, $this->rowCount('classes_people', 'ZZCLSD'), 'NO ACTION child must be manually torn down');
    }

    public function testDeleteAuditsTheParentAndTheManualTeardown(): void
    {
        $this->seedClass('ZZCLSA');
        executeDelete($this->db, 'class', 'ZZCLSA', 'ZZCLSA');

        // Parent
        $parent = $this->db->prepare(
            "SELECT COUNT(*) FROM audit_log WHERE entity_type = 'classes' AND action = 'delete' AND entity_id = ?"
        );
        $parent->execute(['ZZCLSA']);
        $this->assertSame(1, (int)$parent->fetchColumn(), 'the class delete must be audited');

        // The manually torn-down participant (classes_people has NO cascade, so
        // this proves the manual DELETE still fired its audit trigger).
        $people = (int)$this->db->query(
            "SELECT COUNT(*) FROM audit_log WHERE entity_type = 'classes_people' AND action = 'delete'"
        )->fetchColumn();
        $this->assertSame(1, $people, 'the manual classes_people teardown must be audited');
    }

    public function testWrongTokenLeavesTheClassAndItsPeopleIntact(): void
    {
        $this->seedClass('ZZCLSK');
        $result = executeDelete($this->db, 'class', 'ZZCLSK', 'nope');

        $this->assertSame('danger', $result['type']);
        $this->assertSame(1, $this->rowCount('classes', 'ZZCLSK'));
        $this->assertSame(1, $this->rowCount('classes_people', 'ZZCLSK'), 'a blocked delete must not tear down people');
    }

    public function testDeleteRepublishesTheCalendarFeed(): void
    {
        $this->seedClass('ZZCLSF');
        // No feed artifact yet.
        @unlink($this->icalDir . '/feed-data.json');

        executeDelete($this->db, 'class', 'ZZCLSF', 'ZZCLSF');

        $this->assertFileExists(
            $this->icalDir . '/feed-data.json',
            'deleting a class must republish the iCal feed artifact so it drops out'
        );
    }
}
