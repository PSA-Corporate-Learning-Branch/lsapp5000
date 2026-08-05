<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class PageFeedbackRenderingTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    private function insertThread(string $title = 'Calendar overlap', string $body = 'The week card wraps badly.', string $createdBy = 'TEST001'): int
    {
        $this->db->exec("
            INSERT INTO page_feedback_threads (page_url, page_path, page_title, note_title, note_body, priority, status, visibility, created_by)
            VALUES ('https://example.test/lsapp/index.php', '/index.php', 'Dashboard', '$title', '$body', 'high', 'backlog', 'internal', '$createdBy')
        ");
        return (int)$this->db->lastInsertId();
    }

    public function testAuthenticatedPageRendersFeedbackLauncher(): void
    {
        $html = $this->renderPage('index.php');

        $this->assertStringContainsString('pageFeedbackLauncher', $html);
        $this->assertStringContainsString('pageFeedbackPanel', $html);
        $this->assertStringContainsString('/feedback/index.php', $html);
    }

    public function testFeedbackLauncherShowsPausedStateWhenIntakeClosed(): void
    {
        $this->db->exec("
            INSERT INTO app_settings (key, value) VALUES ('page_feedback_accepting_new', '0')
        ");

        $html = $this->renderPage('index.php');

        $this->assertStringContainsString('page-feedback-launcher-paused', $html);
        $this->assertStringContainsString('aria-disabled="true"', $html);
    }

    public function testFeedbackDashboardRendersEmptyState(): void
    {
        $html = $this->renderPage('feedback/index.php');

        $this->assertStringContainsString('<title>Page Feedback', $html);
        $this->assertStringContainsString('kanbanBoard', $html);
    }

    public function testFeedbackDashboardRendersThreadInKanbanColumn(): void
    {
        $this->insertThread();

        $html = $this->renderPage('feedback/index.php');

        $this->assertStringContainsString('<title>Page Feedback', $html);
        $this->assertStringContainsString('Calendar overlap', $html);
        $this->assertStringContainsString('kanban-card', $html);
        $this->assertStringContainsString('/index.php', $html);
    }

    public function testFeedbackDashboardTableViewRendersThreadRows(): void
    {
        $this->insertThread();

        $html = $this->renderPage('feedback/index.php', ['view' => 'table']);

        $this->assertStringContainsString('<title>Page Feedback', $html);
        $this->assertStringContainsString('Calendar overlap', $html);
        $this->assertStringContainsString('<table', $html);
    }

    public function testFeedbackThreadPageRendersThreadAndComments(): void
    {
        $threadId = $this->insertThread();
        $this->db->exec("
            INSERT INTO page_feedback_comments (thread_id, body, created_by)
            VALUES ({$threadId}, 'Confirmed in Firefox.', 'TEST002')
        ");

        $html = $this->renderPage('feedback/thread.php', ['id' => (string)$threadId]);

        $this->assertStringContainsString('Calendar overlap', $html);
        $this->assertStringContainsString('The week card wraps badly.', $html);
        $this->assertStringContainsString('Confirmed in Firefox.', $html);
        $this->assertStringContainsString('breadcrumb', $html);
        $this->assertStringContainsString('Comments', $html);
    }

    public function testFeedbackThreadShowsModeratorControlsForAdmin(): void
    {
        $threadId = $this->insertThread();

        $html = $this->renderPage(
            'feedback/thread.php',
            ['id' => (string)$threadId],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertStringContainsString('feedbackStatus', $html);
        $this->assertStringContainsString('Danger zone', $html);
    }

    public function testFeedbackThreadHidesModeratorControlsForRegularUser(): void
    {
        $threadId = $this->insertThread();

        $html = $this->renderPage(
            'feedback/thread.php',
            ['id' => (string)$threadId],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertStringNotContainsString('feedbackStatus', $html);
        $this->assertStringNotContainsString('Danger zone', $html);
    }

    public function testFeedbackThreadRendersMultipleCommentsInOrder(): void
    {
        $threadId = $this->insertThread();
        $this->db->exec("
            INSERT INTO page_feedback_comments (thread_id, body, created_by, created_at)
            VALUES ({$threadId}, 'First comment.', 'TEST001', '2026-01-01 10:00:00')
        ");
        $this->db->exec("
            INSERT INTO page_feedback_comments (thread_id, body, created_by, created_at)
            VALUES ({$threadId}, 'Second comment.', 'TEST002', '2026-01-01 11:00:00')
        ");

        $html = $this->renderPage('feedback/thread.php', ['id' => (string)$threadId]);

        $this->assertStringContainsString('First comment.', $html);
        $this->assertStringContainsString('Second comment.', $html);
        $firstPos = strpos($html, 'First comment.');
        $secondPos = strpos($html, 'Second comment.');
        $this->assertLessThan($secondPos, $firstPos, 'Comments should render in chronological order');
    }

    public function testFeedbackThreadRendersCommentFormForAuthenticatedUser(): void
    {
        $threadId = $this->insertThread();

        $html = $this->renderPage('feedback/thread.php', ['id' => (string)$threadId]);

        $this->assertStringContainsString('feedbackCommentBody', $html);
    }

    public function testFeedbackThreadReturns404ForMissingThread(): void
    {
        $response = $this->requestPage('feedback/thread.php', ['id' => '99999']);

        $this->assertSame(404, $response['status']);
    }
}
