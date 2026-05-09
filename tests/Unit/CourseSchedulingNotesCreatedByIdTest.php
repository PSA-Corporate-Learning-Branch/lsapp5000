<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/scheduling_config_service.php';

class CourseSchedulingNotesCreatedByIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testSchemaHasCreatedById(): void
    {
        $cols = $this->db->query("PRAGMA table_info(course_scheduling_notes)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayHasKey('created_by_id', $byName);
        $this->assertSame('INTEGER', strtoupper($byName['created_by_id']['type']));
    }

    public function testAddCourseSchedulingNoteDualWrites(): void
    {
        $result = addCourseSchedulingNote($this->db, 'COURSE001', 'Pilot scheduling note', 'TEST001');
        $this->assertSame('success', $result['type']);

        $row = $this->db->query("SELECT created_by, created_by_id FROM course_scheduling_notes WHERE Note = 'Pilot scheduling note'")->fetch();
        $this->assertSame('TEST001', $row['created_by']);
        $this->assertSame(1, (int)$row['created_by_id']);
    }

    public function testAuditCapturesCreatedById(): void
    {
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'course_scheduling_notes'");
        addCourseSchedulingNote($this->db, 'COURSE001', 'Audit probe', 'TEST002');

        $row = $this->db->query("
            SELECT context_json FROM audit_log
            WHERE entity_type = 'course_scheduling_notes' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $ctx = json_decode($row['context_json'], true);
        $this->assertSame('TEST002', $ctx['created_by']);
        $this->assertSame(2, $ctx['created_by_id']);
    }

    public function testJoinViaCreatedByIdResolves(): void
    {
        addCourseSchedulingNote($this->db, 'COURSE001', 'Join probe', 'TEST002');

        $row = $this->db->query("
            SELECT n.Note, p.IDIR
            FROM course_scheduling_notes n
            JOIN people p ON p.id = n.created_by_id
            WHERE n.Note = 'Join probe'
        ")->fetch();

        $this->assertSame('TEST002', $row['IDIR']);
    }

    public function testEditOwnershipUsesCreatedById(): void
    {
        // Phase 3: ownership check must read via created_by_id, not created_by.
        $this->db->exec("
            INSERT INTO course_scheduling_notes (CourseID, Note, created_by, created_by_id)
            VALUES ('COURSE001', 'Mismatched', 'TEST001', 2)
        ");
        $noteId = (int)$this->db->lastInsertId();

        // TEST001 (legacy IDIR string) is NOT the owner per the FK
        $result = editCourseSchedulingNote($this->db, $noteId, 'Hacked', 'TEST001');
        $this->assertSame('', $result['type']);

        // TEST002 (FK owner) IS allowed
        $result = editCourseSchedulingNote($this->db, $noteId, 'OK', 'TEST002');
        $this->assertSame('success', $result['type']);
    }

    public function testListJoinUsesCreatedById(): void
    {
        // Phase 3: listCourseSchedulingNotes JOIN must use created_by_id.
        $this->db->exec("
            INSERT INTO course_scheduling_notes (CourseID, Note, created_by, created_by_id)
            VALUES ('COURSE001', 'Author probe', 'TEST001', 2)
        ");

        $notes = listCourseSchedulingNotes($this->db, 'COURSE001');
        $found = null;
        foreach ($notes as $n) {
            if ($n['Note'] === 'Author probe') {
                $found = $n;
                break;
            }
        }
        $this->assertNotNull($found);
        $this->assertSame('Test User 2', $found['author_name'], 'Author should resolve via created_by_id (TEST002), not created_by string (TEST001)');
    }
}
