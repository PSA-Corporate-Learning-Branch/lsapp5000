<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;
use PDOException;

class CoursesIsMoodleNormalizedTest extends TestCase
{
    public function testIsMoodleColumnIsIntegerWithCheckAndDefaultZero(): void
    {
        $columns = $this->db->query("PRAGMA table_info(courses)")->fetchAll(PDO::FETCH_ASSOC);
        $col = null;
        foreach ($columns as $c) {
            if ($c['name'] === 'isMoodle') {
                $col = $c;
                break;
            }
        }

        $this->assertNotNull($col, 'courses.isMoodle column should exist');
        $this->assertSame('INTEGER', strtoupper($col['type']));
        $this->assertSame('0', (string)$col['dflt_value']);
        $this->assertSame(1, (int)$col['notnull']);

        $sql = $this->db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='courses'")->fetchColumn();
        $this->assertMatchesRegularExpression(
            '/isMoodle\s+INTEGER\s+NOT\s+NULL\s+DEFAULT\s+0\s+CHECK\s*\(\s*isMoodle\s+IN\s*\(\s*0\s*,\s*1\s*\)\s*\)/i',
            $sql,
            'isMoodle CHECK constraint should match (0, 1)'
        );
    }

    public function testDefaultValueIsZero(): void
    {
        $courseId = 'TEST-MOODLE-' . bin2hex(random_bytes(4));
        $this->db->exec("INSERT INTO courses (CourseID, CourseName) VALUES (" . $this->db->quote($courseId) . ", 'default test')");

        $val = $this->db->query("SELECT isMoodle FROM courses WHERE CourseID = " . $this->db->quote($courseId))->fetchColumn();
        $this->assertSame(0, (int)$val);

        $this->db->exec("DELETE FROM courses WHERE CourseID = " . $this->db->quote($courseId));
    }

    public function testCanSetToOne(): void
    {
        $courseId = 'TEST-MOODLE-' . bin2hex(random_bytes(4));
        $this->db->prepare("INSERT INTO courses (CourseID, CourseName, isMoodle) VALUES (?, ?, ?)")
            ->execute([$courseId, 'set-to-1 test', 1]);

        $val = $this->db->query("SELECT isMoodle FROM courses WHERE CourseID = " . $this->db->quote($courseId))->fetchColumn();
        $this->assertSame(1, (int)$val);

        $this->db->exec("DELETE FROM courses WHERE CourseID = " . $this->db->quote($courseId));
    }

    public function testInvalidStringValueIsRejected(): void
    {
        $stmt = $this->db->prepare("INSERT INTO courses (CourseID, CourseName, isMoodle) VALUES (?, ?, ?)");

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('/CHECK constraint failed/i');

        $stmt->execute(['TEST-MOODLE-BAD', 'should fail', 'Yes']);
    }
}
