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

    public function testSchemaAfterPhase4(): void
    {
        // Phase 4 of issue #78: created_by column dropped, created_by_id NOT NULL.
        $cols = $this->db->query("PRAGMA table_info(course_scheduling_notes)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayNotHasKey('created_by', $byName, 'created_by must be dropped in Phase 4');
        $this->assertArrayHasKey('created_by_id', $byName);
        $this->assertSame(1, (int)$byName['created_by_id']['notnull']);
    }

    public function testAddCourseSchedulingNoteWritesCreatedByIdOnly(): void
    {
        $result = addCourseSchedulingNote($this->db, new \Actor('TEST001', 1, 0), 'COURSE001', 'Pilot scheduling note');
        $this->assertSame('success', $result['status']);

        $row = $this->db->query("SELECT created_by_id FROM course_scheduling_notes WHERE note = 'Pilot scheduling note'")->fetch();
        $this->assertSame(1, (int)$row['created_by_id']);
    }

    public function testAuditCapturesCreatedById(): void
    {
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'course_scheduling_notes'");
        addCourseSchedulingNote($this->db, new \Actor('TEST002', 2, 2), 'COURSE001', 'Audit probe');

        $row = $this->db->query("
            SELECT context_json FROM audit_log
            WHERE entity_type = 'course_scheduling_notes' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $ctx = json_decode($row['context_json'], true);
        $this->assertArrayNotHasKey('created_by', $ctx);
        $this->assertSame(2, $ctx['created_by_id']);
    }

    public function testEditOwnershipUsesCreatedById(): void
    {
        // Both plain users, so ownership alone decides.
        addCourseSchedulingNote($this->db, new \Actor('TEST003', 3, 0), 'COURSE001', 'Owned note');
        $noteId = (int)$this->db->lastInsertId();

        // TEST001 is not the author and not admin — must be denied
        $result = editCourseSchedulingNote($this->db, new \Actor('TEST001', 1, 0), 'COURSE001', $noteId, 'Hacked');
        $this->assertSame('forbidden', $result['status']);

        // TEST003 (canonical owner) is allowed
        $result = editCourseSchedulingNote($this->db, new \Actor('TEST003', 3, 0), 'COURSE001', $noteId, 'OK');
        $this->assertSame('success', $result['status']);
    }

    public function testListJoinResolvesAuthor(): void
    {
        addCourseSchedulingNote($this->db, new \Actor('TEST002', 2, 2), 'COURSE001', 'Author probe');

        $notes = listCourseSchedulingNotes($this->db, 'COURSE001');
        $found = null;
        foreach ($notes as $n) {
            if ($n['note'] === 'Author probe') {
                $found = $n;
                break;
            }
        }
        $this->assertNotNull($found);
        $this->assertSame('Test User 2', $found['author_name']);
    }
}
