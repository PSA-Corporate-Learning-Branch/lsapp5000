<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class CourseChangesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testCreateChangeRequest(): void
    {
        $now = time();
        $stmt = $this->db->prepare("
            INSERT INTO courses_changes (changeid, courseid, category, description, scope, progress, created_by, date_created)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $result = $stmt->execute(['CHG-001', 'COURSE001', 'Content Update', 'Update slides', 'Minor', 'Not Started', 'TEST001', $now]);

        $this->assertTrue($result);

        $stmt = $this->db->prepare("SELECT * FROM courses_changes WHERE changeid = ?");
        $stmt->execute(['CHG-001']);
        $change = $stmt->fetch();

        $this->assertEquals('COURSE001', $change['courseid']);
        $this->assertEquals('Content Update', $change['category']);
        $this->assertEquals('Minor', $change['scope']);
        $this->assertEquals('Not Started', $change['progress']);
    }

    public function testScopeCheckConstraint(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, scope)
            VALUES ('CHG-BAD', 'COURSE001', 'Content Update', 'Invalid')
        ");
    }

    public function testUpdateChangeProgress(): void
    {
        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, scope, progress)
            VALUES ('CHG-UPD', 'COURSE001', 'Content Update', 'Minor', 'Not Started')
        ");

        $stmt = $this->db->prepare("UPDATE courses_changes SET progress = ?, modified_by = ? WHERE changeid = ?");
        $stmt->execute(['In Progress', 'TEST002', 'CHG-UPD']);

        $stmt = $this->db->prepare("SELECT progress, modified_by FROM courses_changes WHERE changeid = ?");
        $stmt->execute(['CHG-UPD']);
        $change = $stmt->fetch();

        $this->assertEquals('In Progress', $change['progress']);
        $this->assertEquals('TEST002', $change['modified_by']);
    }

    public function testDeleteChangeRequestCascadesComments(): void
    {
        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, scope)
            VALUES ('CHG-DEL', 'COURSE001', 'Content Update', 'Minor')
        ");
        $this->db->exec("
            INSERT INTO courses_changes_comments (changeid, comment, created_by)
            VALUES ('CHG-DEL', 'Test comment', 'TEST001')
        ");
        $this->db->exec("
            INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by)
            VALUES ('CHG-DEL', 'progress', 'Not Started', 'In Progress', 'TEST001')
        ");

        // Verify data exists
        $stmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM courses_changes_comments WHERE changeid = ?");
        $stmt->execute(['CHG-DEL']);
        $this->assertEquals(1, $stmt->fetch()['cnt']);

        // Delete the change request
        $this->db->exec("DELETE FROM courses_changes WHERE changeid = 'CHG-DEL'");

        // Comments should be cascade-deleted
        $stmt->execute(['CHG-DEL']);
        $this->assertEquals(0, $stmt->fetch()['cnt']);

        // Timeline should be cascade-deleted
        $stmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM courses_changes_timeline WHERE changeid = ?");
        $stmt->execute(['CHG-DEL']);
        $this->assertEquals(0, $stmt->fetch()['cnt']);
    }

    public function testAddCommentToChangeRequest(): void
    {
        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, scope)
            VALUES ('CHG-CMT', 'COURSE001', 'Content Update', 'Minor')
        ");

        $stmt = $this->db->prepare("
            INSERT INTO courses_changes_comments (changeid, comment, created_by)
            VALUES (?, ?, ?)
        ");
        $stmt->execute(['CHG-CMT', 'First comment', 'TEST001']);
        $stmt->execute(['CHG-CMT', 'Second comment', 'TEST002']);

        $stmt = $this->db->prepare("SELECT * FROM courses_changes_comments WHERE changeid = ? ORDER BY id");
        $stmt->execute(['CHG-CMT']);
        $comments = $stmt->fetchAll();

        $this->assertCount(2, $comments);
        $this->assertEquals('First comment', $comments[0]['comment']);
        $this->assertEquals('TEST001', $comments[0]['created_by']);
        $this->assertEquals('Second comment', $comments[1]['comment']);
    }

    public function testTimelineTracking(): void
    {
        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, scope)
            VALUES ('CHG-TL', 'COURSE001', 'Content Update', 'Minor')
        ");

        $stmt = $this->db->prepare("
            INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute(['CHG-TL', 'progress', 'Not Started', 'In Progress', 'TEST001']);
        $stmt->execute(['CHG-TL', 'scope', 'Minor', 'Major', 'TEST002']);

        $stmt = $this->db->prepare("SELECT * FROM courses_changes_timeline WHERE changeid = ? ORDER BY id");
        $stmt->execute(['CHG-TL']);
        $timeline = $stmt->fetchAll();

        $this->assertCount(2, $timeline);
        $this->assertEquals('progress', $timeline[0]['field']);
        $this->assertEquals('Not Started', $timeline[0]['previous_value']);
        $this->assertEquals('In Progress', $timeline[0]['new_value']);
    }

    public function testAddLinkToChangeRequest(): void
    {
        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, scope)
            VALUES ('CHG-LNK', 'COURSE001', 'Content Update', 'Minor')
        ");

        $stmt = $this->db->prepare("
            INSERT INTO courses_changes_links (changeid, url, description)
            VALUES (?, ?, ?)
        ");
        $stmt->execute(['CHG-LNK', 'https://example.com/doc', 'Reference document']);

        $stmt = $this->db->prepare("SELECT * FROM courses_changes_links WHERE changeid = ?");
        $stmt->execute(['CHG-LNK']);
        $link = $stmt->fetch();

        $this->assertEquals('https://example.com/doc', $link['url']);
        $this->assertEquals('Reference document', $link['description']);
    }

    public function testDefaultCategoriesExist(): void
    {
        $stmt = $this->db->query("SELECT * FROM courses_changes_categories ORDER BY sort_order");
        $categories = $stmt->fetchAll();

        $this->assertGreaterThanOrEqual(9, count($categories));

        $names = array_column($categories, 'category');
        $this->assertContains('Content Update', $names);
        $this->assertContains('Schedule Change', $names);
        $this->assertContains('Technical Issue', $names);
    }

    public function testCategoryUniqueConstraint(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO courses_changes_categories (category) VALUES ('Content Update')");
    }

    public function testFilterChangesByProgress(): void
    {
        $this->db->exec("INSERT INTO courses_changes (changeid, courseid, category, scope, progress) VALUES ('CHG-F1', 'COURSE001', 'Content Update', 'Minor', 'Not Started')");
        $this->db->exec("INSERT INTO courses_changes (changeid, courseid, category, scope, progress) VALUES ('CHG-F2', 'COURSE001', 'Schedule Change', 'Moderate', 'In Progress')");
        $this->db->exec("INSERT INTO courses_changes (changeid, courseid, category, scope, progress) VALUES ('CHG-F3', 'COURSE002', 'Content Update', 'Major', 'Completed')");

        $stmt = $this->db->prepare("SELECT * FROM courses_changes WHERE progress = ?");
        $stmt->execute(['In Progress']);
        $results = $stmt->fetchAll();

        $this->assertCount(1, $results);
        $this->assertEquals('CHG-F2', $results[0]['changeid']);
    }

    public function testChangeRequestForeignKeyToCourse(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, scope)
            VALUES ('CHG-FK', 'NONEXISTENT', 'Content Update', 'Minor')
        ");
    }
}
