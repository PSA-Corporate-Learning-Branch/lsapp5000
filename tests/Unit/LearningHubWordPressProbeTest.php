<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/learninghub_auth_probe.php';
require_once __DIR__ . '/../../includes/learninghub_wordpress_probe.php';

final class LearningHubWordPressProbeTest extends TestCase
{
    private const LOGIN = <<<'HTML'
        <form id="loginform" method="post" action="https://corporatelearning.gww.gov.bc.ca/learninghub/wp-login.php">
            <input name="log" type="text">
            <input name="pwd" type="password">
            <input name="redirect_to" type="hidden" value="https://example.com/unwanted">
            <input name="testcookie" type="hidden" value="1">
            <input name="wp-submit" type="submit" value="Log In">
        </form>
        HTML;
    private const PROFILE = <<<'HTML'
        <form id="your-profile" method="post">
            <input name="_wpnonce" type="hidden" value="profile-secret">
            <input name="user_id" type="hidden" value="42">
        </form>
        HTML;
    private const CREDS = ['LH_USER' => 'fake-wp-user', 'LH_PASS' => 'fake-wp-password'];

    private function syncPage(): string
    {
        $config = json_encode([
            'url' => LEARNINGHUB_PROBE_WP_AJAX,
            'nonce' => 'abc1234567',
            'status' => ['stage' => 'idle'],
        ]);
        return '<button id="learninghub-sync-start">Start Systems Sync</button>'
            . '<script>var learninghubSync = ' . $config . ';</script>';
    }

    private function response(string $body = '', int $status = 200, string $location = ''): array
    {
        return ['status' => $status, 'body' => $body, 'content_type' => 'text/html', 'location' => $location];
    }

    public function testSuccessfulCheckPostsOnlyLoginAndDoesNotSubmitSyncOrAccountChanges(): void
    {
        $responses = [
            $this->response(self::LOGIN),
            $this->response('', 302, LEARNINGHUB_PROBE_WP_LOGIN . '?action=confirm_admin_email'),
            $this->response(self::PROFILE),
            $this->response($this->syncPage()),
        ];
        $calls = [];
        $logs = [];
        $result = learningHubWordPressProbeRun(static function ($url, $fields) use (&$calls, &$responses) {
            $calls[] = [$url, $fields];
            return array_shift($responses);
        }, static function ($message) use (&$logs): void {
            $logs[] = $message;
        }, self::CREDS);
        self::assertSame(0, $result);
        self::assertSame([
            LEARNINGHUB_PROBE_WP_LOGIN, LEARNINGHUB_PROBE_WP_LOGIN,
            LEARNINGHUB_PROBE_WP_PROFILE, LEARNINGHUB_PROBE_WP_SYNC,
        ], array_column($calls, 0));
        self::assertCount(1, array_filter($calls, static fn ($call) => $call[1] !== null));
        self::assertSame('fake-wp-user', $calls[1][1]['log']);
        self::assertSame('fake-wp-password', $calls[1][1]['pwd']);
        self::assertSame(LEARNINGHUB_PROBE_WP_PROFILE, $calls[1][1]['redirect_to']);
        foreach (['fake-wp-user', 'fake-wp-password', 'abc1234567', 'profile-secret'] as $secret) {
            self::assertStringNotContainsString($secret, implode("\n", $logs));
        }
    }

    public function testFailedLoginWithHttp200IsNotSuccessAndIsNeverRetried(): void
    {
        $responses = [
            $this->response(self::LOGIN),
            $this->response(self::LOGIN),
            $this->response(self::LOGIN),
        ];
        $posts = 0;
        $result = learningHubWordPressProbeRun(static function ($url, $fields) use (&$responses, &$posts) {
            $posts += $fields === null ? 0 : 1;
            return array_shift($responses);
        }, static function ($message): void {
        }, self::CREDS);
        self::assertSame(1, $result);
        self::assertSame(1, $posts);
        self::assertSame([], $responses);
    }

    public function testAuthenticatedAccountWithoutBatchedSyncAccessFails(): void
    {
        $responses = [
            $this->response(self::LOGIN),
            $this->response('', 302),
            $this->response(self::PROFILE),
            $this->response('Sorry, you cannot access this page.', 403),
        ];
        $result = learningHubWordPressProbeRun(static function ($url, $fields) use (&$responses) {
            return array_shift($responses);
        }, static function ($message): void {
        }, self::CREDS);
        self::assertSame(1, $result);
        self::assertSame([], $responses);
    }

    public function testWordPressCredentialsCannotBePostedToTheIdirHost(): void
    {
        $this->expectException(RuntimeException::class);
        learningHubWordPressLoginForm(
            str_replace(LEARNINGHUB_PROBE_WP_LOGIN, LEARNINGHUB_PROBE_LOGIN, self::LOGIN),
            LEARNINGHUB_PROBE_WP_LOGIN
        );
    }

    public function testPasswordResetActionIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        learningHubWordPressLoginForm(
            str_replace(LEARNINGHUB_PROBE_WP_LOGIN, LEARNINGHUB_PROBE_WP_LOGIN . '?action=resetpass', self::LOGIN),
            LEARNINGHUB_PROBE_WP_LOGIN
        );
    }

    public function testUnsafeRedirectIsNeverRequested(): void
    {
        $calls = 0;
        try {
            learningHubWordPressRead(function ($url, $fields) use (&$calls) {
                $calls++;
                return $this->response('', 302, 'https://example.com/collect');
            }, static function ($message): void {
            }, LEARNINGHUB_PROBE_WP_PROFILE);
            self::fail('Expected refusal.');
        } catch (RuntimeException $exception) {
            self::assertSame(1, $calls);
        }
    }

    public function testReadRedirectCannotPerformAnAdminAction(): void
    {
        $this->expectException(RuntimeException::class);
        learningHubWordPressValidateUrl(LEARNINGHUB_PROBE_WP_SYNC . '&action=delete');
    }

    public function testProfileNeedsAnAuthenticatedProfileForm(): void
    {
        self::assertTrue(learningHubWordPressIsProfile(self::PROFILE));
        self::assertFalse(learningHubWordPressIsProfile(self::LOGIN));
        self::assertFalse(learningHubWordPressIsProfile(str_replace('value="42"', 'value="0"', self::PROFILE)));
        self::assertFalse(learningHubWordPressIsProfile(''));
    }

    public function testSyncAccessRequiresExpectedNonceAndEndpoint(): void
    {
        self::assertTrue(learningHubWordPressHasSyncAccess($this->syncPage()));
        self::assertFalse(learningHubWordPressHasSyncAccess(str_replace('abc1234567', '', $this->syncPage())));
        self::assertFalse(learningHubWordPressHasSyncAccess(str_replace('corporatelearning.gww.gov.bc.ca', 'example.com', $this->syncPage())));
        self::assertFalse(learningHubWordPressHasSyncAccess('<a>Start Systems Sync</a>'));
        self::assertFalse(learningHubWordPressHasSyncAccess(''));
    }

    public function testMissingCredentialsFailBeforeAnyRequest(): void
    {
        $this->expectExceptionMessage('Set both LH_USER and LH_PASS');
        learningHubWordPressProbeRun(static function ($url, $fields) {
            self::fail('No request should be made.');
        }, static function ($message): void {
        }, ['LH_USER' => 'fake-wp-user']);
    }

    public function testWordPressModeLoadsAllFourKeysButSsoModeIgnoresWordPressKeys(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'lh-wp-probe-test-');
        try {
            file_put_contents($path, "IDIR_USER=fake-idir\nIDIR_PASS=fake-idir-pass\nLH_USER=fake-wp-user\nLH_PASS='fake-wp-password'\n");
            $all = learningHubProbeCredentials($path, true);
            self::assertCount(4, $all);
            self::assertSame('fake-wp-password', $all['LH_PASS']);
            self::assertSame(['IDIR_USER', 'IDIR_PASS'], array_keys(learningHubProbeCredentials($path)));
            file_put_contents($path, "IDIR_USER=fake-idir\nIDIR_PASS=fake-idir-pass\n");
            $this->expectExceptionMessage('Set both LH_USER and LH_PASS');
            learningHubProbeCredentials($path, true);
        } finally {
            unlink($path);
        }
    }
}
