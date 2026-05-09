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

    public function testSchemaHasCreatedById(): void
    {
        $cols = $this->db->query("PRAGMA table_info(courses_notes)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($cols as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertArrayHasKey('created_by_id', $byName);
        $this->assertSame('INTEGER', strtoupper($byName['created_by_id']['type']));
    }

    public function testAddCourseNoteDualWrites(): void
    {
        $result = addCourseNote($this->db, 'COURSE001', 'A pilot note', 'TEST002');
        $this->assertSame('success', $result['type']);

        $row = $this->db->query("SELECT created_by, created_by_id FROM courses_notes WHERE Note = 'A pilot note'")->fetch();
        $this->assertSame('TEST002', $row['created_by']);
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
        $this->assertSame('TEST002', $ctx['created_by']);
        $this->assertSame(2, $ctx['created_by_id']);
    }

    public function testJoinViaCreatedByIdResolves(): void
    {
        addCourseNote($this->db, 'COURSE001', 'Join probe note', 'TEST002');

        $row = $this->db->query("
            SELECT cn.Note, p.IDIR
            FROM courses_notes cn
            JOIN people p ON p.id = cn.created_by_id
            WHERE cn.Note = 'Join probe note'
        ")->fetch();

        $this->assertSame('TEST002', $row['IDIR']);
    }
}
