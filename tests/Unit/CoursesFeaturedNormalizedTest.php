<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;
use PDOException;

class CoursesFeaturedNormalizedTest extends TestCase
{
    public function testFeaturedColumnIsIntegerWithCheckAndDefaultZero(): void
    {
        $columns = $this->db->query("PRAGMA table_info(_courses)")->fetchAll(PDO::FETCH_ASSOC);
        $featured = null;
        foreach ($columns as $col) {
            if ($col['name'] === 'featured') {
                $featured = $col;
                break;
            }
        }

        $this->assertNotNull($featured, '_courses.featured column should exist');
        $this->assertSame('INTEGER', strtoupper($featured['type']));
        $this->assertSame('0', (string)$featured['dflt_value']);
        $this->assertSame(1, (int)$featured['notnull']);

        $sql = $this->db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='_courses'")->fetchColumn();
        $this->assertMatchesRegularExpression(
            '/featured\s+INTEGER\s+NOT\s+NULL\s+DEFAULT\s+0\s+CHECK\s*\(\s*featured\s+IN\s*\(\s*0\s*,\s*1\s*\)\s*\)/i',
            $sql,
            'featured CHECK constraint should match (0, 1)'
        );
    }

    public function testDefaultValueIsZero(): void
    {
        $courseId = 'TEST-FEAT-' . bin2hex(random_bytes(4));
        $this->db->exec("INSERT INTO _courses (course_id, course_name) VALUES (" . $this->db->quote($courseId) . ", 'default test')");

        $val = $this->db->query("SELECT featured FROM _courses WHERE course_id = " . $this->db->quote($courseId))->fetchColumn();
        $this->assertSame(0, (int)$val);

        $this->db->exec("DELETE FROM _courses WHERE course_id = " . $this->db->quote($courseId));
    }

    public function testCanSetToOne(): void
    {
        $courseId = 'TEST-FEAT-' . bin2hex(random_bytes(4));
        $this->db->prepare("INSERT INTO _courses (course_id, course_name, featured) VALUES (?, ?, ?)")
            ->execute([$courseId, 'set-to-1 test', 1]);

        $val = $this->db->query("SELECT featured FROM _courses WHERE course_id = " . $this->db->quote($courseId))->fetchColumn();
        $this->assertSame(1, (int)$val);

        $this->db->exec("DELETE FROM _courses WHERE course_id = " . $this->db->quote($courseId));
    }

    public function testInvalidValueIsRejected(): void
    {
        $stmt = $this->db->prepare("INSERT INTO _courses (course_id, course_name, featured) VALUES (?, ?, ?)");

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('/CHECK constraint failed/i');

        $stmt->execute(['TEST-FEAT-BAD', 'should fail', 'Yes']);
    }
}
