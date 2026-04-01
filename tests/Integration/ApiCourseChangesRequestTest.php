<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class ApiCourseChangesRequestTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, description, scope, progress, created_by, modified_by)
            VALUES ('CHG-EXISTING-20260401', 'COURSE001', 'Content Update', 'Initial description', 'Minor', 'Not Started', 'TEST001', 'TEST001')
        ");
        $this->db->exec("
            INSERT INTO courses_changes_comments (changeid, comment, created_by)
            VALUES ('CHG-EXISTING-20260401', 'Existing comment', 'TEST001')
        ");
        $this->db->exec("
            INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by)
            VALUES ('CHG-EXISTING-20260401', 'progress', 'Not Started', 'In Progress', 'TEST002')
        ");
        $this->db->exec("
            INSERT INTO courses_changes_links (changeid, url, description)
            VALUES ('CHG-EXISTING-20260401', 'https://example.com/change', 'Reference link')
        ");
    }

    public function testCreateChangeViaJsonPostReturnsGeneratedIdAndPersistsRecord(): void
    {
        $response = $this->requestPage(
            'api/course-changes.php',
            [],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST001',
                'HTTP_X_CSRF_TOKEN' => 'change-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'change-csrf'],
            [],
            'POST',
            json_encode([
                'courseid' => 'COURSE002',
                'category' => 'Schedule Change',
                'description' => 'Need to move delivery date',
                'scope' => 'Moderate',
                'urgent' => 1,
                'progress' => 'In Progress',
            ])
        );
        $body = json_decode($response['body'], true);
        $change = $body['data'] ?? [];

        $stored = $this->db->prepare("
            SELECT courseid, category, description, scope, urgent, progress, created_by, modified_by
            FROM courses_changes WHERE changeid = ?
        ");
        $stored->execute([$change['changeid'] ?? '']);
        $row = $stored->fetch();

        $this->assertSame(200, $response['status']);
        $this->assertMatchesRegularExpression('/^CHG-[A-F0-9]{8}-\d{8}$/', $change['changeid'] ?? '');
        $this->assertSame('COURSE002', $row['courseid'] ?? null);
        $this->assertSame('Schedule Change', $row['category'] ?? null);
        $this->assertSame('Need to move delivery date', $row['description'] ?? null);
        $this->assertSame('Moderate', $row['scope'] ?? null);
        $this->assertSame(1, (int)($row['urgent'] ?? 0));
        $this->assertSame('In Progress', $row['progress'] ?? null);
        $this->assertSame('TEST001', $row['created_by'] ?? null);
    }

    public function testAddCommentViaJsonPostCreatesCommentRecord(): void
    {
        $response = $this->requestPage(
            'api/course-changes.php',
            ['id' => 'CHG-EXISTING-20260401', 'sub' => 'comments'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'comment-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'comment-csrf'],
            [],
            'POST',
            json_encode([
                'comment' => 'Adding review notes',
            ])
        );
        $body = json_decode($response['body'], true);

        $comment = $this->db->query("
            SELECT comment, created_by
            FROM courses_changes_comments
            WHERE changeid = 'CHG-EXISTING-20260401'
            ORDER BY id DESC
            LIMIT 1
        ")->fetch();

        $this->assertSame(201, $response['status']);
        $this->assertSame('Adding review notes', $body['data']['comment'] ?? null);
        $this->assertSame('Adding review notes', $comment['comment'] ?? null);
        $this->assertSame('TEST002', $comment['created_by'] ?? null);
    }

    public function testUpdateChangeViaJsonPatchUpdatesMutableFields(): void
    {
        $response = $this->requestPage(
            'api/course-changes.php',
            ['id' => 'CHG-EXISTING-20260401'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'patch-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'patch-csrf'],
            [],
            'PATCH',
            json_encode([
                'description' => 'Updated description',
                'progress' => 'Completed',
                'assign_to' => 'TEST002',
                'crm_ticket_reference' => 'CRM-123',
            ])
        );
        $body = json_decode($response['body'], true);

        $row = $this->db->query("
            SELECT description, progress, assign_to, crm_ticket_reference, modified_by
            FROM courses_changes
            WHERE changeid = 'CHG-EXISTING-20260401'
        ")->fetch();

        $this->assertSame(200, $response['status']);
        $this->assertSame('Updated description', $body['data']['description'] ?? null);
        $this->assertSame('Completed', $row['progress'] ?? null);
        $this->assertSame('TEST002', $row['assign_to'] ?? null);
        $this->assertSame('CRM-123', $row['crm_ticket_reference'] ?? null);
        $this->assertSame('TEST002', $row['modified_by'] ?? null);
    }

    public function testGetSubResourceReturnsOnlyRequestedCollection(): void
    {
        $response = $this->requestPage(
            'api/course-changes.php',
            ['id' => 'CHG-EXISTING-20260401', 'sub' => 'comments'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );
        $body = json_decode($response['body'], true);
        $rows = $body['data'] ?? [];

        $this->assertSame(200, $response['status']);
        $this->assertCount(1, $rows);
        $this->assertSame('Existing comment', $rows[0]['comment'] ?? null);
        $this->assertArrayNotHasKey('timeline', $rows[0] ?? []);
    }
}
