<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class PageFeedbackRelationshipsGitHubSyncTest extends TestCase
{
    /** @var array<int, array{method:string,url:string,headers:array,body:?string}> */
    private array $capturedRequests = [];

    private string|false $previousErrorLog = false;
    private ?string $errorLogPath = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        if (!defined('APP_ENCRYPTION_KEY')) {
            define('APP_ENCRYPTION_KEY', base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        }

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/app_settings.php';
        require_once __DIR__ . '/../../includes/github_client.php';
        require_once __DIR__ . '/../../includes/page_feedback_service.php';
        require_once __DIR__ . '/../../includes/page_feedback_github_service.php';
        require_once __DIR__ . '/../../includes/page_feedback_relationship_service.php';

        $GLOBALS['db'] = $this->db;

        setAppSetting('github_api_token_encrypted', 'fake-test-token');
        setAppSetting('page_feedback_enabled', '1');
        setAppSetting('page_feedback_github_owner', 'PSA-Corporate-Learning-Branch');
        setAppSetting('page_feedback_github_repo', 'lsapp-feedback');

        $this->capturedRequests = [];
        $GLOBALS['__github_http_hook'] = null;

        $this->previousErrorLog = ini_get('error_log');
        $this->errorLogPath = tempnam(sys_get_temp_dir(), 'lsapp-pf-rel-sync-');
        if ($this->errorLogPath !== false) {
            ini_set('error_log', $this->errorLogPath);
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['__github_http_hook'] = null;
        if ($this->previousErrorLog !== false) {
            ini_set('error_log', $this->previousErrorLog);
        }
        if ($this->errorLogPath && file_exists($this->errorLogPath)) {
            unlink($this->errorLogPath);
        }
        parent::tearDown();
    }

    /**
     * @param array<int, array{status:int,body:array|string|null}> $responses
     */
    private function installHook(array $responses): void
    {
        $i = 0;
        $captured = &$this->capturedRequests;
        $GLOBALS['__github_http_hook'] = function (string $method, string $url, array $headers, ?string $body) use (&$i, $responses, &$captured): array {
            $captured[] = [
                'method' => $method,
                'url' => $url,
                'headers' => $headers,
                'body' => $body,
            ];
            $resp = $responses[$i] ?? end($responses);
            $i++;
            $bodyValue = $resp['body'];
            if (is_array($bodyValue)) {
                $bodyValue = json_encode($bodyValue);
            }
            return [
                'status' => (int)$resp['status'],
                'body' => $bodyValue ?? '',
                'curl_errno' => (int)($resp['curl_errno'] ?? 0),
            ];
        };
    }

    private function makeLinkedThread(string $body, string $nodeId, int $issueNumber): int
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => $body,
        ], 'TEST001');
        $this->db->prepare("
            UPDATE page_feedback_threads
            SET github_owner = 'PSA-Corporate-Learning-Branch',
                github_repo = 'lsapp-feedback',
                github_issue_number = :n,
                github_issue_node_id = :node,
                sync_status = 'synced'
            WHERE id = :id
        ")->execute([':id' => (int)$thread['id'], ':n' => $issueNumber, ':node' => $nodeId]);
        return (int)$thread['id'];
    }

    private function makeUnlinkedThread(string $body): int
    {
        $thread = createPageFeedbackThread($this->db, [
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'note_body' => $body,
        ], 'TEST001');
        return (int)$thread['id'];
    }

    public function testPushParentRelationshipFiresAddSubIssueMutation(): void
    {
        $child = $this->makeLinkedThread('child', 'I_child', 101);
        $parent = $this->makeLinkedThread('parent', 'I_parent', 100);
        $relRow = $this->db->query("INSERT INTO page_feedback_relationships (source_id, target_id, type, created_by) VALUES ($child, $parent, 'parent', 'TEST001') RETURNING id")->fetchColumn();

        $this->installHook([
            ['status' => 200, 'body' => ['data' => ['addSubIssue' => ['issue' => ['id' => 'I_parent']]]]],
        ]);

        $result = pushPageFeedbackRelationshipToGitHub($this->db, (int)$relRow);

        $this->assertTrue($result['ok']);
        $this->assertNotEmpty($this->capturedRequests);
        $req = $this->capturedRequests[0];
        $this->assertStringEndsWith('/graphql', $req['url']);
        $sent = json_decode((string)$req['body'], true);
        $this->assertStringContainsString('addSubIssue', $sent['query']);
        $this->assertSame('I_parent', $sent['variables']['issueId']);
        $this->assertSame('I_child', $sent['variables']['subIssueId']);

        $row = $this->db->query("SELECT github_synced, sync_error FROM page_feedback_relationships WHERE id = $relRow")->fetch();
        $this->assertSame(1, (int)$row['github_synced']);
        $this->assertNull($row['sync_error']);
    }

    public function testPushBlocksRelationshipFiresAddBlockedByMutation(): void
    {
        $blocker = $this->makeLinkedThread('blocker', 'I_blocker', 200);
        $blocked = $this->makeLinkedThread('blocked', 'I_blocked', 201);
        $relRow = $this->db->query("INSERT INTO page_feedback_relationships (source_id, target_id, type, created_by) VALUES ($blocker, $blocked, 'blocks', 'TEST001') RETURNING id")->fetchColumn();

        $this->installHook([
            ['status' => 200, 'body' => ['data' => ['addBlockedBy' => ['issue' => ['id' => 'I_blocked']]]]],
        ]);

        $result = pushPageFeedbackRelationshipToGitHub($this->db, (int)$relRow);

        $this->assertTrue($result['ok']);
        $sent = json_decode((string)$this->capturedRequests[0]['body'], true);
        $this->assertStringContainsString('addBlockedBy', $sent['query']);
        $this->assertSame('I_blocker', $sent['variables']['blockingIssueId']);
        // addBlockedBy uses `issueId` for the blocked issue, not blockedIssueId.
        $this->assertSame('I_blocked', $sent['variables']['issueId']);
        $this->assertArrayNotHasKey('blockedIssueId', $sent['variables']);
    }

    public function testPushSkipsWhenEitherSideIsUnlinked(): void
    {
        $child = $this->makeLinkedThread('child', 'I_child', 101);
        $parent = $this->makeUnlinkedThread('parent');
        $relRow = $this->db->query("INSERT INTO page_feedback_relationships (source_id, target_id, type, created_by) VALUES ($child, $parent, 'parent', 'TEST001') RETURNING id")->fetchColumn();

        $result = pushPageFeedbackRelationshipToGitHub($this->db, (int)$relRow);

        $this->assertFalse($result['ok']);
        $this->assertSame('not_linked', $result['error']);
        $this->assertEmpty($this->capturedRequests);

        $row = $this->db->query("SELECT github_synced FROM page_feedback_relationships WHERE id = $relRow")->fetch();
        $this->assertSame(0, (int)$row['github_synced']);
    }

    public function testPushSkipsWhenFeatureDisabled(): void
    {
        setAppSetting('page_feedback_enabled', '0');
        $a = $this->makeLinkedThread('a', 'I_a', 1);
        $b = $this->makeLinkedThread('b', 'I_b', 2);
        $relRow = $this->db->query("INSERT INTO page_feedback_relationships (source_id, target_id, type, created_by) VALUES ($a, $b, 'blocks', 'TEST001') RETURNING id")->fetchColumn();

        $result = pushPageFeedbackRelationshipToGitHub($this->db, (int)$relRow);

        $this->assertFalse($result['ok']);
        $this->assertEmpty($this->capturedRequests);
    }

    public function testPushFailureSetsSyncError(): void
    {
        $child = $this->makeLinkedThread('child', 'I_child', 101);
        $parent = $this->makeLinkedThread('parent', 'I_parent', 100);
        $relRow = $this->db->query("INSERT INTO page_feedback_relationships (source_id, target_id, type, created_by) VALUES ($child, $parent, 'parent', 'TEST001') RETURNING id")->fetchColumn();

        $this->installHook([
            ['status' => 200, 'body' => ['errors' => [['message' => 'Issue is locked']]]],
        ]);

        $result = pushPageFeedbackRelationshipToGitHub($this->db, (int)$relRow);

        $this->assertFalse($result['ok']);
        $row = $this->db->query("SELECT github_synced, sync_error FROM page_feedback_relationships WHERE id = $relRow")->fetch();
        $this->assertSame(0, (int)$row['github_synced']);
        $this->assertStringContainsString('locked', (string)$row['sync_error']);
    }

    public function testRemovePushFiresInverseMutationsWithCapturedNodeIds(): void
    {
        $child = $this->makeLinkedThread('child', 'I_child', 101);
        $parent = $this->makeLinkedThread('parent', 'I_parent', 100);
        $relRow = $this->db->query("INSERT INTO page_feedback_relationships (source_id, target_id, type, created_by) VALUES ($child, $parent, 'parent', 'TEST001') RETURNING id")->fetchColumn();

        $this->installHook([
            ['status' => 200, 'body' => ['data' => ['removeSubIssue' => ['issue' => ['id' => 'I_parent']]]]],
        ]);

        $captured = [
            'source_node' => 'I_child',
            'target_node' => 'I_parent',
            'type' => 'parent',
        ];
        $result = removePageFeedbackRelationshipFromGitHub($captured);

        $this->assertTrue($result['ok']);
        $sent = json_decode((string)$this->capturedRequests[0]['body'], true);
        $this->assertStringContainsString('removeSubIssue', $sent['query']);
        $this->assertSame('I_parent', $sent['variables']['issueId']);
        $this->assertSame('I_child', $sent['variables']['subIssueId']);
    }

    public function testHookOnAddRelationshipFiresPushAndToleratesFailure(): void
    {
        $a = $this->makeLinkedThread('a', 'I_a', 1);
        $b = $this->makeLinkedThread('b', 'I_b', 2);

        $this->installHook([
            ['status' => 200, 'body' => ['errors' => [['message' => 'rate limited']]]],
        ]);

        // Local insert MUST succeed even though GraphQL returned errors;
        // the row carries sync_error so the cron + UI can retry/surface it.
        $row = addPageFeedbackRelationship($this->db, $a, $b, 'blocks', 'TEST001');
        $this->assertNotEmpty($row['id']);

        $reloaded = $this->db->query("SELECT github_synced, sync_error FROM page_feedback_relationships WHERE id = " . (int)$row['id'])->fetch();
        $this->assertSame(0, (int)$reloaded['github_synced']);
        $this->assertStringContainsString('rate limited', (string)$reloaded['sync_error']);
    }

    public function testHookOnRemoveRelationshipFiresInverseMutation(): void
    {
        $a = $this->makeLinkedThread('a', 'I_a', 1);
        $b = $this->makeLinkedThread('b', 'I_b', 2);

        // Add succeeds first
        $this->installHook([
            ['status' => 200, 'body' => ['data' => ['addBlockedBy' => ['issue' => ['id' => 'I_b']]]]],
            ['status' => 200, 'body' => ['data' => ['removeBlockedBy' => ['issue' => ['id' => 'I_b']]]]],
        ]);
        $row = addPageFeedbackRelationship($this->db, $a, $b, 'blocks', 'TEST001');

        // Remove should fire the inverse mutation
        $this->capturedRequests = [];
        $GLOBALS['__github_http_hook'] = null;
        $this->installHook([
            ['status' => 200, 'body' => ['data' => ['removeBlockedBy' => ['issue' => ['id' => 'I_b']]]]],
        ]);

        removePageFeedbackRelationship($this->db, (int)$row['id']);

        $this->assertNotEmpty($this->capturedRequests);
        $sent = json_decode((string)$this->capturedRequests[0]['body'], true);
        $this->assertStringContainsString('removeBlockedBy', $sent['query']);
        $this->assertSame('I_a', $sent['variables']['blockingIssueId']);
        // removeBlockedBy keeps the blockedIssueId field name (asymmetric vs add).
        $this->assertSame('I_b', $sent['variables']['blockedIssueId']);
    }

    public function testCronPushPicksUpUnsyncedRelationshipsForLinkedThreads(): void
    {
        require_once __DIR__ . '/../../tools/page-feedback-push.php';

        $a = $this->makeLinkedThread('a', 'I_a', 1);
        $b = $this->makeLinkedThread('b', 'I_b', 2);
        // Insert directly to avoid the synchronous push hook firing.
        $relRow = $this->db->query("INSERT INTO page_feedback_relationships (source_id, target_id, type, created_by) VALUES ($a, $b, 'blocks', 'TEST001') RETURNING id")->fetchColumn();

        $this->installHook([
            ['status' => 200, 'body' => ['data' => ['addBlockedBy' => ['issue' => ['id' => 'I_b']]]]],
        ]);

        $result = runPageFeedbackPush($this->db);

        $this->assertGreaterThanOrEqual(1, $result['processed']);
        $synced = (int)$this->db->query("SELECT github_synced FROM page_feedback_relationships WHERE id = $relRow")->fetchColumn();
        $this->assertSame(1, $synced);
    }

    public function testCronPushSkipsRelationshipsWhenEitherSideIsUnlinked(): void
    {
        require_once __DIR__ . '/../../tools/page-feedback-push.php';

        $a = $this->makeLinkedThread('a', 'I_a', 1);
        $b = $this->makeUnlinkedThread('b');
        $this->db->exec("INSERT INTO page_feedback_relationships (source_id, target_id, type, created_by) VALUES ($a, $b, 'blocks', 'TEST001')");

        runPageFeedbackPush($this->db);
        $this->assertEmpty($this->capturedRequests);
    }
}
