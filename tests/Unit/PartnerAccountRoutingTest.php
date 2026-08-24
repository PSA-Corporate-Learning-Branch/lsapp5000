<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Issue #453 phase 2: the two pure decisions behind the partner gate.
 *
 * `requireAuth()` and onboarding.php both end in header()+exit, which the CLI
 * SAPI discards, so the decisions are pinned here rather than through a rendered
 * page. PartnerAccountGateTest covers the observable half — that no internal
 * content reaches a partner.
 */
class PartnerAccountRoutingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        // Order matters. auth.php pulls db_connection.php at FILE scope, whose
        // top-level code rebinds $GLOBALS['db'] to a fresh PDO against
        // TEST_DB_PATH — an empty file. require_once fires once per process, so
        // binding $db before the require left only the FIRST test in this class
        // querying an empty database ("no such table: people"), which surfaced
        // as getAccountType() returning 'staff' instead of 'partner'. The class
        // passed inside the full suite (an earlier class had already loaded
        // auth.php) and failed when run alone. Bind AFTER the requires.
        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/auth.php';
        require_once __DIR__ . '/../../includes/onboarding_helpers.php';

        $GLOBALS['db'] = $this->db;
        global $db;
        $db = $this->db;

        // isAuthenticated() hardens the session on first sign-in, and
        // session_regenerate_id() warns if no session is active. Keep one open.
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        $_SESSION = [];
        unset($_SERVER['REMOTE_USER'], $_SERVER['PHP_AUTH_USER']);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        unset($_SERVER['REMOTE_USER'], $_SERVER['PHP_AUTH_USER']);
        parent::tearDown();
    }

    private function signIn(string $idir, string $accountType): void
    {
        $this->db->prepare(
            "INSERT INTO people (idir, name, status, role_level, account_type) VALUES (?, ?, 'Active', 0, ?)"
        )->execute([$idir, ucfirst($accountType) . ' Person', $accountType]);

        $_SERVER['REMOTE_USER'] = 'IDIR\\' . $idir;
    }

    public function testPartnerAccountIsRecognized(): void
    {
        $this->signIn('routepartner', 'partner');
        $this->assertSame('partner', getAccountType());
        $this->assertTrue(isPartnerAccount());
    }

    public function testStaffAccountIsNotAPartner(): void
    {
        $this->signIn('routestaff', 'staff');
        $this->assertSame('staff', getAccountType());
        $this->assertFalse(isPartnerAccount());
    }

    public function testExternalShellRowIsNotAPartner(): void
    {
        $this->signIn('routeext', 'external');
        $this->assertSame('external', getAccountType());
        $this->assertFalse(isPartnerAccount());
    }

    public function testUnauthenticatedIsNotAPartner(): void
    {
        $this->assertFalse(isPartnerAccount(), 'no session must not read as a partner');
    }

    /**
     * A session cached before the column existed has no account_type. It must
     * degrade to staff: the value is only ever read to withhold access, so an
     * unknown value must not lock a legitimate staff user out.
     */
    public function testSessionWithoutAccountTypeDegradesToStaff(): void
    {
        $this->signIn('routelegacy', 'staff');
        $this->assertTrue(isAuthenticated());
        unset($_SESSION['user_data']['account_type']);

        $this->assertSame('staff', getAccountType());
        $this->assertFalse(isPartnerAccount());
    }

    /**
     * A value outside the CHECK set should never reach the session, but if one
     * did it must not read as 'partner' — nor as anything the gate trusts.
     */
    public function testUnknownAccountTypeDegradesToStaff(): void
    {
        $this->signIn('routeweird', 'staff');
        $this->assertTrue(isAuthenticated());
        $_SESSION['user_data']['account_type'] = 'contractor';

        $this->assertSame('staff', getAccountType());
    }

    public function testOnboardingSendsPartnerToTheHub(): void
    {
        $destination = onboardingDestinationFor(['account_type' => 'partner'], '/lsapp', '/learninghub');
        $this->assertSame('/learninghub/', $destination);
    }

    public function testOnboardingSendsStaffToTheApp(): void
    {
        $destination = onboardingDestinationFor(['account_type' => 'staff'], '/lsapp', '/learninghub');
        $this->assertSame('/lsapp/', $destination);
    }

    public function testOnboardingDefaultsToTheAppWhenAccountTypeIsAbsent(): void
    {
        $destination = onboardingDestinationFor(['idir' => 'someone'], '/lsapp', '/learninghub');
        $this->assertSame('/lsapp/', $destination);
    }
}
