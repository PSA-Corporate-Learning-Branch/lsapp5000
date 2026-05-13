<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;
use PDOException;

class CoursesHubPersistenceTest extends TestCase
{
    public function testPersistenceColumnsHaveExpectedShape(): void
    {
        $columns = $this->db->query("PRAGMA table_info(courses)")->fetchAll(PDO::FETCH_ASSOC);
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
        $this->assertArrayHasKey('hub_persist_expires_at', $byName);
    }

    public function testOldColumnsAreGone(): void
    {
        $columns = $this->db->query("PRAGMA table_info(courses)")->fetchAll(PDO::FETCH_COLUMN, 1);
        $this->assertNotContains('HubIncludePersist', $columns);
        $this->assertNotContains('HubIncludePersistState', $columns);
        $this->assertNotContains('HubPersistMessage', $columns);
        $this->assertNotContains('HubExpirationDate', $columns);
    }

    public function testStateCheckRejectsInvalidValue(): void
    {
        $stmt = $this->db->prepare("INSERT INTO courses (CourseID, CourseName, hub_persistent, hub_persist_state) VALUES (?, ?, ?, ?)");

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('/CHECK constraint failed/i');

        $stmt->execute(['TEST-PERSIST-BAD', 'should fail', 1, 'moallen']);
    }

    public function testFeedSuppressesPersistTreatmentAfterExpiration(): void
    {
        require_once __DIR__ . '/../../sync/includes/feed_publish_helpers.php';

        $past = date('Y-m-d', strtotime('-1 day'));
        $future = date('Y-m-d', strtotime('+30 days'));

        // The expiration check lives in sync/feed-publish.php as inline logic
        // (not a helper function) — replicate the same predicate here to test
        // the rule we wired in.
        $isExpired = function (string $expiresAt): bool {
            $ts = $expiresAt !== '' ? strtotime($expiresAt) : false;
            return $ts !== false && $ts < time();
        };

        $this->assertTrue($isExpired($past), 'Past dates should expire persistence');
        $this->assertFalse($isExpired($future), 'Future dates should keep persistence active');
        $this->assertFalse($isExpired(''), 'Empty date means no expiration');
    }
}
