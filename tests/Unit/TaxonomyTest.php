<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class TaxonomyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    // --- Topics ---

    public function testTopicsSeeded(): void
    {
        $count = (int)$this->db->query("SELECT COUNT(*) FROM topics")->fetchColumn();
        $this->assertGreaterThanOrEqual(15, $count);
    }

    public function testCreateTopic(): void
    {
        $stmt = $this->db->prepare("INSERT INTO topics (name, slug, display_order) VALUES (?, ?, ?)");
        $stmt->execute(['Data Science', 'data-science', 50]);

        $row = $this->db->query("SELECT * FROM topics WHERE name = 'Data Science'")->fetch();
        $this->assertNotFalse($row);
        $this->assertEquals('data-science', $row['slug']);
        $this->assertEquals(50, (int)$row['display_order']);
    }

    public function testTopicNameUnique(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO topics (name) VALUES ('Leadership')");
    }

    public function testUpdateTopic(): void
    {
        $this->db->exec("UPDATE topics SET name = 'Leadership & Management', slug = 'leadership-management' WHERE name = 'Leadership'");

        $row = $this->db->query("SELECT * FROM topics WHERE slug = 'leadership-management'")->fetch();
        $this->assertEquals('Leadership & Management', $row['name']);
    }

    public function testDeleteTopicNotInUse(): void
    {
        $this->db->exec("INSERT INTO topics (name, slug) VALUES ('Unused Topic', 'unused')");

        $id = $this->db->lastInsertId();
        $this->db->exec("DELETE FROM topics WHERE id = $id");

        $count = $this->db->query("SELECT COUNT(*) FROM topics WHERE name = 'Unused Topic'")->fetchColumn();
        $this->assertEquals(0, $count);
    }

    public function testTopicUsageCount(): void
    {
        $row = $this->db->query("
            SELECT t.name, COUNT(c.CourseID) as course_count
            FROM topics t
            LEFT JOIN courses c ON c.topic_id = t.id
            GROUP BY t.id
            HAVING course_count > 0
        ")->fetch();

        $this->assertNotFalse($row);
        $this->assertGreaterThan(0, (int)$row['course_count']);
    }

    // --- Audiences ---

    public function testAudiencesSeeded(): void
    {
        $count = (int)$this->db->query("SELECT COUNT(*) FROM audiences")->fetchColumn();
        $this->assertGreaterThanOrEqual(4, $count);
    }

    public function testCreateAudience(): void
    {
        $stmt = $this->db->prepare("INSERT INTO audiences (name, slug, display_order) VALUES (?, ?, ?)");
        $stmt->execute(['New Hires', 'new-hires', 10]);

        $row = $this->db->query("SELECT * FROM audiences WHERE name = 'New Hires'")->fetch();
        $this->assertNotFalse($row);
    }

    public function testAudienceNameUnique(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO audiences (name) VALUES ('All Employees')");
    }

    public function testUpdateAudience(): void
    {
        $this->db->exec("UPDATE audiences SET display_order = 99 WHERE name = 'Executive'");

        $row = $this->db->query("SELECT display_order FROM audiences WHERE name = 'Executive'")->fetch();
        $this->assertEquals(99, (int)$row['display_order']);
    }

    // --- Delivery Methods ---

    public function testDeliveryMethodsSeeded(): void
    {
        $count = (int)$this->db->query("SELECT COUNT(*) FROM delivery_methods")->fetchColumn();
        $this->assertGreaterThanOrEqual(5, $count);
    }

    public function testCreateDeliveryMethod(): void
    {
        $stmt = $this->db->prepare("INSERT INTO delivery_methods (name, slug, display_order) VALUES (?, ?, ?)");
        $stmt->execute(['Podcast', 'podcast', 20]);

        $row = $this->db->query("SELECT * FROM delivery_methods WHERE name = 'Podcast'")->fetch();
        $this->assertNotFalse($row);
    }

    public function testDeliveryMethodNameUnique(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO delivery_methods (name) VALUES ('Classroom')");
    }

    // --- Course FK relationships ---

    public function testCourseForeignKeyToTopic(): void
    {
        $row = $this->db->query("
            SELECT c.CourseName, t.name as topic_name
            FROM courses c
            JOIN topics t ON c.topic_id = t.id
            WHERE c.CourseID = 'COURSE001'
        ")->fetch();

        $this->assertNotFalse($row);
        $this->assertEquals('Leadership', $row['topic_name']);
    }

    public function testCourseForeignKeyToAudience(): void
    {
        $row = $this->db->query("
            SELECT c.CourseName, a.name as audience_name
            FROM courses c
            JOIN audiences a ON c.audience_id = a.id
            WHERE c.CourseID = 'COURSE001'
        ")->fetch();

        $this->assertNotFalse($row);
        $this->assertEquals('All Employees', $row['audience_name']);
    }

    // --- Audit triggers ---

    public function testTopicAuditTriggerOnInsert(): void
    {
        $this->db->exec("INSERT INTO topics (name, slug) VALUES ('Audit Test Topic', 'audit-test')");

        $log = $this->db->query("
            SELECT * FROM audit_log WHERE entity_type = 'topics' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $this->assertNotFalse($log);
        $this->assertEquals('topics.inserted', $log['event_type']);
        $this->assertStringContainsString('Audit Test Topic', $log['context_json']);
    }

    public function testTopicAuditTriggerOnUpdate(): void
    {
        $this->db->exec("INSERT INTO topics (name, slug) VALUES ('Update Me', 'update-me')");
        $this->db->exec("UPDATE topics SET name = 'Updated Name' WHERE slug = 'update-me'");

        $log = $this->db->query("
            SELECT * FROM audit_log WHERE entity_type = 'topics' AND action = 'update'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $this->assertNotFalse($log);
        $this->assertNotNull($log['changes_json']);
    }

    public function testAudienceAuditTriggerOnInsert(): void
    {
        $this->db->exec("INSERT INTO audiences (name, slug) VALUES ('Audit Audience', 'audit-aud')");

        $log = $this->db->query("
            SELECT * FROM audit_log WHERE entity_type = 'audiences' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $this->assertNotFalse($log);
        $this->assertEquals('audiences.inserted', $log['event_type']);
    }

    public function testDeliveryMethodAuditTriggerOnDelete(): void
    {
        $this->db->exec("INSERT INTO delivery_methods (name, slug) VALUES ('Delete Me DM', 'delete-dm')");
        $this->db->exec("DELETE FROM delivery_methods WHERE slug = 'delete-dm'");

        $log = $this->db->query("
            SELECT * FROM audit_log WHERE entity_type = 'delivery_methods' AND action = 'delete'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $this->assertNotFalse($log);
        $this->assertEquals('delivery_methods.deleted', $log['event_type']);
    }

    // --- Display order ---

    public function testTopicsOrderedByDisplayOrder(): void
    {
        $rows = $this->db->query("SELECT display_order FROM topics ORDER BY display_order ASC, name ASC")->fetchAll();
        $orders = array_column($rows, 'display_order');

        for ($i = 1; $i < count($orders); $i++) {
            $this->assertGreaterThanOrEqual((int)$orders[$i - 1], (int)$orders[$i]);
        }
    }

    // --- Platform CRUD ---

    public function testCreatePlatform(): void
    {
        $this->db->prepare("INSERT INTO platforms (id, name, slug, display_order) VALUES (?, ?, ?, ?)")
            ->execute(['test-platform', 'Test Platform', 'test-platform', 10]);
        $row = $this->db->query("SELECT * FROM platforms WHERE id = 'test-platform'")->fetch();
        $this->assertNotFalse($row);
        $this->assertEquals('Test Platform', $row['name']);
        $this->assertEquals(10, (int) $row['display_order']);
    }

    public function testPlatformNameUnique(): void
    {
        $this->db->prepare("INSERT INTO platforms (id, name) VALUES (?, ?)")
            ->execute(['plat-a', 'Unique Platform']);

        $this->expectException(\PDOException::class);
        $this->db->prepare("INSERT INTO platforms (id, name) VALUES (?, ?)")
            ->execute(['plat-b', 'Unique Platform']);
    }

    public function testUpdatePlatform(): void
    {
        $this->db->prepare("INSERT INTO platforms (id, name, link) VALUES (?, ?, ?)")
            ->execute(['update-me', 'Old Name', 'https://old.example.com']);

        $this->db->prepare("UPDATE platforms SET name = ?, link = ? WHERE id = ?")
            ->execute(['New Name', 'https://new.example.com', 'update-me']);

        $row = $this->db->query("SELECT * FROM platforms WHERE id = 'update-me'")->fetch();
        $this->assertEquals('New Name', $row['name']);
        $this->assertEquals('https://new.example.com', $row['link']);
    }

    public function testDeletePlatformNotInUse(): void
    {
        $this->db->prepare("INSERT INTO platforms (id, name) VALUES (?, ?)")
            ->execute(['unused-plat', 'Unused Platform']);

        $this->db->exec("DELETE FROM platforms WHERE id = 'unused-plat'");
        $count = (int) $this->db->query("SELECT COUNT(*) FROM platforms WHERE id = 'unused-plat'")->fetchColumn();
        $this->assertEquals(0, $count);
    }

    public function testPlatformUsageCount(): void
    {
        $this->db->prepare("INSERT INTO platforms (id, name) VALUES (?, ?)")
            ->execute(['used-plat', 'Used Platform']);
        $this->db->exec("INSERT INTO courses (CourseID, CourseName, Platform) VALUES ('PLAT-TEST', 'Platform Test Course', 'used-plat')");

        $count = (int) $this->db->query("SELECT COUNT(*) FROM courses WHERE Platform = 'used-plat'")->fetchColumn();
        $this->assertGreaterThan(0, $count);
    }

    public function testPlatformAuditTriggerOnInsert(): void
    {
        $this->db->prepare("INSERT INTO platforms (id, name, slug, display_order) VALUES (?, ?, ?, ?)")
            ->execute(['audit-plat', 'Audit Platform', 'audit-plat', 5]);

        $log = $this->db->query("
            SELECT * FROM audit_log WHERE entity_type = 'platforms' AND action = 'insert'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $this->assertNotFalse($log);
        $this->assertEquals('platforms.inserted', $log['event_type']);
        $context = json_decode($log['context_json'], true);
        $this->assertEquals('Audit Platform', $context['name']);
        $this->assertEquals('audit-plat', $context['slug']);
        $this->assertEquals(5, $context['display_order']);
    }

    public function testPlatformAuditTriggerOnUpdate(): void
    {
        $this->db->prepare("INSERT INTO platforms (id, name) VALUES (?, ?)")
            ->execute(['upd-audit', 'Before']);
        $this->db->prepare("UPDATE platforms SET name = ? WHERE id = ?")
            ->execute(['After', 'upd-audit']);

        $log = $this->db->query("
            SELECT * FROM audit_log WHERE entity_type = 'platforms' AND action = 'update'
            ORDER BY id DESC LIMIT 1
        ")->fetch();

        $this->assertNotFalse($log);
        $changes = json_decode($log['changes_json'], true);
        $this->assertEquals('Before', $changes['name']['old']);
        $this->assertEquals('After', $changes['name']['new']);
    }
}
