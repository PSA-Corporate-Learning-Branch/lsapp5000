<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class PageFeedbackRelationshipsApiTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    private function makeThread(string $body): int
    {
        $this->db->prepare("
            INSERT INTO page_feedback_threads (page_url, page_path, note_body, priority, status, visibility, created_by)
            VALUES ('https://example.test/lsapp/index.php', '/index.php', :body, 'normal', 'backlog', 'internal', 'TEST001')
        ")->execute([':body' => $body]);
        return (int)$this->db->lastInsertId();
    }

    public function testAddRelationshipRequiresModerator(): void
    {
        $a = $this->makeThread('a');
        $b = $this->makeThread('b');
        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'add_relationship'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST001',
                'HTTP_X_CSRF_TOKEN' => 'rel-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'rel-csrf'],
            [],
            'POST',
            json_encode(['thread_id' => $a, 'target_id' => $b, 'type' => 'blocks'])
        );

        $this->assertSame(403, $response['status']);
        $count = (int)$this->db->query("SELECT COUNT(*) FROM page_feedback_relationships")->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testAddRelationshipAsAdminPersists(): void
    {
        $a = $this->makeThread('a');
        $b = $this->makeThread('b');
        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'add_relationship'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'rel-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'rel-csrf'],
            [],
            'POST',
            json_encode(['thread_id' => $a, 'target_id' => $b, 'type' => 'blocks'])
        );
        $body = json_decode($response['body'], true);

        $this->assertPageRenders($response, 201);
        $this->assertTrue($body['ok'] ?? false);
        $this->assertSame('blocks', $body['relationship']['type'] ?? null);
        $this->assertSame($a, (int)$body['relationship']['source_id']);
        $this->assertSame($b, (int)$body['relationship']['target_id']);
    }

    public function testAddRelationshipMissingTargetReturns422(): void
    {
        $a = $this->makeThread('a');
        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'add_relationship'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'rel-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'rel-csrf'],
            [],
            'POST',
            json_encode(['thread_id' => $a, 'type' => 'parent'])
        );

        $this->assertSame(422, $response['status']);
    }

    public function testAddRelationshipSelfRejected(): void
    {
        $a = $this->makeThread('a');
        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'add_relationship'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'rel-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'rel-csrf'],
            [],
            'POST',
            json_encode(['thread_id' => $a, 'target_id' => $a, 'type' => 'parent'])
        );

        $this->assertSame(422, $response['status']);
    }

    public function testRemoveRelationshipDeletes(): void
    {
        $a = $this->makeThread('a');
        $b = $this->makeThread('b');
        $this->db->exec("
            INSERT INTO page_feedback_relationships (source_id, target_id, type, created_by)
            VALUES ($a, $b, 'blocks', 'TEST002')
        ");
        $relId = (int)$this->db->lastInsertId();

        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'remove_relationship'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'rel-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'rel-csrf'],
            [],
            'POST',
            json_encode(['relationship_id' => $relId])
        );

        $this->assertPageRenders($response);
        $count = (int)$this->db->query("SELECT COUNT(*) FROM page_feedback_relationships WHERE id = $relId")->fetchColumn();
        $this->assertSame(0, $count);
    }

    public function testRelationshipsGetReturnsAllFourViews(): void
    {
        $root = $this->makeThread('root');
        $parent = $this->makeThread('parent');
        $child = $this->makeThread('child');
        $blocked = $this->makeThread('blocked');
        $blocker = $this->makeThread('blocker');
        $this->db->exec("
            INSERT INTO page_feedback_relationships (source_id, target_id, type, created_by) VALUES
            ($root, $parent, 'parent', 'TEST002'),
            ($child, $root, 'parent', 'TEST002'),
            ($root, $blocked, 'blocks', 'TEST002'),
            ($blocker, $root, 'blocks', 'TEST002')
        ");

        $response = $this->requestPage('feedback/api.php', [
            'action' => 'relationships',
            'thread_id' => (string)$root,
        ]);
        $body = json_decode($response['body'], true);

        $this->assertPageRenders($response);
        $this->assertTrue($body['ok'] ?? false);
        $this->assertSame($parent, (int)$body['relationships']['parent']['related_thread_id']);
        $this->assertCount(1, $body['relationships']['sub_issues']);
        $this->assertCount(1, $body['relationships']['blocks']);
        $this->assertCount(1, $body['relationships']['blocked_by']);
    }

    public function testThreadPickerReturnsHtmlFragmentMatchingByTitle(): void
    {
        $source = $this->makeThread('source');
        $this->db->exec("
            INSERT INTO page_feedback_threads (page_url, page_path, note_title, note_body, priority, status, visibility, created_by)
            VALUES ('https://example.test/lsapp/courses.php', '/courses.php',
                    'Header colour collides on dark mode', 'details', 'normal', 'backlog', 'internal', 'TEST001')
        ");
        $matchId = (int)$this->db->lastInsertId();

        $response = $this->requestPage('feedback/api.php', [
            'action' => 'thread_picker',
            'source_id' => (string)$source,
            'q' => 'Header',
        ]);

        $this->assertPageRenders($response);
        // Headers can't be inspected from CLI (`headers_list()` returns []),
        // so the substantive check is that the body is HTML rather than JSON.
        $this->assertStringStartsWith('<', trim($response['body']));
        $this->assertStringContainsString('#' . $matchId, $response['body']);
        $this->assertStringContainsString('Header colour collides', $response['body']);
        // The submit button uses form="addRelForm" so a click attaches
        // to the picker form instead of nesting inside it.
        $this->assertStringContainsString('form="addRelForm"', $response['body']);
        $this->assertStringContainsString('name="target_id"', $response['body']);
    }

    public function testThreadPickerExcludesAlreadyRelatedThreads(): void
    {
        $source = $this->makeThread('source');
        $relatedId = $this->makeThread('Related thread already linked');
        $this->db->exec("
            INSERT INTO page_feedback_relationships (source_id, target_id, type, created_by)
            VALUES ($source, $relatedId, 'blocks', 'TEST002')
        ");

        $response = $this->requestPage('feedback/api.php', [
            'action' => 'thread_picker',
            'source_id' => (string)$source,
            'q' => 'Related',
        ]);

        $this->assertPageRenders($response);
        // The already-linked thread shouldn't appear as a pickable option;
        // the exclusion check guards against duplicate relationship attempts.
        $this->assertStringNotContainsString('value="' . $relatedId . '"', $response['body']);
        $this->assertStringContainsString('No matching threads', $response['body']);
    }

    public function testThreadPickerExcludesSourceThreadItself(): void
    {
        $source = $this->makeThread('Picker should not show me myself');

        $response = $this->requestPage('feedback/api.php', [
            'action' => 'thread_picker',
            'source_id' => (string)$source,
            'q' => 'Picker',
        ]);

        $this->assertPageRenders($response);
        $this->assertStringNotContainsString('value="' . $source . '"', $response['body']);
    }
}
