<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;
use PDOException;

class CoursesHubPersistenceTest extends TestCase
{
    public function testPersistenceColumnsHaveExpectedShape(): void
    {
        $columns = $this->db->query("PRAGMA table_info(_courses)")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($columns as $c) {
            $byName[$c['name']] = $c;
        }

        $this->assertArrayHasKey('hub_persistent', $byName);
        $this->assertSame('INTEGER', strtoupper($byName['hub_persistent']['type']));
        $this->assertSame('0', (string)$byName['hub_persistent']['dflt_value']);
        $this->assertSame(1, (int)$byName['hub_persistent']['notnull']);

        $this->assertArrayHasKey('hub_persist_state', $byName);
        $this->assertArrayHasKey('hub_persist_message', $byName);
        $this->assertArrayHasKey('hub_expires_at', $byName);
    }

    public function testOldColumnsAreGone(): void
    {
        $columns = $this->db->query("PRAGMA table_info(_courses)")->fetchAll(PDO::FETCH_COLUMN, 1);
        $this->assertNotContains('HubIncludePersist', $columns);
        $this->assertNotContains('HubIncludePersistState', $columns);
        $this->assertNotContains('HubPersistMessage', $columns);
        $this->assertNotContains('HubExpirationDate', $columns);
    }

    public function testStateCheckRejectsInvalidValue(): void
    {
        $stmt = $this->db->prepare("INSERT INTO _courses (course_id, course_name, hub_persistent, hub_persist_state) VALUES (?, ?, ?, ?)");

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('/CHECK constraint failed/i');

        $stmt->execute(['TEST-PERSIST-BAD', 'should fail', 1, 'moallen']);
    }
}
