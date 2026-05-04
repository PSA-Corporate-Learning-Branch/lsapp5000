<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Permission Boundary Tests
 *
 * Verifies that auth levels are enforced correctly: ordinary users (role_level=0)
 * are rejected from admin/super pages, while admins (role_level=1) can access
 * admin pages but not super-only pages.
 */
class PermissionBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // TEST001 = ordinary user (role_level 0)
        $this->db->exec("UPDATE people SET role_level = 0, Super = '0' WHERE IDIR = 'TEST001'");
        // TEST002 = admin (role_level 1)
        $this->db->exec("UPDATE people SET role_level = 1, Super = '0' WHERE IDIR = 'TEST002'");
        // TEST003 = super (role_level 2)
        $this->db->exec("UPDATE people SET role_level = 2, Super = '1' WHERE IDIR = 'TEST003'");
    }

    // ── Admin pages reject ordinary users ────────────────────────────────

    public function testCourseEditRejectsOrdinaryUser(): void
    {
        $response = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertSame(403, $response['status']);
    }

    public function testTaxonomyRejectsOrdinaryUser(): void
    {
        $response = $this->requestPage('taxonomy.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertSame(403, $response['status']);
    }

    public function testEmailTemplatesRejectOrdinaryUser(): void
    {
        // The standalone emails/ sub-app was consolidated into the
        // settings/email-notifications panel (commit f4d1787). The
        // panel is super-only via requireAuth(true) at file head.
        $response = $this->requestPage(
            'settings/email-notifications.php',
            ['tab' => 'templates'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );
        $this->assertSame(403, $response['status']);
    }

    public function testAdminPageRejectsOrdinaryUser(): void
    {
        $response = $this->requestPage('admin.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertSame(403, $response['status']);
    }

    // ── Super pages reject admin users ───────────────────────────────────

    public function testSavedQueriesRejectAdminUser(): void
    {
        $response = $this->requestPage('queries/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertSame(403, $response['status']);
    }

    public function testSyncDashboardRejectAdminUser(): void
    {
        $response = $this->requestPage('sync/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertSame(403, $response['status']);
    }

    public function testContentInventoryRejectAdminUser(): void
    {
        $response = $this->requestPage('content-inventory/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertSame(403, $response['status']);
    }

    // ── Admin can access admin pages ─────────────────────────────────────

    public function testAdminCanAccessCourseEdit(): void
    {
        $response = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Test Course 1', $response['body']);
    }

    public function testAdminCanAccessTaxonomy(): void
    {
        $response = $this->requestPage('taxonomy.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Topics', $response['body']);
    }

    // ── Super can access super pages ─────────────────────────────────────

    public function testSuperCanAccessSavedQueries(): void
    {
        $response = $this->requestPage('queries/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST003']);
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Saved Queries', $response['body']);
    }

    // ── Ordinary users can access public pages ───────────────────────────

    public function testOrdinaryUserCanAccessCoursesPage(): void
    {
        $response = $this->requestPage('courses.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Test Course 1', $response['body']);
    }

    public function testOrdinaryUserCanAccessPeoplePage(): void
    {
        $response = $this->requestPage('people.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertSame(200, $response['status']);
    }

    // ── Person edit self vs others ───────────────────────────────────────

    public function testOrdinaryUserCanEditOwnProfile(): void
    {
        $response = $this->requestPage('person_edit.php', ['id' => 'TEST001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Test User 1', $response['body']);
    }

    public function testOrdinaryUserCannotEditOtherProfile(): void
    {
        $response = $this->requestPage('person_edit.php', ['id' => 'TEST002'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertSame(403, $response['status']);
    }

    public function testAdminCanEditOtherProfile(): void
    {
        $response = $this->requestPage('person_edit.php', ['id' => 'TEST001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertSame(200, $response['status']);
    }
}
