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

    public function testCreateThreadPersistsAnchorOffsets(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Calendar tab issue',
            'selector' => '.week-card',
            'x' => 200, 'y' => 350,
            'anchor_offset_x' => 0.42,
            'anchor_offset_y' => 0.18,
        ], 'TEST001');

        $row = $this->db->query("SELECT anchor_offset_x, anchor_offset_y FROM page_feedback_threads WHERE id = " . (int)$thread['id'])->fetch();
        $this->assertEqualsWithDelta(0.42, (float)$row['anchor_offset_x'], 0.0001);
        $this->assertEqualsWithDelta(0.18, (float)$row['anchor_offset_y'], 0.0001);
    }

    public function testCreateThreadClampsAnchorOffsets(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'note',
            'anchor_offset_x' => -0.4,
            'anchor_offset_y' => 1.7,
        ], 'TEST001');

        $row = $this->db->query("SELECT anchor_offset_x, anchor_offset_y FROM page_feedback_threads WHERE id = " . (int)$thread['id'])->fetch();
        $this->assertSame(0.0, (float)$row['anchor_offset_x']);
        $this->assertSame(1.0, (float)$row['anchor_offset_y']);
    }

    public function testCreateThreadAcceptsNullAnchorOffsets(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'note',
        ], 'TEST001');

        $row = $this->db->query("SELECT anchor_offset_x, anchor_offset_y FROM page_feedback_threads WHERE id = " . (int)$thread['id'])->fetch();
        $this->assertNull($row['anchor_offset_x']);
        $this->assertNull($row['anchor_offset_y']);
    }

    public function testCreateThreadPersistsAnchorStrategiesAsJson(): void
    {
        $strategies = [
            'label' => ['text' => 'Open Access', 'offset' => [0.5, 0.7]],
            'fragment' => ['text' => 'Click here to copy the access code'],
        ];
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/course.php?id=1',
            'page_path' => '/course.php',
            'note_body' => 'Move this widget up please.',
            'anchor_strategies' => $strategies,
        ], 'TEST001');

        $row = $this->db->query("SELECT anchor_strategies FROM page_feedback_threads WHERE id = " . (int)$thread['id'])->fetch();
        $decoded = json_decode((string)$row['anchor_strategies'], true);
        $this->assertSame('Open Access', $decoded['label']['text']);
        $this->assertEqualsWithDelta(0.5, $decoded['label']['offset'][0], 0.0001);
        $this->assertEqualsWithDelta(0.7, $decoded['label']['offset'][1], 0.0001);
        $this->assertSame('Click here to copy the access code', $decoded['fragment']['text']);
    }

    public function testCreateThreadAcceptsAnchorStrategiesAsJsonString(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'note',
            'anchor_strategies' => '{"label":{"text":"Week at a Glance","offset":[0.1,0.2]}}',
        ], 'TEST001');

        $row = $this->db->query("SELECT anchor_strategies FROM page_feedback_threads WHERE id = " . (int)$thread['id'])->fetch();
        $decoded = json_decode((string)$row['anchor_strategies'], true);
        $this->assertSame('Week at a Glance', $decoded['label']['text']);
        $this->assertArrayNotHasKey('fragment', $decoded);
    }

    public function testCreateThreadDropsUnknownAnchorStrategyKeys(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'note',
            'anchor_strategies' => [
                'label' => ['text' => 'Header'],
                'mystery' => ['text' => 'discard me'],
            ],
        ], 'TEST001');

        $row = $this->db->query("SELECT anchor_strategies FROM page_feedback_threads WHERE id = " . (int)$thread['id'])->fetch();
        $decoded = json_decode((string)$row['anchor_strategies'], true);
        $this->assertSame(['label'], array_keys($decoded));
    }

    public function testCreateThreadStoresNullWhenAnchorStrategiesEmpty(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'note',
            'anchor_strategies' => ['label' => ['text' => '   ']],
        ], 'TEST001');

        $row = $this->db->query("SELECT anchor_strategies FROM page_feedback_threads WHERE id = " . (int)$thread['id'])->fetch();
        $this->assertNull($row['anchor_strategies']);
    }

    public function testCreateThreadPersistsSuggestedEditFields(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Wording is off — see proposed change.',
            'original_text' => 'Click here to start the review.',
            'proposed_text' => 'Click Start Review to begin.',
        ], 'TEST001');

        $row = $this->db->query("SELECT original_text, proposed_text FROM page_feedback_threads WHERE id = " . (int)$thread['id'])->fetch();
        $this->assertSame('Click here to start the review.', $row['original_text']);
        $this->assertSame('Click Start Review to begin.', $row['proposed_text']);
    }

    public function testCreateThreadRejectsUnchangedProposedText(): void
    {
        // A "suggested edit" with proposed_text identical to original_text
        // is a no-op — surface it as an InvalidArgumentException so the
        // user can't accidentally file an empty change request.
        $this->expectException(\InvalidArgumentException::class);
        createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => '',
            'original_text' => 'Click here to start.',
            'proposed_text' => 'Click here to start.',
        ], 'TEST001');
    }

    public function testCreateThreadAllowsEmptyProposedTextForDeletionSuggestion(): void
    {
        // Empty proposed_text alongside an original is a valid "delete this"
        // suggestion — the user is asking for the text to be removed.
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'This sentence is redundant; please remove.',
            'original_text' => 'As mentioned previously, this is important.',
            'proposed_text' => '',
        ], 'TEST001');

        $row = $this->db->query("SELECT original_text, proposed_text FROM page_feedback_threads WHERE id = " . (int)$thread['id'])->fetch();
        $this->assertSame('As mentioned previously, this is important.', $row['original_text']);
        $this->assertSame('', $row['proposed_text']);
    }

    public function testCreateThreadAllowsEmptyNoteBodyWhenSuggestedEditPresent(): void
    {
        // The pin's text-edit suggestion is itself the feedback —
        // explaining "why" is nice-to-have, not required.
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => '',
            'original_text' => 'Click here to start.',
            'proposed_text' => 'Click Start Review to begin.',
        ], 'TEST001');

        $row = $this->db->query("SELECT note_body, original_text FROM page_feedback_threads WHERE id = " . (int)$thread['id'])->fetch();
        $this->assertSame('', $row['note_body']);
        $this->assertSame('Click here to start.', $row['original_text']);
    }

    public function testCreateThreadDefaultsSuggestedEditFieldsToNullWhenOmitted(): void
    {
        // Existing pin flow (no text selection) leaves both columns NULL,
        // so the thread view / GitHub body can branch cleanly on presence.
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Plain pin without a suggested edit.',
        ], 'TEST001');

        $row = $this->db->query("SELECT original_text, proposed_text FROM page_feedback_threads WHERE id = " . (int)$thread['id'])->fetch();
        $this->assertNull($row['original_text']);
        $this->assertNull($row['proposed_text']);
    }

    public function testNormalizePagePathTreatsDirectoryAndIndexAsSamePage(): void
    {
        // Browsers see /lsapp/ and /lsapp/index.php as distinct pathnames,
        // but the dev router (and Apache's DirectoryIndex in prod) resolves
        // both to the same index.php. Pin lookups must converge so a pin
        // created via "Dashboard" (.../index.php) still resolves when the
        // user arrives via the brand link (.../).
        $this->assertSame('/index.php', normalizePageFeedbackPath('/lsapp/'));
        $this->assertSame('/index.php', normalizePageFeedbackPath('/lsapp/index.php'));
        $this->assertSame('/index.php', normalizePageFeedbackPath('/'));
        $this->assertSame('/course-changes/index.php', normalizePageFeedbackPath('/course-changes/'));
        $this->assertSame(
            '/course-changes/index.php',
            normalizePageFeedbackPath('/lsapp/course-changes/')
        );
        $this->assertSame(
            '/course-changes/index.php',
            normalizePageFeedbackPath('/course-changes/index.php')
        );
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

    public function testNormalizePagePathPreservesStepQueryParam(): void
    {
        // Wizards use ?step=N; each step gets its own pin scope.
        $this->assertSame(
            '/course-changes/create.php?step=2',
            normalizePageFeedbackPath('/course-changes/create.php?step=2')
        );
        $this->assertSame(
            '/course-changes/create.php?step=2',
            normalizePageFeedbackPath('/course-changes/create.php?courseid=ABC&step=2')
        );
        // Tab and step combine, in that order.
        $this->assertSame(
            '/foo.php?tab=alpha&step=3',
            normalizePageFeedbackPath('/foo.php?tab=alpha&step=3')
        );
        // Step is ignored on the documentation hub — path is the scope key.
        $this->assertSame(
            '/documentation/github-doc.php?path=docs/README.md',
            normalizePageFeedbackPath('/documentation/github-doc.php?path=docs/README.md&step=2')
        );
        // Bad step values are dropped silently.
        $this->assertSame('/foo.php', normalizePageFeedbackPath('/foo.php?step=../etc'));
        $this->assertSame('/foo.php', normalizePageFeedbackPath('/foo.php?step='));
    }

    public function testNormalizePagePathPreservesDocumentationPath(): void
    {
        $this->assertSame(
            '/documentation/github-doc.php?path=docs/guides/leave-calendar.md',
            normalizePageFeedbackPath('/documentation/github-doc.php?path=docs/guides/leave-calendar.md')
        );
        $this->assertSame(
            '/documentation/github-doc.php?path=docs/guides/leave-calendar.md',
            normalizePageFeedbackPath('/lsapp/documentation/github-doc.php?path=docs/guides/leave-calendar.md')
        );
        $this->assertSame(
            '/documentation/github-doc.php?path=docs/architecture/data-flow.md',
            normalizePageFeedbackPath('/documentation/github-doc.php?path=docs/architecture/data-flow.md&edit=1')
        );
        // Tab params on the doc hub are ignored — only `path` scopes pins there.
        $this->assertSame(
            '/documentation/github-doc.php?path=docs/README.md',
            normalizePageFeedbackPath('/documentation/github-doc.php?path=docs/README.md&tab=foo')
        );
    }

    public function testNormalizePagePathRejectsBadDocumentationPath(): void
    {
        // Path traversal, missing prefix, or wrong extension are dropped silently.
        $this->assertSame(
            '/documentation/github-doc.php',
            normalizePageFeedbackPath('/documentation/github-doc.php?path=../etc/passwd')
        );
        $this->assertSame(
            '/documentation/github-doc.php',
            normalizePageFeedbackPath('/documentation/github-doc.php?path=docs/foo.txt')
        );
        $this->assertSame(
            '/documentation/github-doc.php',
            normalizePageFeedbackPath('/documentation/github-doc.php?path=other/foo.md')
        );
        $this->assertSame(
            '/documentation/github-doc.php',
            normalizePageFeedbackPath('/documentation/github-doc.php?path=')
        );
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

    public function testListThreadsCanFilterBySyncStatus(): void
    {
        $a = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/x', 'page_path' => '/a.php', 'note_body' => 'a',
        ], 'TEST001');
        $b = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/x', 'page_path' => '/b.php', 'note_body' => 'b',
        ], 'TEST001');
        $c = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/x', 'page_path' => '/c.php', 'note_body' => 'c',
        ], 'TEST001');

        $this->db->prepare("UPDATE page_feedback_threads SET sync_status='synced' WHERE id=:id")
            ->execute([':id' => (int)$a['id']]);
        $this->db->prepare("UPDATE page_feedback_threads SET sync_status='error' WHERE id=:id")
            ->execute([':id' => (int)$b['id']]);
        $this->db->prepare("UPDATE page_feedback_threads SET sync_status='orphaned' WHERE id=:id")
            ->execute([':id' => (int)$c['id']]);

        $needSync = listPageFeedbackThreads($this->db, [
            'sync_status' => ['error', 'orphaned'],
        ]);
        $paths = array_column($needSync, 'page_path');
        sort($paths);
        $this->assertSame(['/b.php', '/c.php'], $paths);

        $singleString = listPageFeedbackThreads($this->db, ['sync_status' => 'synced']);
        $this->assertCount(1, $singleString);
        $this->assertSame('/a.php', $singleString[0]['page_path']);
    }

    public function testListThreadsRecentCommentsOrderingExcludesUncommented(): void
    {
        $older = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/x', 'page_path' => '/older.php', 'note_body' => 'older',
        ], 'TEST001');
        $newer = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/x', 'page_path' => '/newer.php', 'note_body' => 'newer',
        ], 'TEST001');
        createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/x', 'page_path' => '/lonely.php', 'note_body' => 'no comments',
        ], 'TEST001');

        $this->db->prepare(
            "INSERT INTO page_feedback_comments (thread_id, body, created_by, created_at) VALUES (?, ?, 'TEST002', '2026-04-01 10:00:00')"
        )->execute([(int)$older['id'], 'old comment']);
        $this->db->prepare(
            "INSERT INTO page_feedback_comments (thread_id, body, created_by, created_at) VALUES (?, ?, 'TEST002', '2026-04-28 10:00:00')"
        )->execute([(int)$newer['id'], 'new comment']);

        $threads = listPageFeedbackThreads($this->db, ['order' => 'recent_comments']);
        $paths = array_column($threads, 'page_path');

        $this->assertSame(['/newer.php', '/older.php'], $paths);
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

    public function testAuthorCanDeleteOwnComment(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Dashboard issue',
        ], 'TEST001');
        $threadId = (int)$thread['id'];
        $comment = addPageFeedbackComment($this->db, $threadId, 'Mine.', 'TEST002');

        deletePageFeedbackComment($this->db, (int)$comment['id'], 'TEST002');

        $reloaded = getPageFeedbackThread($this->db, $threadId);
        $this->assertCount(0, $reloaded['comments']);
    }

    public function testAuthorCheckIsCaseInsensitive(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Dashboard issue',
        ], 'TEST001');
        $comment = addPageFeedbackComment($this->db, (int)$thread['id'], 'Mine.', 'TEST002');

        deletePageFeedbackComment($this->db, (int)$comment['id'], 'test002');

        $remaining = (int)$this->db->query(
            "SELECT COUNT(*) FROM page_feedback_comments WHERE id = " . (int)$comment['id']
        )->fetchColumn();
        $this->assertSame(0, $remaining);
    }

    public function testNonAuthorCannotDeleteComment(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Dashboard issue',
        ], 'TEST001');
        $comment = addPageFeedbackComment($this->db, (int)$thread['id'], 'Theirs.', 'TEST002');

        try {
            deletePageFeedbackComment($this->db, (int)$comment['id'], 'TEST003');
            $this->fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            // expected
        }

        $remaining = (int)$this->db->query(
            "SELECT COUNT(*) FROM page_feedback_comments WHERE id = " . (int)$comment['id']
        )->fetchColumn();
        $this->assertSame(1, $remaining);
    }

    public function testDeleteCommentRejectsMissingComment(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        deletePageFeedbackComment($this->db, 999999, 'TEST002');
    }

    public function testGithubSourceCommentCannotBeDeleted(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Dashboard issue',
        ], 'TEST001');
        $threadId = (int)$thread['id'];

        $this->db->prepare(
            "INSERT INTO page_feedback_comments
                (thread_id, body, created_by, created_at, source)
             VALUES (?, ?, ?, datetime('now', 'localtime'), 'github')"
        )->execute([$threadId, 'From GH', 'TEST002']);
        $commentId = (int)$this->db->lastInsertId();

        $this->expectException(\InvalidArgumentException::class);
        deletePageFeedbackComment($this->db, $commentId, 'TEST002');
    }

    public function testDeleteCommentCascadesMentions(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Dashboard issue',
        ], 'TEST001');
        $comment = addPageFeedbackComment(
            $this->db,
            (int)$thread['id'],
            'Hey @TEST003 — take a look.',
            'TEST002'
        );

        $before = (int)$this->db->query(
            "SELECT COUNT(*) FROM page_feedback_comment_mentions WHERE comment_id = " . (int)$comment['id']
        )->fetchColumn();
        $this->assertSame(1, $before);

        deletePageFeedbackComment($this->db, (int)$comment['id'], 'TEST002');

        $after = (int)$this->db->query(
            "SELECT COUNT(*) FROM page_feedback_comment_mentions WHERE comment_id = " . (int)$comment['id']
        )->fetchColumn();
        $this->assertSame(0, $after);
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

        $updated = setPageFeedbackStatus($this->db, (int)$thread['id'], 'archived', 'TEST002');

        $this->assertSame('archived', $updated['status']);
        $this->assertSame('TEST002', $updated['resolved_by']);
        $this->assertNotEmpty($updated['resolved_at']);
    }

    public function testBacklogTransitionDoesNotSetResolvedMetadata(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Dashboard issue',
        ], 'TEST001');

        $updated = setPageFeedbackStatus($this->db, (int)$thread['id'], 'backlog', 'TEST002');

        $this->assertSame('backlog', $updated['status']);
        $this->assertNull($updated['resolved_at']);
        $this->assertNull($updated['resolved_by']);
    }

    public function testClosingFeedbackQueuesEmailToSubmitter(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'page_title' => 'Dashboard',
            'note_title' => 'Wrap issue',
            'note_body' => 'The card text collides on smaller screens.',
        ], 'TEST001');

        setPageFeedbackStatus($this->db, (int)$thread['id'], 'closed', 'TEST002');

        $queued = $this->db->query(
            "SELECT recipient_email, subject FROM email_queue
             WHERE context_json LIKE '%page_feedback.closed%'"
        )->fetchAll();

        $this->assertCount(1, $queued);
        $this->assertSame('test1@example.com', $queued[0]['recipient_email']);
        $this->assertStringContainsString('Wrap issue', (string)$queued[0]['subject']);
    }

    public function testClosingAlreadyClosedFeedbackDoesNotResend(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'A dashboard issue.',
        ], 'TEST001');

        setPageFeedbackStatus($this->db, (int)$thread['id'], 'closed', 'TEST002');
        setPageFeedbackStatus($this->db, (int)$thread['id'], 'closed', 'TEST002');

        $count = (int)$this->db->query(
            "SELECT COUNT(*) FROM email_queue WHERE context_json LIKE '%page_feedback.closed%'"
        )->fetchColumn();

        $this->assertSame(1, $count);
    }

    public function testNonClosedTransitionsDoNotFireFeedbackClosedEmail(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'Another issue.',
        ], 'TEST001');

        setPageFeedbackStatus($this->db, (int)$thread['id'], 'backlog', 'TEST002');
        setPageFeedbackStatus($this->db, (int)$thread['id'], 'in_progress', 'TEST002');

        $count = (int)$this->db->query(
            "SELECT COUNT(*) FROM email_queue WHERE context_json LIKE '%page_feedback.closed%'"
        )->fetchColumn();

        $this->assertSame(0, $count);
    }

    public function testClosingFeedbackSkipsWhenSubmitterHasNoEmail(): void
    {
        $this->db->exec("UPDATE people SET Email = '' WHERE IDIR = 'TEST001'");

        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => 'No email user.',
        ], 'TEST001');

        setPageFeedbackStatus($this->db, (int)$thread['id'], 'closed', 'TEST002');

        $count = (int)$this->db->query(
            "SELECT COUNT(*) FROM email_queue WHERE context_json LIKE '%page_feedback.closed%'"
        )->fetchColumn();

        $this->assertSame(0, $count);
    }

    private function createMentionsThread(): int
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'page_title' => 'Dashboard',
            'note_title' => 'Pin title',
            'note_body' => 'Pin body',
        ], 'TEST001');
        return (int)$thread['id'];
    }

    public function testCommentWithMentionCreatesMentionRowAndQueuesEmail(): void
    {
        $threadId = $this->createMentionsThread();

        addPageFeedbackComment($this->db, $threadId, 'Heads up @TEST003 — please review.', 'TEST002');

        $rows = $this->db->query(
            "SELECT mentioned_idir, notified_at, skip_reason FROM page_feedback_comment_mentions"
        )->fetchAll();

        $this->assertCount(1, $rows);
        $this->assertSame('TEST003', $rows[0]['mentioned_idir']);
        $this->assertNotEmpty($rows[0]['notified_at']);
        $this->assertNull($rows[0]['skip_reason']);

        $queued = $this->db->query(
            "SELECT recipient_email, subject FROM email_queue
             WHERE context_json LIKE '%page_feedback.mentioned%'"
        )->fetchAll();
        $this->assertCount(1, $queued);
        $this->assertSame('test3@example.com', $queued[0]['recipient_email']);
    }

    public function testSelfMentionIsSkippedWithReason(): void
    {
        $threadId = $this->createMentionsThread();

        addPageFeedbackComment($this->db, $threadId, 'Reminder to @TEST002 (me)', 'TEST002');

        $row = $this->db->query(
            "SELECT mentioned_idir, notified_at, skip_reason FROM page_feedback_comment_mentions"
        )->fetch();

        $this->assertSame('TEST002', $row['mentioned_idir']);
        $this->assertNull($row['notified_at']);
        $this->assertSame('self_mention', $row['skip_reason']);

        $count = (int)$this->db->query(
            "SELECT COUNT(*) FROM email_queue WHERE context_json LIKE '%page_feedback.mentioned%'"
        )->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testUnresolvedMentionsAreNotPersisted(): void
    {
        $threadId = $this->createMentionsThread();

        addPageFeedbackComment($this->db, $threadId, 'cc @nobody and @ghost', 'TEST002');

        $count = (int)$this->db->query(
            "SELECT COUNT(*) FROM page_feedback_comment_mentions"
        )->fetchColumn();
        $this->assertSame(0, $count);

        $emails = (int)$this->db->query(
            "SELECT COUNT(*) FROM email_queue WHERE context_json LIKE '%page_feedback.mentioned%'"
        )->fetchColumn();
        $this->assertSame(0, $emails);
    }

    public function testMentionsWithoutEmailAreSkipped(): void
    {
        $this->db->exec("UPDATE people SET Email = '' WHERE IDIR = 'TEST003'");
        $threadId = $this->createMentionsThread();

        addPageFeedbackComment($this->db, $threadId, 'Ping @TEST003', 'TEST002');

        $rows = $this->db->query(
            "SELECT mentioned_idir, notified_at, skip_reason FROM page_feedback_comment_mentions"
        )->fetchAll();

        $this->assertCount(1, $rows);
        $this->assertSame('TEST003', $rows[0]['mentioned_idir']);
        $this->assertNull($rows[0]['notified_at']);
        $this->assertSame('no_email', $rows[0]['skip_reason']);

        $emails = (int)$this->db->query(
            "SELECT COUNT(*) FROM email_queue WHERE context_json LIKE '%page_feedback.mentioned%'"
        )->fetchColumn();
        $this->assertSame(0, $emails);
    }

    public function testDuplicateMentionsAreDeduplicated(): void
    {
        $threadId = $this->createMentionsThread();

        addPageFeedbackComment(
            $this->db,
            $threadId,
            '@TEST003 first ping. And again @TEST003. And once more @test003.',
            'TEST002'
        );

        $count = (int)$this->db->query(
            "SELECT COUNT(*) FROM page_feedback_comment_mentions"
        )->fetchColumn();
        $this->assertSame(1, $count);

        $emails = (int)$this->db->query(
            "SELECT COUNT(*) FROM email_queue WHERE context_json LIKE '%page_feedback.mentioned%'"
        )->fetchColumn();
        $this->assertSame(1, $emails);
    }

    public function testCapAtTenMentionsRecordsOverflowAsSkipped(): void
    {
        // Seed 12 mentionable people; first 10 should be notified, last 2 overflow.
        for ($i = 1; $i <= 12; $i++) {
            $idir = sprintf('M%03d', $i);
            $this->db->prepare(
                "INSERT INTO people (IDIR, Role, Name, Email, Status, Super, role_level, Title)
                 VALUES (?, ?, ?, ?, 'Active', '0', 0, 'Tester')"
            )->execute([$idir, 'Instructor', "User $i", "u$i@example.com"]);
        }

        $threadId = $this->createMentionsThread();
        $body = '';
        for ($i = 1; $i <= 12; $i++) {
            $body .= sprintf('@M%03d ', $i);
        }
        addPageFeedbackComment($this->db, $threadId, $body, 'TEST002');

        $notified = (int)$this->db->query(
            "SELECT COUNT(*) FROM page_feedback_comment_mentions WHERE notified_at IS NOT NULL"
        )->fetchColumn();
        $skipped = (int)$this->db->query(
            "SELECT COUNT(*) FROM page_feedback_comment_mentions
             WHERE notified_at IS NULL AND skip_reason = 'cap_exceeded'"
        )->fetchColumn();

        $this->assertSame(10, $notified);
        $this->assertSame(2, $skipped);

        $emails = (int)$this->db->query(
            "SELECT COUNT(*) FROM email_queue WHERE context_json LIKE '%page_feedback.mentioned%'"
        )->fetchColumn();
        $this->assertSame(10, $emails);
    }

    public function testMentionEmailContextIncludesViewUrlAndPreview(): void
    {
        $threadId = $this->createMentionsThread();
        addPageFeedbackComment(
            $this->db,
            $threadId,
            "Heads up @TEST003 — there's a layout bug here that needs a second look.",
            'TEST002'
        );

        $row = $this->db->query(
            "SELECT subject, body_text, context_json FROM email_queue
             WHERE context_json LIKE '%page_feedback.mentioned%'"
        )->fetch();
        $this->assertIsArray($row);

        $ctx = json_decode((string)$row['context_json'], true);
        $this->assertIsArray($ctx);
        $this->assertSame('TEST002', $ctx['commenter_idir']);
        $this->assertSame($threadId, (int)$ctx['thread_id']);
        $this->assertStringContainsString('/feedback/thread.php?id=' . $threadId, (string)$ctx['view_url']);
        $this->assertStringContainsString('layout bug', (string)$ctx['comment_preview']);
    }

    public function testMentionTemplateIsSeededWithDigestOptIn(): void
    {
        $row = $this->db->query(
            "SELECT recipient_type, allow_daily_digest FROM email_templates
             WHERE slug = 'page-feedback-mention'"
        )->fetch();

        $this->assertIsArray($row);
        $this->assertSame('dynamic', $row['recipient_type']);
        $this->assertSame(1, (int)$row['allow_daily_digest']);
    }

    public function testCreateGeneralScopeThreadUsesSentinelPath(): void
    {
        $thread = createPageFeedbackThread($this->db, [
            'scope' => 'general',
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'page_title' => 'Dashboard',
            'note_body' => 'App-wide: the top navigation wraps awkwardly on narrow laptops.',
            'priority' => 'normal',
        ], 'TEST001');

        $row = $this->db->query(
            "SELECT page_path, page_url, selector, x FROM page_feedback_threads WHERE id = " . (int)$thread['id']
        )->fetch();

        $this->assertSame(PAGE_FEEDBACK_GENERAL_PATH, $thread['page_path']);
        $this->assertSame(PAGE_FEEDBACK_GENERAL_PATH, $row['page_path']);
        // General feedback isn't tied to a page: the URL is blanked (which
        // drives the "View page" button off on the thread page) and no pin
        // anchor is recorded.
        $this->assertSame('', (string)$row['page_url']);
        $this->assertSame('', (string)$row['selector']);
        $this->assertNull($row['x']);
    }

    public function testGeneralScopeOverridesSuppliedPagePath(): void
    {
        // The client always knows the page the user was on and sends it, but
        // scope=general must win so the thread lands in the general bucket
        // rather than that page's drawer.
        $thread = createPageFeedbackThread($this->db, [
            'scope' => 'general',
            'page_path' => '/course.php?tab=classes',
            'note_body' => 'General note not about any one page.',
        ], 'TEST001');

        $this->assertSame(PAGE_FEEDBACK_GENERAL_PATH, $thread['page_path']);
    }

    public function testGeneralScopeStillRequiresNoteBody(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        createPageFeedbackThread($this->db, [
            'scope' => 'general',
            'note_body' => '   ',
        ], 'TEST001');
    }

    public function testCreateUnpinnedPageThreadHasNoAnchor(): void
    {
        // The "leave feedback about this page" flow files a normal page-scoped
        // thread with no selector/coordinates — it must appear in the drawer
        // list (page_path is set) but drop no pin (selector empty, coords null).
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/courses.php',
            'page_path' => '/courses.php',
            'page_title' => 'Courses',
            'note_body' => 'This page loads slowly with lots of filters applied.',
        ], 'TEST001');

        $row = $this->db->query(
            "SELECT page_path, selector, x, y FROM page_feedback_threads WHERE id = " . (int)$thread['id']
        )->fetch();
        $this->assertSame('/courses.php', $row['page_path']);
        $this->assertSame('', (string)$row['selector']);
        $this->assertNull($row['x']);
        $this->assertNull($row['y']);
    }
}
