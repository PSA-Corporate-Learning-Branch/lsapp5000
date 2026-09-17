<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class SessionRecoveryTest extends TestCase
{
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testExpiredNoteCanBeRenewedAndExplicitlyResubmitted(): void
    {
        $post = ['action' => 'add_note', 'note' => 'Keep this draft', 'csrf_token' => 'expired-token'];
        $server = ['HTTP_HX_REQUEST' => 'true'];
        $rejected = $this->requestPage('course.php', ['id' => 'COURSE001'], $post, $server);
        $this->assertSame(403, $rejected['status']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM courses_notes')->fetchColumn());

        $renewed = $this->requestPage('session-refresh.php', [], [], [
            'HTTP_X_LSAPP_USER' => 'test001',
        ], $rejected['session']);
        $this->assertSame(200, $renewed['status']);
        $token = json_decode($renewed['body'], true)['csrf_token'];
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $this->assertNotSame('expired-token', $token);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM courses_notes')->fetchColumn());

        $post['csrf_token'] = $token;
        $saved = $this->requestPage('course.php', ['id' => 'COURSE001'], $post, $server, $renewed['session']);
        $this->assertSame(200, $saved['status']);
        $this->assertSame(['Keep this draft'], $this->db->query('SELECT note FROM courses_notes')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testExpiredFeedbackRejectsWriteThenAcceptsRenewedToken(): void
    {
        $payload = json_encode([
            'page_url' => 'https://example.test/lsapp/course.php?id=COURSE001',
            'page_path' => '/lsapp/course.php',
            'note_body' => 'Keep my feedback',
        ]);
        $server = ['HTTP_X_CSRF_TOKEN' => 'expired-token', 'CONTENT_TYPE' => 'application/json'];
        $rejected = $this->requestPage('feedback/api.php', ['action' => 'create'], [], $server, [], [], 'POST', $payload);
        $this->assertSame(403, $rejected['status']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM page_feedback_threads')->fetchColumn());

        $renewed = $this->requestPage('session-refresh.php', [], [], ['HTTP_X_LSAPP_USER' => 'TEST001'], $rejected['session']);
        $server['HTTP_X_CSRF_TOKEN'] = json_decode($renewed['body'], true)['csrf_token'];
        $saved = $this->requestPage('feedback/api.php', ['action' => 'create'], [], $server, $renewed['session'], [], 'POST', $payload);
        $this->assertSame(201, $saved['status']);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM page_feedback_threads')->fetchColumn());
    }

    public function testDemotedSuperCannotRestoreOwnRoleFromStaleSession(): void
    {
        $signedIn = $this->requestPage('session-refresh.php', [], [], [
            'REMOTE_USER' => 'IDIR\\TEST002',
            'HTTP_X_LSAPP_USER' => 'TEST002',
        ]);
        $session = $signedIn['session'];
        $this->assertSame(2, $session['user_data']['role_level']);

        $this->db->exec("UPDATE people SET role_level = 1, super = '0' WHERE idir = 'TEST002'");
        $response = $this->requestPage('person_edit.php', ['id' => 'TEST002'], [
            'name' => 'Test User 2',
            'email' => 'test2@example.com',
            'status' => 'Active',
            'role_level' => '2',
            'csrf_token' => $session['csrf_token'],
        ], ['REMOTE_USER' => 'IDIR\\TEST002'], $session);

        $this->assertSame(1, (int)$this->db->query("SELECT role_level FROM people WHERE idir = 'TEST002'")->fetchColumn());
        $this->assertSame(1, $response['session']['user_data']['role_level']);
        $this->assertSame($session['csrf_token'], $response['session']['csrf_token']);
    }

    public function testChangedAccountKindIsAppliedToExistingSession(): void
    {
        $signedIn = $this->requestPage('session-refresh.php', [], [], ['HTTP_X_LSAPP_USER' => 'TEST001']);
        $this->db->exec("UPDATE people SET account_type = 'partner' WHERE idir = 'TEST001'");
        $response = $this->requestPage('session-refresh.php', [], [], ['HTTP_X_LSAPP_USER' => 'TEST001'], $signedIn['session']);
        $this->assertSame(403, $response['status']);
        $this->assertArrayNotHasKey('csrf_token', json_decode($response['body'], true));
    }

    public function testRemovedUserCannotUseCachedAuthentication(): void
    {
        $signedIn = $this->requestPage('session-refresh.php', [], [], [
            'REMOTE_USER' => 'IDIR\\TEST003',
            'HTTP_X_LSAPP_USER' => 'TEST003',
        ]);
        $this->db->exec("DELETE FROM people WHERE idir = 'TEST003'");
        $response = $this->requestPage('session-refresh.php', [], [], [
            'REMOTE_USER' => 'IDIR\\TEST003',
            'HTTP_X_LSAPP_USER' => 'TEST003',
        ], $signedIn['session']);
        $this->assertSame(401, $response['status']);
        $this->assertArrayNotHasKey('authenticated', $response['session']);
    }

    /** @return array<string, array{array<string, string>, int}> */
    public static function rejectedRenewals(): array
    {
        return [
            'missing identity header' => [[], 403],
            'account changed' => [['HTTP_X_LSAPP_USER' => 'TEST002'], 409],
            'cross-site' => [['HTTP_X_LSAPP_USER' => 'TEST001', 'HTTP_SEC_FETCH_SITE' => 'cross-site'], 403],
            'not authenticated' => [['HTTP_X_LSAPP_USER' => 'TEST001', 'REMOTE_USER' => ''], 401],
        ];
    }

    /** @dataProvider rejectedRenewals */
    public function testRenewalDoesNotExposeTokenWithoutMatchingAccess(array $server, int $status): void
    {
        $response = $this->requestPage('session-refresh.php', [], [], $server);
        $this->assertSame($status, $response['status']);
        $this->assertArrayNotHasKey('csrf_token', json_decode($response['body'], true));
    }

    public function testRenewalRejectsPost(): void
    {
        $response = $this->requestPage('session-refresh.php', [], [], ['HTTP_X_LSAPP_USER' => 'TEST001'], [], [], 'POST');
        $this->assertSame(405, $response['status']);
    }
}
