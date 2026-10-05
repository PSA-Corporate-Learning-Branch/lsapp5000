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

    public function testIssueTitleAppendsSuggestedEditWhenNoteTitleMissingButSuggestionPresent(): void
    {
        $thread = $this->makeThread([
            'note_title' => '',
            'original_text' => 'Click here.',
            'proposed_text' => 'Click Start.',
        ]);
        $title = buildPageFeedbackIssueTitle($thread);
        $this->assertSame('[Page Feedback] Dashboard: Suggested edit', $title);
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
        $this->assertStringContainsString('**Created By:**', $body);
        $this->assertStringContainsString('TEST001', $body);
        $this->assertStringContainsString('**Priority:** `high`', $body);
        $this->assertStringContainsString('**Status:** `new`', $body);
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

    public function testIssueBodyIncludesSuggestedEditBlockWhenPresent(): void
    {
        $thread = $this->makeThread([
            'original_text' => 'Click here to start.',
            'proposed_text' => 'Click Start Review to begin.',
        ]);
        $body = buildPageFeedbackIssueBody($thread);

        $this->assertStringContainsString('## Suggested edit', $body);
        $this->assertStringContainsString('Click here to start.', $body);
        $this->assertStringContainsString('Click Start Review to begin.', $body);
    }

    public function testIssueBodyOmitsSuggestedEditBlockWhenAbsent(): void
    {
        $thread = $this->makeThread();
        $body = buildPageFeedbackIssueBody($thread);

        $this->assertStringNotContainsString('Suggested edit', $body);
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

    public function testIssueBodyAttributesAuthorByGitHubHandleWhenAvailable(): void
    {
        $this->db->prepare("UPDATE people SET github_handle = 'allanhaggett' WHERE IDIR = 'TEST001'")->execute();
        $thread = $this->makeThread();
        $body = buildPageFeedbackIssueBody($thread, $this->db);
        $this->assertStringContainsString('@allanhaggett', $body);
        $this->assertStringContainsString('TEST001', $body);
    }

    public function testIssueBodyFallsBackToNameAndIdirWhenNoHandle(): void
    {
        $this->db->prepare("UPDATE people SET github_handle = NULL WHERE IDIR = 'TEST001'")->execute();
        $thread = $this->makeThread();
        $body = buildPageFeedbackIssueBody($thread, $this->db);
        $this->assertStringNotContainsString('@', $body);
        $this->assertStringContainsString('TEST001', $body);
    }

    public function testCommentBodyPrependsAttributionHeading(): void
    {
        $this->db->prepare("UPDATE people SET github_handle = 'octocat' WHERE IDIR = 'TEST002'")->execute();
        $thread = $this->makeLinkedThread();
        addPageFeedbackComment($this->db, (int)$thread['id'], 'Confirmed in Firefox.', 'TEST002');

        $this->installHook([
            ['status' => 201, 'body' => [
                'id' => 9001,
                'html_url' => '',
            ]],
        ]);

        pushPendingPageFeedbackComments($this->db, (int)$thread['id']);

        $request = $this->capturedRequests[0] ?? null;
        $this->assertNotNull($request);
        $sent = json_decode((string)$request['body'], true);
        $this->assertStringContainsString('@octocat', $sent['body']);
        $this->assertStringContainsString('Confirmed in Firefox.', $sent['body']);
        $this->assertStringContainsString('LSApp thread #' . (int)$thread['id'], $sent['body']);
    }

    public function testCommentBodyHandlesUnknownAuthor(): void
    {
        $thread = $this->makeLinkedThread();
        // Insert comment manually with an IDIR that's not in the people table.
        $this->db->prepare("
            INSERT INTO page_feedback_comments (thread_id, body, created_by, created_at)
            VALUES (?, 'Stranger comment', 'GHOST', '2026-04-28 10:00:00')
        ")->execute([(int)$thread['id']]);

        $this->installHook([
            ['status' => 201, 'body' => ['id' => 9002, 'html_url' => '']],
        ]);

        pushPendingPageFeedbackComments($this->db, (int)$thread['id']);

        $sent = json_decode((string)$this->capturedRequests[0]['body'], true);
        $this->assertStringContainsString('GHOST', $sent['body']);
        $this->assertStringContainsString('Stranger comment', $sent['body']);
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

    public function testPushTo404IssueMarksThreadOrphaned(): void
    {
        $thread = $this->makeLinkedThread();

        $this->installHook([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
        ]);

        $result = pushPageFeedbackThreadToGitHub($this->db, (int)$thread['id']);

        $this->assertFalse($result['ok']);
        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('orphaned', $reloaded['sync_status']);
    }

    public function testPushCommentTo404IssueMarksThreadOrphaned(): void
    {
        $thread = $this->makeLinkedThread();
        addPageFeedbackComment($this->db, (int)$thread['id'], 'First comment.', 'TEST002');
        addPageFeedbackComment($this->db, (int)$thread['id'], 'Second comment.', 'TEST002');

        $this->installHook([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
        ]);

        $result = pushPendingPageFeedbackComments($this->db, (int)$thread['id']);

        $this->assertFalse($result['ok']);
        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('orphaned', $reloaded['sync_status']);
        // We stop after the first 404 instead of hammering the API for every comment.
        $this->assertCount(1, $this->capturedRequests);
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

    public function testRunPageFeedbackPushSkipsUnlinkedThreads(): void
    {
        // The cron only refreshes already-linked threads. Brand-new pins
        // wait for an admin to click "Create GitHub Issue" on the thread
        // view — without that gate, every trivial pin would spam GH.
        require_once __DIR__ . '/../../tools/page-feedback-push.php';

        $thread = $this->makeThread();

        $result = runPageFeedbackPush($this->db);

        $this->assertSame(0, $result['processed']);
        $this->assertSame(0, $result['failed']);
        $this->assertNotContains((int)$thread['id'], $result['thread_ids']);
        $this->assertEmpty($this->capturedRequests, 'No GitHub HTTP calls should fire for unlinked threads.');

        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('pending', $reloaded['sync_status']);
        $this->assertNull($reloaded['github_issue_number']);
    }

    public function testRunPageFeedbackPushRecordsSyncRun(): void
    {
        require_once __DIR__ . '/../../tools/page-feedback-push.php';

        // Seed a linked thread that needs a refresh (e.g. status changed
        // locally and the previous push failed). The cron should patch it.
        $thread = $this->makeThread();
        $this->db->prepare("
            UPDATE page_feedback_threads
            SET github_owner = 'PSA-Corporate-Learning-Branch',
                github_repo = 'lsapp-feedback',
                github_issue_number = 222,
                github_issue_url = 'https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/222',
                sync_status = 'pending'
            WHERE id = :id
        ")->execute([':id' => (int)$thread['id']]);

        $this->installHook([
            ['status' => 200, 'body' => [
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

        // Linked thread whose patch fails on GitHub (e.g. label conflict).
        // The unlinked-thread path no longer runs in the cron.
        $thread = $this->makeThread();
        $this->db->prepare("
            UPDATE page_feedback_threads
            SET github_owner = 'PSA-Corporate-Learning-Branch',
                github_repo = 'lsapp-feedback',
                github_issue_number = 222,
                github_issue_url = 'https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/222',
                sync_status = 'error'
            WHERE id = :id
        ")->execute([':id' => (int)$thread['id']]);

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

    public function testRunPageFeedbackPushSkipsOrphanedThreadsForComments(): void
    {
        require_once __DIR__ . '/../../tools/page-feedback-push.php';

        $thread = $this->makeThread();
        $this->db->prepare("
            UPDATE page_feedback_threads
            SET github_owner = 'PSA-Corporate-Learning-Branch',
                github_repo = 'lsapp-feedback',
                github_issue_number = 142,
                sync_status = 'orphaned',
                sync_error = 'GitHub issue not found.'
            WHERE id = :id
        ")->execute([':id' => (int)$thread['id']]);
        addPageFeedbackComment($this->db, (int)$thread['id'], 'Lingering comment.', 'TEST002');

        $result = runPageFeedbackPush($this->db);

        $this->assertSame(0, $result['processed']);
        $this->assertSame(0, $result['failed']);
        $this->assertEmpty($this->capturedRequests);
    }

    private function makeLinkedThread(array $overrides = []): array
    {
        $thread = $this->makeThread($overrides);
        $this->db->prepare("
            UPDATE page_feedback_threads
            SET github_owner = 'PSA-Corporate-Learning-Branch',
                github_repo = 'lsapp-feedback',
                github_issue_number = 142,
                github_issue_url = 'https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/142',
                sync_status = 'synced'
            WHERE id = :id
        ")->execute([':id' => (int)$thread['id']]);
        return getPageFeedbackThread($this->db, (int)$thread['id']);
    }

    public function testUnchangedPullRefreshesSyncTimeWithoutAuditNoise(): void
    {
        $thread = $this->makeLinkedThread();
        $id = (int)$thread['id'];
        $issue = [
            'number' => 142,
            'html_url' => $thread['github_issue_url'],
            'state' => 'open',
        ];
        persistPageFeedbackThreadGitHubMetadata(
            $this->db,
            $id,
            $thread['github_owner'],
            $thread['github_repo'],
            $issue
        );
        $this->db->exec("UPDATE page_feedback_threads
            SET updated_at = '2020-01-01 00:00:00', github_last_synced_at = '2020-01-02 00:00:00'
            WHERE id = $id");
        $this->db->exec('DELETE FROM audit_log');
        $this->installHook([
            ['status' => 200, 'body' => $issue],
            ['status' => 200, 'body' => []],
        ]);

        $result = pullPageFeedbackThreadFromGitHub($this->db, $id);

        $this->assertTrue($result['ok']);
        $reloaded = getPageFeedbackThread($this->db, $id);
        $this->assertSame('2020-01-01 00:00:00', $reloaded['updated_at']);
        $this->assertNotSame('2020-01-02 00:00:00', $reloaded['github_last_synced_at']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    }

    public function testRepeatedSyncErrorIsQuietButRecoveryIsAudited(): void
    {
        $thread = $this->makeLinkedThread();
        $id = (int)$thread['id'];
        $this->db->exec('DELETE FROM audit_log');
        markPageFeedbackThreadSyncStatus($this->db, $id, 'error', 'GitHub unavailable');
        $changes = json_decode($this->db->query('SELECT changes_json FROM audit_log')->fetchColumn(), true);
        $this->assertSame('error', $changes['sync_status']['new']);
        $this->assertSame('GitHub unavailable', $changes['sync_error']['new']);

        $this->db->exec("UPDATE page_feedback_threads SET updated_at = '2020-01-01 00:00:00' WHERE id = $id");
        $this->db->exec('DELETE FROM audit_log');
        markPageFeedbackThreadSyncStatus($this->db, $id, 'error', 'GitHub unavailable');
        $this->assertSame('2020-01-01 00:00:00', getPageFeedbackThread($this->db, $id)['updated_at']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());

        persistPageFeedbackThreadGitHubMetadata(
            $this->db,
            $id,
            $thread['github_owner'],
            $thread['github_repo'],
            ['number' => 142, 'html_url' => $thread['github_issue_url'], 'state' => 'open']
        );
        $changes = json_decode($this->db->query('SELECT changes_json FROM audit_log')->fetchColumn(), true);
        $this->assertSame(['old' => 'error', 'new' => 'synced'], $changes['sync_status']);
        $this->assertNull($changes['sync_error']['new']);
    }

    public function testThreadAuditSkipsTimestampOnlyChangesButKeepsRealEdits(): void
    {
        $id = (int)$this->makeLinkedThread()['id'];
        $this->db->exec('DELETE FROM audit_log');
        $this->db->exec("UPDATE page_feedback_threads SET updated_at = '2020-01-01 00:00:00' WHERE id = $id");
        $this->db->exec("UPDATE page_feedback_threads SET note_body = note_body WHERE id = $id");
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());

        $this->db->exec("UPDATE page_feedback_threads
            SET note_body = 'Revised feedback', updated_at = '2020-01-02 00:00:00' WHERE id = $id");
        $changes = json_decode($this->db->query('SELECT changes_json FROM audit_log')->fetchColumn(), true);
        $this->assertSame('Revised feedback', $changes['note_body']['new']);
        $this->assertSame('2020-01-02 00:00:00', $changes['updated_at']['new']);
    }

    public function testStatusMapperClosesOpenThreadWhenIssueClosed(): void
    {
        // GitHub close maps every active local status to closed.
        $this->assertSame('closed', mapGitHubIssueStateToPageFeedbackStatus('closed', 'new'));
        $this->assertSame('closed', mapGitHubIssueStateToPageFeedbackStatus('closed', 'backlog'));
        $this->assertSame('closed', mapGitHubIssueStateToPageFeedbackStatus('closed', 'in_progress'));
    }

    public function testStatusMapperPreservesAlreadyClosedStates(): void
    {
        $this->assertSame('closed', mapGitHubIssueStateToPageFeedbackStatus('closed', 'closed'));
        $this->assertSame('archived', mapGitHubIssueStateToPageFeedbackStatus('closed', 'archived'));
    }

    public function testStatusMapperReopensClosedThreadIntoBacklog(): void
    {
        // GitHub reopen drops a closed thread back into the backlog lane
        // (safer than the untriaged "new" lane); archived is sticky.
        $this->assertSame('backlog', mapGitHubIssueStateToPageFeedbackStatus('open', 'closed'));
        $this->assertSame('archived', mapGitHubIssueStateToPageFeedbackStatus('open', 'archived'));
    }

    public function testStatusMapperPreservesOpenLocalStates(): void
    {
        $this->assertSame('new', mapGitHubIssueStateToPageFeedbackStatus('open', 'new'));
        $this->assertSame('backlog', mapGitHubIssueStateToPageFeedbackStatus('open', 'backlog'));
        $this->assertSame('in_progress', mapGitHubIssueStateToPageFeedbackStatus('open', 'in_progress'));
    }

    public function testPullClosedIssueResolvesLocalThread(): void
    {
        $thread = $this->makeLinkedThread();

        $this->installHook([
            // GET issue
            ['status' => 200, 'body' => [
                'number' => 142,
                'state' => 'closed',
                'html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/142',
                'labels' => [['name' => 'page-feedback']],
            ]],
            // GET comments
            ['status' => 200, 'body' => []],
        ]);

        $result = pullPageFeedbackThreadFromGitHub($this->db, (int)$thread['id']);

        $this->assertTrue($result['ok']);
        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('closed', $reloaded['status']);
        $this->assertSame('closed', $reloaded['github_state']);
        $this->assertNotEmpty($reloaded['resolved_at']);
    }

    public function testPullReopenedIssuePreservesAdvancedLocalState(): void
    {
        $thread = $this->makeLinkedThread();
        setPageFeedbackStatus($this->db, (int)$thread['id'], 'in_progress', 'TEST002');

        $this->installHook([
            ['status' => 200, 'body' => ['number' => 142, 'state' => 'open', 'html_url' => '']],
            ['status' => 200, 'body' => []],
        ]);

        $result = pullPageFeedbackThreadFromGitHub($this->db, (int)$thread['id']);

        $this->assertTrue($result['ok']);
        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('in_progress', $reloaded['status']);
    }

    public function testPullImportsGitHubCommentsOnce(): void
    {
        $thread = $this->makeLinkedThread();

        $payload = [
            ['status' => 200, 'body' => ['number' => 142, 'state' => 'open', 'html_url' => '']],
            ['status' => 200, 'body' => [
                [
                    'id' => 9001,
                    'body' => 'Looks good to me.',
                    'html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/142#issuecomment-9001',
                    'user' => ['login' => 'bcgov-bot'],
                    'created_at' => '2026-04-28T10:11:12Z',
                ],
                [
                    'id' => 9002,
                    'body' => 'Confirmed in production.',
                    'html_url' => '',
                    'user' => ['login' => 'reviewer'],
                    'created_at' => '2026-04-28T10:15:00Z',
                ],
            ]],
        ];

        $this->installHook($payload);
        $first = pullPageFeedbackThreadFromGitHub($this->db, (int)$thread['id']);
        $this->assertTrue($first['ok']);
        $this->assertSame(2, $first['data']['comments_imported']);

        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertCount(2, $reloaded['comments']);
        $sources = array_column($reloaded['comments'], 'source');
        $this->assertSame(['github', 'github'], $sources);

        // Re-pull with same payload — no new comments inserted.
        $this->capturedRequests = [];
        $this->installHook($payload);
        $second = pullPageFeedbackThreadFromGitHub($this->db, (int)$thread['id']);
        $this->assertTrue($second['ok']);
        $this->assertSame(0, $second['data']['comments_imported']);

        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertCount(2, $reloaded['comments']);
    }

    public function testPullMarksMissingIssueOrphaned(): void
    {
        $thread = $this->makeLinkedThread();

        $this->installHook([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
        ]);

        $result = pullPageFeedbackThreadFromGitHub($this->db, (int)$thread['id']);

        $this->assertFalse($result['ok']);
        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('orphaned', $reloaded['sync_status']);
    }

    public function testPullSkipsThreadsWithoutLink(): void
    {
        $thread = $this->makeThread();
        $result = pullPageFeedbackThreadFromGitHub($this->db, (int)$thread['id']);
        $this->assertFalse($result['ok']);
        $this->assertSame('not_linked', $result['error']);
        $this->assertEmpty($this->capturedRequests);
    }

    public function testRepairThreadRecoversWhenIssueExists(): void
    {
        $thread = $this->makeLinkedThread();
        markPageFeedbackThreadSyncStatus($this->db, (int)$thread['id'], 'error', 'Earlier failure');

        $this->installHook([
            ['status' => 200, 'body' => [
                'number' => 142,
                'state' => 'open',
                'html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/142',
            ]],
        ]);

        $result = repairPageFeedbackThreadSync($this->db, (int)$thread['id']);

        $this->assertTrue($result['ok']);
        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('synced', $reloaded['sync_status']);
        $this->assertNull($reloaded['sync_error']);
    }

    public function testRepairThreadMarksOrphanedOnMissingIssue(): void
    {
        $thread = $this->makeLinkedThread();

        $this->installHook([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
        ]);

        $result = repairPageFeedbackThreadSync($this->db, (int)$thread['id']);

        $this->assertFalse($result['ok']);
        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('orphaned', $reloaded['sync_status']);
    }

    public function testRunPageFeedbackPullProcessesLinkedThreads(): void
    {
        require_once __DIR__ . '/../../tools/page-feedback-pull.php';

        $thread = $this->makeLinkedThread();

        $this->installHook([
            ['status' => 200, 'body' => ['number' => 142, 'state' => 'closed', 'html_url' => '']],
            ['status' => 200, 'body' => []],
        ]);

        $result = runPageFeedbackPull($this->db);

        $this->assertSame(1, $result['processed']);
        $this->assertSame(0, $result['failed']);
        $this->assertContains((int)$thread['id'], $result['thread_ids']);

        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('closed', $reloaded['status']);

        $run = $this->db->query("SELECT * FROM page_feedback_sync_runs WHERE direction='pull' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertSame('success', $run['status']);
    }

    public function testRunPageFeedbackPullSkipsArchivedAndOrphaned(): void
    {
        require_once __DIR__ . '/../../tools/page-feedback-pull.php';

        $thread = $this->makeLinkedThread();
        $this->db->prepare("UPDATE page_feedback_threads SET status = 'archived' WHERE id = :id")
            ->execute([':id' => (int)$thread['id']]);

        $result = runPageFeedbackPull($this->db);

        $this->assertSame(0, $result['processed']);
        $this->assertEmpty($this->capturedRequests);
    }

    public function testRunPageFeedbackRepairCatchesMissingIssues(): void
    {
        require_once __DIR__ . '/../../tools/page-feedback-repair.php';

        $thread = $this->makeLinkedThread();
        markPageFeedbackThreadSyncStatus($this->db, (int)$thread['id'], 'error', 'Earlier failure');

        $this->installHook([
            ['status' => 404, 'body' => ['message' => 'Not Found']],
        ]);

        $result = runPageFeedbackRepair($this->db);

        $this->assertSame(0, $result['processed']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(1, $result['orphaned']);

        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('orphaned', $reloaded['sync_status']);
    }

    public function testGetSyncRunsForThreadFiltersByThreadIdInLogJson(): void
    {
        $thread = $this->makeLinkedThread();
        $other = $this->makeThread(['page_path' => '/other.php']);

        $insert = $this->db->prepare("
            INSERT INTO page_feedback_sync_runs
                (direction, status, started_at, finished_at, items_processed, items_failed, log_json)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        // Run that touched our thread alongside another thread.
        $insert->execute([
            'push', 'success', '2026-04-28 10:00:00', '2026-04-28 10:00:01',
            2, 0, json_encode(['thread_ids' => [(int)$thread['id'], (int)$other['id']], 'errors' => []]),
        ]);
        // Run that did not touch our thread.
        $insert->execute([
            'pull', 'success', '2026-04-28 11:00:00', '2026-04-28 11:00:01',
            1, 0, json_encode(['thread_ids' => [(int)$other['id']], 'errors' => []]),
        ]);
        // A solo-thread run.
        $insert->execute([
            'repair', 'partial', '2026-04-28 12:00:00', '2026-04-28 12:00:01',
            1, 1, json_encode(['thread_ids' => [(int)$thread['id']], 'errors' => []]),
        ]);

        $runs = getPageFeedbackSyncRunsForThread($this->db, (int)$thread['id']);

        $directions = array_column($runs, 'direction');
        $this->assertContains('push', $directions);
        $this->assertContains('repair', $directions);
        $this->assertNotContains('pull', $directions);
    }

    public function testRunPageFeedbackRepairRecoversErroredThread(): void
    {
        require_once __DIR__ . '/../../tools/page-feedback-repair.php';

        $thread = $this->makeLinkedThread();
        markPageFeedbackThreadSyncStatus($this->db, (int)$thread['id'], 'error', 'Earlier failure');

        $this->installHook([
            ['status' => 200, 'body' => ['number' => 142, 'state' => 'open', 'html_url' => '']],
        ]);

        $result = runPageFeedbackRepair($this->db);

        $this->assertSame(1, $result['processed']);
        $this->assertSame(0, $result['failed']);

        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('synced', $reloaded['sync_status']);
    }

    // ===== Project (Projects v2) integration =====

    public function testPushDoesNotCallProjectApiWhenProjectNotConfigured(): void
    {
        $thread = $this->makeThread();

        $this->installHook([
            ['status' => 201, 'body' => [
                'number' => 142,
                'html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/142',
                'node_id' => 'I_kw142',
                'state' => 'open',
            ]],
        ]);

        $result = pushPageFeedbackThreadToGitHub($this->db, (int)$thread['id']);
        $this->assertTrue($result['ok']);

        // Only the issue create — no GraphQL traffic.
        $this->assertCount(1, $this->capturedRequests);
        foreach ($this->capturedRequests as $req) {
            $this->assertStringNotContainsString('/graphql', $req['url']);
        }
    }

    public function testPushResolvesAndCachesProjectNodeIdThenAddsItem(): void
    {
        setAppSetting('page_feedback_github_project_owner', 'PSA-Corporate-Learning-Branch');
        setAppSetting('page_feedback_github_project_number', '7');

        $thread = $this->makeThread();

        $this->installHook([
            // 1. POST /repos/.../issues
            ['status' => 201, 'body' => [
                'number' => 142,
                'html_url' => 'https://github.com/PSA-Corporate-Learning-Branch/lsapp-feedback/issues/142',
                'node_id' => 'I_kw142',
                'state' => 'open',
            ]],
            // 2. GraphQL: resolve project node id (org branch hits)
            ['status' => 200, 'body' => [
                'data' => [
                    'organization' => ['projectV2' => ['id' => 'PVT_proj_xyz']],
                    'user' => null,
                ],
            ]],
            // 3. GraphQL: addProjectV2ItemById
            ['status' => 200, 'body' => [
                'data' => ['addProjectV2ItemById' => ['item' => ['id' => 'PVTI_abc']]],
            ]],
        ]);

        $result = pushPageFeedbackThreadToGitHub($this->db, (int)$thread['id']);
        $this->assertTrue($result['ok']);

        $this->assertCount(3, $this->capturedRequests);
        $this->assertStringEndsWith('/graphql', $this->capturedRequests[1]['url']);
        $this->assertStringEndsWith('/graphql', $this->capturedRequests[2]['url']);

        $resolveBody = json_decode((string)$this->capturedRequests[1]['body'], true);
        $this->assertStringContainsString('projectV2(number: $number)', $resolveBody['query']);
        $this->assertSame('PSA-Corporate-Learning-Branch', $resolveBody['variables']['owner']);
        $this->assertSame(7, $resolveBody['variables']['number']);

        $addBody = json_decode((string)$this->capturedRequests[2]['body'], true);
        $this->assertStringContainsString('addProjectV2ItemById', $addBody['query']);
        $this->assertSame('PVT_proj_xyz', $addBody['variables']['projectId']);
        $this->assertSame('I_kw142', $addBody['variables']['contentId']);

        // Cached for next push.
        $this->assertSame('PVT_proj_xyz', getAppSetting('page_feedback_github_project_node_id'));

        // Thread still marked synced cleanly.
        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('synced', $reloaded['sync_status']);
        $this->assertEmpty($reloaded['sync_error']);
    }

    public function testPushUsesCachedProjectNodeIdAndSkipsResolve(): void
    {
        setAppSetting('page_feedback_github_project_owner', 'PSA-Corporate-Learning-Branch');
        setAppSetting('page_feedback_github_project_number', '7');
        setAppSetting('page_feedback_github_project_node_id', 'PVT_cached');

        $thread = $this->makeThread();

        $this->installHook([
            ['status' => 201, 'body' => [
                'number' => 143, 'html_url' => '', 'node_id' => 'I_kw143', 'state' => 'open',
            ]],
            ['status' => 200, 'body' => [
                'data' => ['addProjectV2ItemById' => ['item' => ['id' => 'PVTI_def']]],
            ]],
        ]);

        $result = pushPageFeedbackThreadToGitHub($this->db, (int)$thread['id']);
        $this->assertTrue($result['ok']);

        // Two requests only: issue create + add-item. No resolve query.
        $this->assertCount(2, $this->capturedRequests);
        $addBody = json_decode((string)$this->capturedRequests[1]['body'], true);
        $this->assertStringContainsString('addProjectV2ItemById', $addBody['query']);
        $this->assertSame('PVT_cached', $addBody['variables']['projectId']);
    }

    public function testPushFallsBackToUserProjectWhenOrgIsNull(): void
    {
        setAppSetting('page_feedback_github_project_owner', 'some-user');
        setAppSetting('page_feedback_github_project_number', '3');

        $thread = $this->makeThread();

        $this->installHook([
            ['status' => 201, 'body' => [
                'number' => 144, 'html_url' => '', 'node_id' => 'I_kw144', 'state' => 'open',
            ]],
            ['status' => 200, 'body' => [
                'data' => [
                    'organization' => null,
                    'user' => ['projectV2' => ['id' => 'PVT_user']],
                ],
            ]],
            ['status' => 200, 'body' => [
                'data' => ['addProjectV2ItemById' => ['item' => ['id' => 'PVTI_xyz']]],
            ]],
        ]);

        $result = pushPageFeedbackThreadToGitHub($this->db, (int)$thread['id']);
        $this->assertTrue($result['ok']);
        $this->assertSame('PVT_user', getAppSetting('page_feedback_github_project_node_id'));
    }

    public function testPushDoesNotCallProjectApiOnUpdate(): void
    {
        setAppSetting('page_feedback_github_project_owner', 'PSA-Corporate-Learning-Branch');
        setAppSetting('page_feedback_github_project_number', '7');
        setAppSetting('page_feedback_github_project_node_id', 'PVT_cached');

        $thread = $this->makeThread();
        $this->db->prepare("
            UPDATE page_feedback_threads
            SET github_owner = 'PSA-Corporate-Learning-Branch',
                github_repo = 'lsapp-feedback',
                github_issue_number = 99,
                github_issue_url = 'https://github.com/x/y/issues/99',
                github_issue_node_id = 'I_existing',
                sync_status = 'synced'
            WHERE id = :id
        ")->execute([':id' => (int)$thread['id']]);

        $this->installHook([
            ['status' => 200, 'body' => [
                'number' => 99, 'html_url' => '', 'state' => 'open', 'node_id' => 'I_existing',
            ]],
        ]);

        $result = pushPageFeedbackThreadToGitHub($this->db, (int)$thread['id']);
        $this->assertTrue($result['ok']);

        // PATCH only — no GraphQL.
        $this->assertCount(1, $this->capturedRequests);
        $this->assertSame('PATCH', $this->capturedRequests[0]['method']);
    }

    public function testPushIgnoresAlternateBranchNoiseWhenOrgBranchResolved(): void
    {
        // Real GitHub behaviour: when the owner is an org, the user branch of
        // the resolve query errors with "Could not resolve to a User..." — but
        // the org branch returns data fine. We must use the data, not bail.
        setAppSetting('page_feedback_github_project_owner', 'PSA-Corporate-Learning-Branch');
        setAppSetting('page_feedback_github_project_number', '7');

        $thread = $this->makeThread();

        $this->installHook([
            ['status' => 201, 'body' => [
                'number' => 146, 'html_url' => '', 'node_id' => 'I_kw146', 'state' => 'open',
            ]],
            ['status' => 200, 'body' => [
                'data' => [
                    'organization' => ['projectV2' => ['id' => 'PVT_org']],
                    'user' => null,
                ],
                'errors' => [[
                    'type' => 'NOT_FOUND',
                    'path' => ['user'],
                    'message' => "Could not resolve to a User with the login of 'PSA-Corporate-Learning-Branch'.",
                ]],
            ]],
            ['status' => 200, 'body' => [
                'data' => ['addProjectV2ItemById' => ['item' => ['id' => 'PVTI_ok']]],
            ]],
        ]);

        $result = pushPageFeedbackThreadToGitHub($this->db, (int)$thread['id']);
        $this->assertTrue($result['ok']);

        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame('synced', $reloaded['sync_status']);
        $this->assertEmpty($reloaded['sync_error']);
        $this->assertSame('PVT_org', getAppSetting('page_feedback_github_project_node_id'));

        // Three calls total: issue create + resolve + add item.
        $this->assertCount(3, $this->capturedRequests);
    }

    public function testPushReportsProjectNotFoundWhenBothBranchesNull(): void
    {
        // Both branches null + noise errors → real "project not found", and
        // we should not pollute the message with alternate-branch noise.
        setAppSetting('page_feedback_github_project_owner', 'PSA-Corporate-Learning-Branch');
        setAppSetting('page_feedback_github_project_number', '999');

        $thread = $this->makeThread();

        $this->installHook([
            ['status' => 201, 'body' => [
                'number' => 147, 'html_url' => '', 'node_id' => 'I_kw147', 'state' => 'open',
            ]],
            ['status' => 200, 'body' => [
                'data' => [
                    'organization' => ['projectV2' => null],
                    'user' => null,
                ],
                'errors' => [[
                    'type' => 'NOT_FOUND',
                    'message' => "Could not resolve to a User with the login of 'PSA-Corporate-Learning-Branch'.",
                ]],
            ]],
        ]);

        $result = pushPageFeedbackThreadToGitHub($this->db, (int)$thread['id']);
        $this->assertTrue($result['ok']); // issue still created

        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertNotEmpty($reloaded['sync_error']);
        $this->assertStringNotContainsString('Could not resolve to a User', (string)$reloaded['sync_error']);
        $this->assertStringContainsString('not found', strtolower((string)$reloaded['sync_error']));
        // Cache must NOT be populated.
        $this->assertNull(getAppSetting('page_feedback_github_project_node_id'));
    }

    public function testPushSucceedsWhenProjectAddFailsButRecordsSoftSyncError(): void
    {
        setAppSetting('page_feedback_github_project_owner', 'PSA-Corporate-Learning-Branch');
        setAppSetting('page_feedback_github_project_number', '7');
        setAppSetting('page_feedback_github_project_node_id', 'PVT_cached');

        $thread = $this->makeThread();

        $this->installHook([
            ['status' => 201, 'body' => [
                'number' => 145, 'html_url' => '', 'node_id' => 'I_kw145', 'state' => 'open',
            ]],
            ['status' => 200, 'body' => [
                'errors' => [['message' => 'Resource not accessible by integration']],
            ]],
        ]);

        $result = pushPageFeedbackThreadToGitHub($this->db, (int)$thread['id']);

        // Issue create succeeded — overall result still ok.
        $this->assertTrue($result['ok']);

        $reloaded = getPageFeedbackThread($this->db, (int)$thread['id']);
        $this->assertSame(145, (int)$reloaded['github_issue_number']);
        $this->assertSame('synced', $reloaded['sync_status']);
        // But the soft warning is on the row.
        $this->assertNotEmpty($reloaded['sync_error']);
        $this->assertStringContainsString('project', strtolower((string)$reloaded['sync_error']));
    }
}
