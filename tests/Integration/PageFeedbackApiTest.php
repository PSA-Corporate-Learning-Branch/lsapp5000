<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class PageFeedbackApiTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testCreateFeedbackThreadViaJsonApi(): void
    {
        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'create'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST001',
                'HTTP_X_CSRF_TOKEN' => 'feedback-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'feedback-csrf'],
            [],
            'POST',
            json_encode([
                'page_url' => 'https://example.test/lsapp/index.php',
                'page_path' => '/lsapp/index.php',
                'page_title' => 'Dashboard',
                'selector' => '.week-card',
                'selector_text' => 'Week at a Glance',
                'x' => 100,
                'y' => 120,
                'viewport_width' => 1280,
                'viewport_height' => 800,
                'note_title' => 'Calendar collision',
                'note_body' => 'The week card wraps badly.',
                'priority' => 'high',
            ])
        );
        $body = json_decode($response['body'], true);
        $row = $this->db->query("SELECT note_title, page_path, priority FROM page_feedback_threads ORDER BY id DESC LIMIT 1")->fetch();

        $this->assertPageRenders($response, 201);
        $this->assertTrue($body['ok'] ?? false);
        $this->assertSame('Calendar collision', $row['note_title'] ?? null);
        $this->assertSame('/index.php', $row['page_path'] ?? null);
        $this->assertSame('high', $row['priority'] ?? null);
    }

    public function testListReturnsOnlyThreadsForRequestedPage(): void
    {
        $this->db->exec("
            INSERT INTO page_feedback_threads (page_url, page_path, note_body, priority, status, visibility, created_by)
            VALUES
            ('https://example.test/lsapp/index.php', '/index.php', 'Dashboard issue', 'normal', 'backlog', 'internal', 'TEST001'),
            ('https://example.test/lsapp/courses.php', '/courses.php', 'Course issue', 'normal', 'backlog', 'internal', 'TEST001')
        ");

        $response = $this->requestPage('feedback/api.php', [
            'action' => 'list',
            'page_path' => '/index.php',
        ]);
        $body = json_decode($response['body'], true);

        $this->assertPageRenders($response);
        $this->assertCount(1, $body['threads'] ?? []);
        $this->assertSame('/index.php', $body['threads'][0]['page_path'] ?? null);
    }

    public function testCommentEndpointPersistsComment(): void
    {
        $this->db->exec("
            INSERT INTO page_feedback_threads (page_url, page_path, note_body, priority, status, visibility, created_by)
            VALUES ('https://example.test/lsapp/index.php', '/index.php', 'Dashboard issue', 'normal', 'backlog', 'internal', 'TEST001')
        ");
        $threadId = (int)$this->db->lastInsertId();

        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'comment'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST001',
                'HTTP_X_CSRF_TOKEN' => 'comment-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'comment-csrf'],
            [],
            'POST',
            json_encode([
                'thread_id' => $threadId,
                'body' => 'Confirmed in Firefox.',
            ])
        );
        $body = json_decode($response['body'], true);
        $count = $this->db->query("SELECT COUNT(*) FROM page_feedback_comments WHERE thread_id = {$threadId}")->fetchColumn();

        $this->assertPageRenders($response);
        $this->assertTrue($body['ok'] ?? false);
        $this->assertSame('1', (string)$count);
    }

    public function testStatusEndpointRequiresModerator(): void
    {
        $this->db->exec("
            INSERT INTO page_feedback_threads (page_url, page_path, note_body, priority, status, visibility, created_by)
            VALUES ('https://example.test/lsapp/index.php', '/index.php', 'Dashboard issue', 'normal', 'backlog', 'internal', 'TEST001')
        ");
        $threadId = (int)$this->db->lastInsertId();

        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'status'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST001',
                'HTTP_X_CSRF_TOKEN' => 'status-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'status-csrf'],
            [],
            'POST',
            json_encode([
                'thread_id' => $threadId,
                'status' => 'in_progress',
            ])
        );
        $body = json_decode($response['body'], true);

        $this->assertSame(403, $response['status']);
        $this->assertSame('Feedback moderation is not allowed.', $body['error'] ?? null);
    }

    public function testPreviewReturnsHydratedPayload(): void
    {
        $this->db->exec("
            INSERT INTO page_feedback_threads (page_url, page_path, note_title, note_body, priority, status, visibility, created_by)
            VALUES ('https://example.test/lsapp/index.php', '/index.php',
                    'Wrap issue', 'The card text collides on smaller screens.',
                    'high', 'backlog', 'internal', 'TEST001')
        ");
        $threadId = (int)$this->db->lastInsertId();
        $this->db->prepare("
            INSERT INTO page_feedback_comments (thread_id, body, created_by) VALUES (?, ?, 'TEST002')
        ")->execute([$threadId, 'Reproduced.']);

        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'preview', 'id' => (string)$threadId]
        );
        $body = json_decode($response['body'], true);

        $this->assertPageRenders($response);
        $this->assertTrue($body['ok'] ?? false);
        $preview = $body['preview'] ?? [];
        $this->assertSame($threadId, (int)$preview['id']);
        $this->assertSame('Wrap issue', $preview['note_title']);
        $this->assertStringContainsString('card text collides', $preview['note_body_excerpt']);
        $this->assertSame('high', $preview['priority']);
        $this->assertSame('backlog', $preview['status']);
        $this->assertSame(1, (int)$preview['comment_count']);
        $this->assertSame(0, (int)$preview['attachment_count']);
        $this->assertNull($preview['first_image_attachment']);
    }

    public function testPreviewReturns404OnMissingThread(): void
    {
        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'preview', 'id' => '999999']
        );
        $body = json_decode($response['body'], true);

        $this->assertSame(404, $response['status']);
        $this->assertSame('Feedback thread not found.', $body['error'] ?? null);
    }

    public function testDeleteThreadRequiresModerator(): void
    {
        $this->db->exec("
            INSERT INTO page_feedback_threads (page_url, page_path, note_body, priority, status, visibility, created_by)
            VALUES ('https://example.test/lsapp/index.php', '/index.php', 'Dashboard issue', 'normal', 'backlog', 'internal', 'TEST001')
        ");
        $threadId = (int)$this->db->lastInsertId();

        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'delete_thread'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST001',
                'HTTP_X_CSRF_TOKEN' => 'delete-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'delete-csrf'],
            [],
            'POST',
            json_encode(['thread_id' => $threadId])
        );

        $this->assertSame(403, $response['status']);
        $still = (int)$this->db->query("SELECT COUNT(*) FROM page_feedback_threads WHERE id = $threadId")->fetchColumn();
        $this->assertSame(1, $still);
    }

    public function testDeleteThreadAsModeratorRemovesRow(): void
    {
        $this->db->exec("
            INSERT INTO page_feedback_threads (page_url, page_path, note_body, priority, status, visibility, created_by)
            VALUES ('https://example.test/lsapp/index.php', '/index.php', 'Dashboard issue', 'normal', 'backlog', 'internal', 'TEST001')
        ");
        $threadId = (int)$this->db->lastInsertId();

        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'delete_thread'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'delete-csrf-admin',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'delete-csrf-admin'],
            [],
            'POST',
            json_encode(['thread_id' => $threadId])
        );
        $body = json_decode($response['body'], true);

        $this->assertPageRenders($response);
        $this->assertTrue($body['ok'] ?? false);
        $this->assertSame($threadId, (int)$body['deleted_thread_id']);
        $remaining = (int)$this->db->query("SELECT COUNT(*) FROM page_feedback_threads WHERE id = $threadId")->fetchColumn();
        $this->assertSame(0, $remaining);
    }

    public function testSyncThreadRequiresModerator(): void
    {
        $this->db->exec("
            INSERT INTO page_feedback_threads (page_url, page_path, note_body, priority, status, visibility, created_by)
            VALUES ('https://example.test/lsapp/index.php', '/index.php', 'Dashboard issue', 'normal', 'backlog', 'internal', 'TEST001')
        ");
        $threadId = (int)$this->db->lastInsertId();

        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'sync_thread'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST001',
                'HTTP_X_CSRF_TOKEN' => 'sync-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'sync-csrf'],
            [],
            'POST',
            json_encode(['thread_id' => $threadId])
        );
        $body = json_decode($response['body'], true);

        $this->assertSame(403, $response['status']);
        $this->assertSame('Feedback sync is not allowed.', $body['error'] ?? null);
    }

    public function testSyncThreadReturnsConflictWhenDisabled(): void
    {
        $this->db->exec("
            INSERT INTO page_feedback_threads (page_url, page_path, note_body, priority, status, visibility, created_by)
            VALUES ('https://example.test/lsapp/index.php', '/index.php', 'Dashboard issue', 'normal', 'backlog', 'internal', 'TEST001')
        ");
        $threadId = (int)$this->db->lastInsertId();

        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'sync_thread'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'sync-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'sync-csrf'],
            [],
            'POST',
            json_encode(['thread_id' => $threadId])
        );
        $body = json_decode($response['body'], true);

        $this->assertSame(409, $response['status']);
        $this->assertSame('disabled', $body['error'] ?? null);
    }

    public function testModeratorCanUpdateStatus(): void
    {
        $this->db->exec("
            INSERT INTO page_feedback_threads (page_url, page_path, note_body, priority, status, visibility, created_by)
            VALUES ('https://example.test/lsapp/index.php', '/index.php', 'Dashboard issue', 'normal', 'backlog', 'internal', 'TEST001')
        ");
        $threadId = (int)$this->db->lastInsertId();

        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'status'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'status-admin-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'status-admin-csrf'],
            [],
            'POST',
            json_encode([
                'thread_id' => $threadId,
                'status' => 'archived',
            ])
        );
        $body = json_decode($response['body'], true);
        $row = $this->db->query("SELECT status, resolved_by FROM page_feedback_threads WHERE id = {$threadId}")->fetch();

        $this->assertPageRenders($response);
        $this->assertTrue($body['ok'] ?? false);
        $this->assertSame('archived', $row['status'] ?? null);
        $this->assertSame('TEST002', $row['resolved_by'] ?? null);
    }
}
