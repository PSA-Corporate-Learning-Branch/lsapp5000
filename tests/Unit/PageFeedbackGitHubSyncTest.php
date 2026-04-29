<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class PageFeedbackGitHubSyncTest extends TestCase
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

        $GLOBALS['db'] = $this->db;

        setAppSetting('github_api_token_encrypted', 'fake-test-token');
        setAppSetting('page_feedback_enabled', '1');
        setAppSetting('page_feedback_github_owner', 'PSA-Corporate-Learning-Branch');
        setAppSetting('page_feedback_github_repo', 'lsapp-feedback');
        setAppSetting('page_feedback_github_labels_default', 'page-feedback,lsapp');

        $this->capturedRequests = [];
        $GLOBALS['__github_http_hook'] = null;

        $this->previousErrorLog = ini_get('error_log');
        $this->errorLogPath = tempnam(sys_get_temp_dir(), 'lsapp-page-feedback-sync-');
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

    private function makeThread(array $overrides = []): array
    {
        $payload = array_merge([
            'page_url' => 'https://example.test/lsapp/index.php',
            'page_path' => '/index.php',
            'page_title' => 'Dashboard',
            'selector' => '.week-card',
            'selector_text' => 'Week at a Glance',
            'note_title' => 'Wrap issue',
            'note_body' => "The card text collides on smaller screens.\n\nReproduces at <1280px.",
            'priority' => 'high',
            'x' => 200,
            'y' => 350,
            'viewport_width' => 1440,
            'viewport_height' => 900,
            'scroll_x' => 0,
            'scroll_y' => 420,
        ], $overrides);

        return createPageFeedbackThread($this->db, $payload, 'TEST001');
    }

    public function testIssueTitleIncludesPageTitleAndNoteTitle(): void
    {
        $thread = $this->makeThread();
        $title = buildPageFeedbackIssueTitle($thread);
        $this->assertSame('[Page Feedback] Dashboard: Wrap issue', $title);
    }

    public function testIssueTitleHandlesMissingNoteTitle(): void
    {
        $thread = $this->makeThread(['note_title' => '']);
        $title = buildPageFeedbackIssueTitle($thread);
        $this->assertSame('[Page Feedback] Dashboard', $title);
    }

    public function testIssueTitleFallsBackToPagePathWhenTitleMissing(): void
    {
        $thread = $this->makeThread(['page_title' => '', 'note_title' => '']);
        $title = buildPageFeedbackIssueTitle($thread);
        $this->assertSame('[Page Feedback] /index.php', $title);
    }

    public function testIssueBodyIncludesAllAnchorMetadata(): void
    {
        $thread = $this->makeThread();
        $body = buildPageFeedbackIssueBody($thread);

        $this->assertStringContainsString('## LSApp Page Feedback', $body);
        $this->assertStringContainsString('**Page:** `/index.php`', $body);
        $this->assertStringContainsString('**Full URL:** `https://example.test/lsapp/index.php`', $body);
        $this->assertStringContainsString('**Page Title:** `Dashboard`', $body);
        $this->assertStringContainsString('**Created By:** `TEST001`', $body);
        $this->assertStringContainsString('**Priority:** `high`', $body);
        $this->assertStringContainsString('**Status:** `open`', $body);
        $this->assertStringContainsString('**Anchor Selector:** `.week-card`', $body);
        $this->assertStringContainsString('**Anchor Text:** `Week at a Glance`', $body);
        $this->assertStringContainsString('**Coordinates:** `200,350`', $body);
        $this->assertStringContainsString('**Viewport:** `1440x900`', $body);
        $this->assertStringContainsString('**Scroll Offset:** `0,420`', $body);
        $this->assertStringContainsString('## Feedback', $body);
        $this->assertStringContainsString("The card text collides on smaller screens.", $body);
        $this->assertStringContainsString('LSApp Thread ID: `' . $thread['id'] . '`', $body);
        $this->assertStringContainsString('LSApp Site Key: `lsapp`', $body);
    }

    public function testIssueLabelsNormalizePagePathAndPriority(): void
    {
        $thread = $this->makeThread(['page_path' => '/courses/edit.php', 'priority' => 'critical']);
        $labels = buildPageFeedbackIssueLabels($thread);

        $this->assertContains('page-feedback', $labels);
        $this->assertContains('lsapp', $labels);
        $this->assertContains('page:courses-edit.php', $labels);
        $this->assertContains('priority:critical', $labels);
    }

    public function testIssueLabelsRespectDefaultLabelsSetting(): void
    {
        setAppSetting('page_feedback_github_labels_default', 'page-feedback,lsapp,triage-needed');
        $thread = $this->makeThread();
        $labels = buildPageFeedbackIssueLabels($thread);
        $this->assertContains('triage-needed', $labels);
    }

    public function testResolveRepoUsesGlobalSettings(): void
    {
        $repo = resolvePageFeedbackGitHubRepo($this->db, '/courses.php');
        $this->assertSame('PSA-Corporate-Learning-Branch', $repo['owner']);
        $this->assertSame('lsapp-feedback', $repo['repo']);
    }

    public function testResolveRepoReturnsEmptyArrayWhenNotConfigured(): void
    {
        deleteAppSetting('page_feedback_github_owner');
        $repo = resolvePageFeedbackGitHubRepo($this->db, '/courses.php');
        $this->assertSame([], $repo);
    }

    public function testPushNewThreadStoresIssueMetadata(): void
    {
        $thread = $this->makeThread();

        $this->installHook([
            ['status' => 201, 'body' => [
                'number' => 142,
                'html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/142',
                'node_id' => 'I_kw142',
                'state' => 'open',
                'labels' => [['name' => 'page-feedback'], ['name' => 'priority:high']],
            ]],
        ]);

        $result = pushPageFeedbackThreadToGitHub($this->db, (int)$thread['id']);

        $this->assertTrue($result['ok'], $result['message'] ?? 'expected ok');

        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('PSA-Corporate-Learning-Branch', $reloaded['github_owner']);
        $this->assertSame('lsapp-feedback', $reloaded['github_repo']);
        $this->assertSame(142, (int)$reloaded['github_issue_number']);
        $this->assertSame('https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/142', $reloaded['github_issue_url']);
        $this->assertSame('synced', $reloaded['sync_status']);
        $this->assertNotEmpty($reloaded['github_last_synced_at']);
        $this->assertSame('POST', $this->capturedRequests[0]['method']);
        $this->assertStringContainsString('/repos/PSA-Corporate-Learning-Branch/lsapp-feedback/issues', $this->capturedRequests[0]['url']);
    }

    public function testPushUpdatesExistingLinkedThread(): void
    {
        $thread = $this->makeThread();
        $this->db->prepare("
            UPDATE page_feedback_threads
            SET github_owner = 'PSA-Corporate-Learning-Branch',
                github_repo = 'lsapp-feedback',
                github_issue_number = 99,
                github_issue_url = 'https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/99',
                sync_status = 'synced'
            WHERE id = :id
        ")->execute([':id' => (int)$thread['id']]);

        $this->installHook([
            ['status' => 200, 'body' => [
                'number' => 99,
                'html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/99',
                'state' => 'open',
            ]],
        ]);

        $result = pushPageFeedbackThreadToGitHub($this->db, (int)$thread['id']);

        $this->assertTrue($result['ok']);
        $this->assertSame('PATCH', $this->capturedRequests[0]['method']);
        $this->assertStringContainsString('/issues/99', $this->capturedRequests[0]['url']);
    }

    public function testPushFailureMarksSyncStatusError(): void
    {
        $thread = $this->makeThread();

        $this->installHook([
            ['status' => 422, 'body' => ['message' => 'Validation Failed']],
        ]);

        $result = pushPageFeedbackThreadToGitHub($this->db, (int)$thread['id']);

        $this->assertFalse($result['ok']);
        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('error', $reloaded['sync_status']);
        $this->assertNotEmpty($reloaded['sync_error']);
    }

    public function testPushSkipsWhenFeatureDisabled(): void
    {
        setAppSetting('page_feedback_enabled', '0');
        $thread = $this->makeThread();

        $result = pushPageFeedbackThreadToGitHub($this->db, (int)$thread['id']);

        $this->assertFalse($result['ok']);
        $this->assertSame('disabled', $result['error']);
        $this->assertEmpty($this->capturedRequests);
    }

    public function testPushSkipsWhenRepoNotConfigured(): void
    {
        deleteAppSetting('page_feedback_github_owner');
        $thread = $this->makeThread();

        $result = pushPageFeedbackThreadToGitHub($this->db, (int)$thread['id']);

        $this->assertFalse($result['ok']);
        $this->assertSame('not_configured', $result['error']);
    }

    public function testPushPendingCommentsCreatesGitHubComments(): void
    {
        $thread = $this->makeThread();
        $this->db->prepare("
            UPDATE page_feedback_threads
            SET github_owner = 'PSA-Corporate-Learning-Branch',
                github_repo = 'lsapp-feedback',
                github_issue_number = 142,
                github_issue_url = 'https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/142',
                sync_status = 'synced'
            WHERE id = :id
        ")->execute([':id' => (int)$thread['id']]);

        addPageFeedbackComment($this->db, (int)$thread['id'], 'Confirmed in Firefox.', 'TEST002');

        $this->installHook([
            ['status' => 201, 'body' => [
                'id' => 9001,
                'html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/142#issuecomment-9001',
            ]],
        ]);

        $result = pushPendingPageFeedbackComments($this->db, (int)$thread['id']);

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['data']['pushed']);

        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $comment = $reloaded['comments'][0];
        $this->assertSame('synced', $comment['sync_status']);
        $this->assertSame(9001, (int)$comment['github_comment_id']);
        $this->assertNotEmpty($comment['github_last_synced_at']);
    }

    public function testPushPendingCommentsSkipsAlreadySynced(): void
    {
        $thread = $this->makeThread();
        $this->db->prepare("
            UPDATE page_feedback_threads
            SET github_owner = 'PSA-Corporate-Learning-Branch',
                github_repo = 'lsapp-feedback',
                github_issue_number = 142,
                sync_status = 'synced'
            WHERE id = :id
        ")->execute([':id' => (int)$thread['id']]);

        addPageFeedbackComment($this->db, (int)$thread['id'], 'Already synced', 'TEST002');
        $this->db->exec("UPDATE page_feedback_comments SET sync_status = 'synced', github_comment_id = 5050");

        $result = pushPendingPageFeedbackComments($this->db, (int)$thread['id']);

        $this->assertTrue($result['ok']);
        $this->assertSame(0, $result['data']['pushed']);
        $this->assertEmpty($this->capturedRequests);
    }

    public function testRunPageFeedbackPushRecordsSyncRun(): void
    {
        require_once __DIR__ . '/../../tools/page-feedback-push.php';

        $thread = $this->makeThread();

        $this->installHook([
            ['status' => 201, 'body' => [
                'number' => 222,
                'html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/222',
                'state' => 'open',
            ]],
        ]);

        $result = runPageFeedbackPush($this->db);

        $this->assertSame(1, $result['processed']);
        $this->assertSame(0, $result['failed']);
        $this->assertContains((int)$thread['id'], $result['thread_ids']);

        $run = $this->db->query("SELECT * FROM page_feedback_sync_runs ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertSame('push', $run['direction']);
        $this->assertSame('success', $run['status']);
        $this->assertSame(1, (int)$run['items_processed']);
        $this->assertNotEmpty($run['finished_at']);
    }

    public function testRunPageFeedbackPushRecordsFailures(): void
    {
        require_once __DIR__ . '/../../tools/page-feedback-push.php';

        $this->makeThread();

        $this->installHook([
            ['status' => 422, 'body' => ['message' => 'Validation Failed']],
        ]);

        $result = runPageFeedbackPush($this->db);

        $this->assertSame(0, $result['processed']);
        $this->assertSame(1, $result['failed']);

        $run = $this->db->query("SELECT * FROM page_feedback_sync_runs ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertSame('error', $run['status']);
        $this->assertSame(1, (int)$run['items_failed']);
    }

    public function testRunPageFeedbackPushNoOpWhenDisabled(): void
    {
        require_once __DIR__ . '/../../tools/page-feedback-push.php';

        setAppSetting('page_feedback_enabled', '0');
        $this->makeThread();

        $result = runPageFeedbackPush($this->db);

        $this->assertSame(0, $result['processed']);
        $this->assertEmpty($this->capturedRequests);
    }
}
