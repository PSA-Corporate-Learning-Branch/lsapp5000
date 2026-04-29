<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class PageFeedbackServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/page_feedback_service.php';
    }

    public function testCreateThreadPersistsAnchorMetadata(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/lsapp/index.php',
            'page_title' => 'Dashboard',
            'selector' => '.week-card',
            'selector_text' => 'Week at a Glance',
            'selector_hash' => 'hash123',
            'anchor_text_before' => 'Corporate Learning Branch',
            'anchor_text_after' => 'Team members',
            'x' => 200,
            'y' => 350,
            'viewport_width' => 1440,
            'viewport_height' => 900,
            'scroll_x' => 0,
            'scroll_y' => 420,
            'note_title' => 'Wrap issue',
            'note_body' => 'The card text collides on smaller screens.',
            'priority' => 'high',
        ], 'TEST001');

        $row = $this->db->query("SELECT * FROM page_feedback_threads WHERE id = " . (int)$thread['id'])->fetch();

        $this->assertSame('/index.php', $thread['page_path']);
        $this->assertSame('Wrap issue', $row['note_title'] ?? null);
        $this->assertSame('high', $row['priority'] ?? null);
        $this->assertSame('.week-card', $row['selector'] ?? null);
        $this->assertSame(200, (int)($row['x'] ?? 0));
        $this->assertSame(420, (int)($row['scroll_y'] ?? 0));
    }

    public function testNormalizePagePathPreservesTabQueryParam(): void
    {
        $this->assertSame('/classes.php?tab=calendar', normalizePageFeedbackPath('/classes.php?tab=calendar'));
        $this->assertSame('/classes.php?tab=calendar', normalizePageFeedbackPath('/lsapp/classes.php?tab=calendar'));
        $this->assertSame(
            '/classes.php?tab=calendar',
            normalizePageFeedbackPath('/classes.php?tab=calendar&foo=bar')
        );
        $this->assertSame('/classes.php', normalizePageFeedbackPath('/classes.php?foo=bar'));
        $this->assertSame('/classes.php', normalizePageFeedbackPath('/classes.php'));
    }

    public function testNormalizePagePathRejectsBadTabValue(): void
    {
        // Anything outside [A-Za-z0-9_-] for the tab value is dropped silently.
        $this->assertSame('/classes.php', normalizePageFeedbackPath('/classes.php?tab=../etc/passwd'));
        $this->assertSame('/classes.php', normalizePageFeedbackPath('/classes.php?tab='));
    }

    public function testCreateThreadStoresTabScopedPath(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/classes.php?tab=calendar',
            'page_path' => '/classes.php?tab=calendar',
            'note_body' => 'Calendar tab issue',
        ], 'TEST001');

        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('/classes.php?tab=calendar', $reloaded['page_path']);

        $calendar = listPageFeedbackThreads($this->db, ['page_path' => '/classes.php?tab=calendar']);
        $past = listPageFeedbackThreads($this->db, ['page_path' => '/classes.php?tab=past']);
        $bare = listPageFeedbackThreads($this->db, ['page_path' => '/classes.php']);

        $this->assertCount(1, $calendar);
        $this->assertCount(0, $past);
        $this->assertCount(0, $bare);
    }

    public function testCreateThreadRejectsInvalidPriority(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Hello',
            'priority' => 'urgent-now',
        ], 'TEST001');
    }

    public function testCreateThreadRejectsEmptyBody(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => '   ',
        ], 'TEST001');
    }

    public function testListThreadsCanFilterByPagePath(): void
    {
        createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Dashboard issue',
        ], 'TEST001');
        createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/courses.php',
            'page_path' => '/courses.php',
            'note_body' => 'Course issue',
        ], 'TEST001');

        $threads = listPageFeedbackThreads($this->db, ['page_path' => '/index.php']);

        $this->assertCount(1, $threads);
        $this->assertSame('/index.php', $threads[0]['page_path']);
    }

    public function testAddCommentLinksToThread(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Dashboard issue',
        ], 'TEST001');

        $comment = addPageFeedbackComment($this->db, (int)$thread['id'], 'Confirmed in Firefox.', 'TEST002');
        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);

        $this->assertSame((int)$thread['id'], (int)$comment['thread_id']);
        $this->assertCount(1, $reloaded['comments']);
        $this->assertSame('Confirmed in Firefox.', $reloaded['comments'][0]['body']);
    }

    public function testDeleteThreadRemovesThreadAndComments(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Dashboard issue',
        ], 'TEST001');
        $threadId = (int)$thread['id'];
        addPageFeedbackComment($this->db, $threadId, 'Reproduced.', 'TEST002');
        addPageFeedbackComment($this->db, $threadId, 'Confirmed in Firefox.', 'TEST002');

        $deleted = deletePageFeedbackThread($this->db, $threadId);

        $this->assertTrue($deleted);
        $this->assertNull(getPageFeedbackThread($this->db, $threadId));
        $remainingComments = (int)$this->db->query(
            "SELECT COUNT(*) FROM page_feedback_comments WHERE thread_id = $threadId"
        )->fetchColumn();
        $this->assertSame(0, $remainingComments);
    }

    public function testDeleteThreadRejectsMissingThread(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        deletePageFeedbackThread($this->db, 999999);
    }

    public function testStatusTransitionSetsResolvedMetadata(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Dashboard issue',
        ], 'TEST001');

        $updated = setPageFeedbackStatus($this->db, (int)$thread['id'], 'resolved', 'TEST002');

        $this->assertSame('resolved', $updated['status']);
        $this->assertSame('TEST002', $updated['resolved_by']);
        $this->assertNotEmpty($updated['resolved_at']);
    }
}
