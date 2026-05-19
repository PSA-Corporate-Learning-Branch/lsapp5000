<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class PageFeedbackRenderingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testAuthenticatedPageRendersFeedbackLauncher(): void
    {
        $html = $this->renderPage('index.php');

        $this->assertStringContainsString('pageFeedbackLauncher', $html);
        $this->assertStringContainsString('/feedback/index.php', $html);
    }

    public function testFeedbackDashboardRendersThreadRows(): void
    {
        $this->db->exec("
            INSERT INTO page_feedback_threads (page_url, page_path, page_title, note_title, note_body, priority, status, visibility, created_by)
            VALUES ('https://example.test/lsapp/index.php', '/index.php', 'Dashboard', 'Calendar overlap', 'The week card wraps badly.', 'high', 'backlog', 'internal', 'TEST001')
        ");

        $html = $this->renderPage('feedback/index.php');

        $this->assertStringContainsString('<title>Page Feedback', $html);
        $this->assertStringContainsString('Calendar overlap', $html);
        $this->assertStringContainsString('/index.php', $html);
    }

    public function testFeedbackThreadPageRendersThreadAndComments(): void
    {
        $this->db->exec("
            INSERT INTO page_feedback_threads (page_url, page_path, page_title, note_title, note_body, priority, status, visibility, created_by)
            VALUES ('https://example.test/lsapp/index.php', '/index.php', 'Dashboard', 'Calendar overlap', 'The week card wraps badly.', 'high', 'backlog', 'internal', 'TEST001')
        ");
        $threadId = (int)$this->db->lastInsertId();
        $this->db->exec("
            INSERT INTO page_feedback_comments (thread_id, body, created_by)
            VALUES ({$threadId}, 'Confirmed in Firefox.', 'TEST002')
        ");

        $html = $this->renderPage('feedback/thread.php', ['id' => (string)$threadId]);

        $this->assertStringContainsString('Calendar overlap', $html);
        $this->assertStringContainsString('The week card wraps badly.', $html);
        $this->assertStringContainsString('Confirmed in Firefox.', $html);
    }
}
