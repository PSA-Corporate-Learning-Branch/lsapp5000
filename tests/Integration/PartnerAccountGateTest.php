<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Issue #453 phase 2: partner administrators live in `people` so there is one
 * identity store, but a `people` row grants role_level 0 — which is the entire
 * internal app (staff directory, teams, leave calendar, course/class data).
 *
 * `requireAuth()` is the single chokepoint that keeps them out. This pins the
 * gate from the outside, at the only boundary that matters: whether internal
 * page content can reach a partner account.
 *
 * Note it asserts on the body rather than the redirect. requireAuth() bounces
 * with header('Location: …'), but the render harness runs pages under the CLI
 * SAPI, where header() is a no-op and headers_list() is always empty — the
 * redirect is genuinely unobservable here. The destination is pinned instead by
 * the pure helpers in PartnerAccountRoutingTest.
 *
 * The LearningHUB never calls requireAuth() — it authenticates through
 * hubGetAuthenticatedIdir() — so this cannot lock partners out of the one app
 * they are supposed to use.
 */
class PartnerAccountGateTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        // A partner admin: a real person, in people, with no internal standing.
        $this->db->exec(
            "INSERT INTO people (idir, name, email, status, role_level, account_type)
             VALUES ('hubpartner', 'Hub Partner', 'hub.partner@gov.bc.ca', 'Active', 0, 'partner')"
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function internalPageProvider(): array
    {
        // Page, plus a string that only appears once the page really rendered.
        return [
            'dashboard' => ['index.php', '</html>'],
            'courses' => ['courses.php', '</html>'],
            'people directory' => ['people.php', '</html>'],
            'teams' => ['teams.php', '</html>'],
            'search' => ['search.php', '</html>'],
            'leave calendar' => ['timeoff/index.php', '</html>'],
        ];
    }

    /**
     * @dataProvider internalPageProvider
     */
    public function testPartnerAccountGetsNoInternalPageContent(string $page, string $marker): void
    {
        $response = $this->requestPage($page, [], [], ['REMOTE_USER' => 'IDIR\\hubpartner']);

        $this->assertNull($response['error'], "$page must exit cleanly, not fatal");
        $this->assertStringNotContainsString(
            $marker,
            (string)$response['body'],
            "$page must not render for a partner account"
        );
        $this->assertSame(
            '',
            trim((string)$response['body']),
            "$page must emit nothing at all for a partner account"
        );
    }

    /**
     * The gate must key on account_type, not on role_level — an ordinary staff
     * user sits at the same role_level 0 and must still get the page. Without
     * this, a bug that bounced everyone would look like a passing test suite.
     */
    public function testStaffAccountAtSameRoleLevelStillRenders(): void
    {
        $response = $this->requestPage('courses.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertPageRenders($response);
        $this->assertStringContainsString('</html>', (string)$response['body']);
    }

    /**
     * requireAuth() is NOT in fact the only door. feedback/api.php is a JSON
     * controller that never calls it — its gate is canViewPageFeedback(), which
     * was a bare isAuthenticated() and so answered "yes" to anyone holding a
     * people row. That is precisely the assumption #453 invalidates.
     *
     * Left unfixed, the phase 3 backfill would silently hand every partner
     * administrator a read feed of internal feedback notes: note bodies, page
     * paths, and staff IDIRs in created_by.
     */
    public function testPartnerAccountCannotReadInternalFeedbackThreads(): void
    {
        $this->seedInternalThread();

        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'list'],
            [],
            ['REMOTE_USER' => 'IDIR\\hubpartner']
        );

        $this->assertSame(401, $response['status'], 'the feedback API must reject a partner account');
        $this->assertStringNotContainsString('SECRET-BODY-internal-only', (string)$response['body']);
    }

    public function testPartnerAccountCannotCreateFeedbackThreads(): void
    {
        $before = (int)$this->db->query("SELECT COUNT(*) FROM page_feedback_threads")->fetchColumn();

        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'create'],
            ['note_body' => 'injected by a partner'],
            ['REMOTE_USER' => 'IDIR\\hubpartner']
        );

        // Assert the status too: an unchanged row count alone would also be
        // satisfied by the CSRF check further down, which is not the guarantee
        // this test is named after.
        $this->assertSame(401, $response['status'], 'the partner must be turned away at the door');

        $after = (int)$this->db->query("SELECT COUNT(*) FROM page_feedback_threads")->fetchColumn();
        $this->assertSame($before, $after, 'a partner account must not be able to write feedback');
    }

    /**
     * The fix must close the door on partners without closing it on staff — a
     * capability function that returned false for everyone would satisfy the two
     * tests above and break the feature.
     */
    public function testStaffCanStillReadFeedbackThreads(): void
    {
        $this->seedInternalThread();

        $response = $this->requestPage(
            'feedback/api.php',
            ['action' => 'list'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertSame(200, $response['status'], 'staff must still reach the feedback API');
        $this->assertStringContainsString('SECRET-BODY-internal-only', (string)$response['body']);
    }

    private function seedInternalThread(): void
    {
        $this->db->exec(
            "INSERT INTO page_feedback_threads
                 (page_url, page_path, page_title, note_title, note_body, status, created_by)
             VALUES ('/lsapp/documentation/docs/runbook.md', 'docs/runbook.md', 'Internal Runbook',
                     'SECRET-TITLE', 'SECRET-BODY-internal-only', 'new', 'TEST001')"
        );
    }
}
