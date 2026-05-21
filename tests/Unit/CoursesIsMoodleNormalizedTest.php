<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;
use PDOException;

class CoursesIsMoodleNormalizedTest extends TestCase
{
    public function testIsMoodleColumnIsIntegerWithCheckAndDefaultZero(): void
    {
        $columns = $this->db->query("PRAGMA table_info(_courses)")->fetchAll(PDO::FETCH_ASSOC);
        $col = null;
        foreach ($columns as $c) {
            if ($c['name'] === 'is_moodle') {
                $col = $c;
                break;
            }
        }

        $this->assertNotNull($col, '_courses.is_moodle column should exist');
        $this->assertSame('INTEGER', strtoupper($col['type']));
        $this->assertSame('0', (string)$col['dflt_value']);
        $this->assertSame(1, (int)$col['notnull']);

        $sql = $this->db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='_courses'")->fetchColumn();
        $this->assertMatchesRegularExpression(
            '/is_moodle\s+INTEGER\s+NOT\s+NULL\s+DEFAULT\s+0\s+CHECK\s*\(\s*is_moodle\s+IN\s*\(\s*0\s*,\s*1\s*\)\s*\)/i',
            $sql,
            'is_moodle CHECK constraint should match (0, 1)'
        );
    }

    public function testDefaultValueIsZero(): void
    {
        $courseId = 'TEST-MOODLE-' . bin2hex(random_bytes(4));
        $this->db->exec("INSERT INTO _courses (course_id, course_name) VALUES (" . $this->db->quote($courseId) . ", 'default test')");

        $val = $this->db->query("SELECT is_moodle FROM _courses WHERE course_id = " . $this->db->quote($courseId))->fetchColumn();
        $this->assertSame(0, (int)$val);

        $this->db->exec("DELETE FROM _courses WHERE course_id = " . $this->db->quote($courseId));
    }

    public function testCanSetToOne(): void
    {
        $courseId = 'TEST-MOODLE-' . bin2hex(random_bytes(4));
        $this->db->prepare("INSERT INTO _courses (course_id, course_name, is_moodle) VALUES (?, ?, ?)")
            ->execute([$courseId, 'set-to-1 test', 1]);

        $val = $this->db->query("SELECT is_moodle FROM _courses WHERE course_id = " . $this->db->quote($courseId))->fetchColumn();
        $this->assertSame(1, (int)$val);

        $this->db->exec("DELETE FROM _courses WHERE course_id = " . $this->db->quote($courseId));
    }

    public function testInvalidStringValueIsRejected(): void
    {
        $stmt = $this->db->prepare("INSERT INTO _courses (course_id, course_name, is_moodle) VALUES (?, ?, ?)");

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('/CHECK constraint failed/i');

        $stmt->execute(['TEST-MOODLE-BAD', 'should fail', 'Yes']);
    }
}
