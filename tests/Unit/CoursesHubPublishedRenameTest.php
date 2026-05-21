<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;
use PDOException;

class CoursesHubPublishedRenameTest extends TestCase
{
    public function testHubPublishedColumnIsIntegerWithCheckAndDefaultZero(): void
    {
        $columns = $this->db->query("PRAGMA table_info(_courses)")->fetchAll(PDO::FETCH_ASSOC);
        $col = null;
        foreach ($columns as $c) {
            if ($c['name'] === 'hub_published') {
                $col = $c;
                break;
            }
        }

        $this->assertNotNull($col, '_courses.hub_published column should exist');
        $this->assertSame('INTEGER', strtoupper($col['type']));
        $this->assertSame('0', (string)$col['dflt_value']);
        $this->assertSame(1, (int)$col['notnull']);

        $sql = $this->db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='_courses'")->fetchColumn();
        $this->assertMatchesRegularExpression(
            '/hub_published\s+INTEGER\s+NOT\s+NULL\s+DEFAULT\s+0\s+CHECK\s*\(\s*hub_published\s+IN\s*\(\s*0\s*,\s*1\s*\)\s*\)/i',
            $sql
        );
    }

    public function testOldHubIncludeColumnIsGone(): void
    {
        $columns = $this->db->query("PRAGMA table_info(_courses)")->fetchAll(PDO::FETCH_COLUMN, 1);
        $this->assertNotContains('HUBInclude', $columns, 'HUBInclude should be replaced by hub_published');
    }

    public function testInvalidValueIsRejected(): void
    {
        $stmt = $this->db->prepare("INSERT INTO _courses (course_id, course_name, hub_published) VALUES (?, ?, ?)");

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('/CHECK constraint failed/i');

        $stmt->execute(['TEST-HP-BAD', 'should fail', 'Yes']);
    }
}
