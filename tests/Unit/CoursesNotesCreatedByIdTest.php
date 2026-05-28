<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/course_service.php';

class CoursesNotesCreatedByIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testSchemaAfterPhase4(): void
    {
        // Phase 4 of issue #78: created_by column dropped, created_by_id NOT NULL.
        $cols = $this->db->query("PRAGMA table_info(courses_notes)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayNotHasKey('created_by', $byName, 'created_by must be dropped in Phase 4');
        $this->assertArrayHasKey('created_by_id', $byName);
        $this->assertSame(1, (int)$byName['created_by_id']['notnull']);
    }

    public function testAddCourseNoteWritesCreatedByIdOnly(): void
    {
        $result = addCourseNote($this->db, 'COURSE001', 'A pilot note', 'TEST002');
        $this->assertSame('success', $result['type']);

        $row = $this->db->query("SELECT created_by_id FROM courses_notes WHERE note = 'A pilot note'")->fetch();
        $this->assertSame(2, (int)$row['created_by_id']);
    }

    public function testAuditCapturesCreatedById(): void
    {
        $this->db->exec("DELETE FROM audit_log WHERE entity_type = 'courses_notes'");
        addCourseNote($this->db, 'COURSE001', 'Audit probe note', 'TEST002');

        $row = $this->db->query("
            SELECT context_json FROM audit_log
            WHERE entity_type = 'courses_notes' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $ctx = json_decode($row['context_json'], true);
        $this->assertArrayNotHasKey('created_by', $ctx);
        $this->assertSame(2, $ctx['created_by_id']);
    }

    public function testEditOwnershipCheckResolvesViaCreatedById(): void
    {
        addCourseNote($this->db, 'COURSE001', 'Owned note', 'TEST002');
        $noteId = (int)$this->db->lastInsertId();

        // TEST001 is not the author and not admin — must be denied
        $result = editCourseNote($this->db, $noteId, 'Edit attempt by TEST001', 'TEST001');
        $this->assertSame('', $result['type']);

        // TEST002 (the canonical owner) is allowed
        $result = editCourseNote($this->db, $noteId, 'Edit by TEST002', 'TEST002');
        $this->assertSame('success', $result['type']);
        $note = $this->db->query("SELECT note FROM courses_notes WHERE id = $noteId")->fetchColumn();
        $this->assertSame('Edit by TEST002', $note);
    }
}
