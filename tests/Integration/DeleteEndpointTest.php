<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * End-to-end coverage of the /delete.php endpoint on the Course Change Request
 * canary: the super gate, CSRF, the server-side typed-token check, and the
 * confirm page. The page runs in a subprocess against the shared DB file, so we
 * assert both the returned flash and the real DB state afterwards.
 *
 * Attachments are intentionally NOT seeded here — the unlink hook operates on
 * the real configured uploads dir in the subprocess, and its behaviour is
 * already proven against a temp dir in DeleteServiceTest. This suite is about
 * the HTTP-facing guards.
 */
class DeleteEndpointTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    private function setRole(int $level): void
    {
        $this->db->prepare("UPDATE people SET role_level = ? WHERE IDIR = 'TEST001'")->execute([$level]);
    }

    private function seedRequest(string $changeid): void
    {
        $this->db->prepare(
            "INSERT INTO courses_changes (changeid, courseid, category, progress)
             VALUES (?, 'COURSE001', 'Content Update', 'Not Started')"
        )->execute([$changeid]);
        $this->db->prepare("INSERT INTO courses_changes_comments (changeid, comment) VALUES (?, 'c')")->execute([$changeid]);
    }

    private function exists(string $changeid): bool
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM courses_changes WHERE changeid = ?");
        $stmt->execute([$changeid]);
        return (int)$stmt->fetchColumn() > 0;
    }

    private function post(string $changeid, string $confirm, string $csrfPost = 'valid-csrf'): array
    {
        return $this->requestPage(
            'delete.php',
            [],
            ['type' => 'course_change_request', 'id' => $changeid, 'confirm' => $confirm, 'csrf_token' => $csrfPost],
            [],
            ['csrf_token' => 'valid-csrf']
        );
    }

    public function testSuperWithCorrectTokenDeletesAndCascades(): void
    {
        $this->setRole(2);
        $this->seedRequest('ZZEP1');

        $response = $this->post('ZZEP1', 'ZZEP1');

        $this->assertSame('success', $response['session']['_flash']['type'] ?? null, $response['body'] ?? '');
        $this->assertFalse($this->exists('ZZEP1'), 'record must be gone');
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM courses_changes_comments WHERE changeid = 'ZZEP1'");
        $stmt->execute();
        $this->assertSame(0, (int)$stmt->fetchColumn(), 'child comment must cascade');
    }

    public function testSuperWithWrongTokenKeepsTheRecord(): void
    {
        $this->setRole(2);
        $this->seedRequest('ZZEP2');

        $response = $this->post('ZZEP2', 'WRONG');

        $this->assertSame('danger', $response['session']['_flash']['type'] ?? null);
        $this->assertTrue($this->exists('ZZEP2'), 'wrong token must not delete');
    }

    public function testAdminIsRejectedByTheSuperGate(): void
    {
        $this->setRole(1); // admin, not super
        $this->seedRequest('ZZEP3');

        $response = $this->post('ZZEP3', 'ZZEP3');

        $this->assertTrue($this->exists('ZZEP3'), 'a non-super must not be able to delete');
        $this->assertNotSame('success', $response['session']['_flash']['type'] ?? null);
    }

    public function testBadCsrfTokenIsRejected(): void
    {
        $this->setRole(2);
        $this->seedRequest('ZZEP4');

        $response = $this->post('ZZEP4', 'ZZEP4', 'wrong-csrf');

        $this->assertTrue($this->exists('ZZEP4'), 'a bad CSRF token must block the delete');
        $this->assertSame(403, $response['status'] ?? null);
    }

    public function testGetRendersConfirmPageWithTypedToken(): void
    {
        $this->setRole(2);
        $this->seedRequest('ZZEP5');

        $response = $this->requestPage('delete.php', ['type' => 'course_change_request', 'id' => 'ZZEP5']);

        $this->assertStringContainsString('Permanently delete', $response['body']);
        $this->assertStringContainsString('ZZEP5', $response['body']);
        $this->assertTrue($this->exists('ZZEP5'), 'GET must not mutate');
    }

    public function testGetForMissingRecordRedirectsInsteadOfRenderingACard(): void
    {
        $this->setRole(2);
        $response = $this->requestPage('delete.php', ['type' => 'course_change_request', 'id' => 'DOESNOTEXIST']);
        $this->assertStringNotContainsString('Permanently delete', $response['body'], 'no confirm card for a missing record');
        $this->assertSame('danger', $response['session']['_flash']['type'] ?? null);
    }

    public function testGetForUnknownTypeRedirects(): void
    {
        $this->setRole(2);
        $response = $this->requestPage('delete.php', ['type' => 'bogus', 'id' => 'x']);
        $this->assertStringNotContainsString('Permanently delete', $response['body']);
        $this->assertSame('danger', $response['session']['_flash']['type'] ?? null);
    }

    public function testDangerZoneButtonIsHiddenFromNonSupers(): void
    {
        $this->seedRequest('ZZEP6');

        $this->setRole(1); // admin
        $adminView = $this->requestPage('course-changes/view.php', ['id' => 'ZZEP6']);
        $this->assertStringNotContainsString('Danger zone', $adminView['body'], 'admins must not see the delete control');
        $this->assertStringNotContainsString('delete.php?type=course_change_request', $adminView['body']);

        $this->setRole(2); // super
        $superView = $this->requestPage('course-changes/view.php', ['id' => 'ZZEP6']);
        $this->assertStringContainsString('Danger zone', $superView['body'], 'supers must see the delete control');
    }

    // ── Phase 1: class ───────────────────────────────────────────────────

    private function seedClass(string $classId): void
    {
        $this->db->prepare(
            "INSERT INTO classes (class_id, course_id, course_name, start_date, status)
             VALUES (?, 'COURSE001', 'ZZ Class', '2026-01-01', 'Active')"
        )->execute([$classId]);
        $this->db->prepare(
            "INSERT INTO classes_people (class_id, role, person_id, date) VALUES (?, 'Facilitator', 1, '2026-01-01')"
        )->execute([$classId]);
    }

    public function testClassConfirmPageListsDependents(): void
    {
        $this->setRole(2);
        $this->seedClass('ZZEPC');

        $response = $this->requestPage('delete.php', ['type' => 'class', 'id' => 'ZZEPC']);

        $this->assertStringContainsString('Permanently delete', $response['body']);
        $this->assertStringContainsString('participants', $response['body']);
        $this->assertStringContainsString('ZZEPC', $response['body']);
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM classes WHERE class_id = 'ZZEPC'");
        $stmt->execute();
        $this->assertSame(1, (int)$stmt->fetchColumn(), 'GET must not mutate');
    }

    public function testClassDeleteButtonVisibilityByRole(): void
    {
        $this->seedClass('ZZEPV');

        $this->setRole(1); // admin
        $admin = $this->requestPage('class.php', ['id' => 'ZZEPV']);
        $this->assertStringNotContainsString('Delete Class', $admin['body'], 'admins must not see the class delete control');

        $this->setRole(2); // super
        $super = $this->requestPage('class.php', ['id' => 'ZZEPV']);
        $this->assertStringContainsString('Delete Class', $super['body'], 'supers must see the class delete control');
        $this->assertStringContainsString('delete.php?type=class', $super['body']);
    }

    // ── Phase 2: course ──────────────────────────────────────────────────

    public function testCourseConfirmPageListsDependentsAndRepoWarning(): void
    {
        $this->setRole(2);
        $this->db->exec("INSERT INTO courses (course_id, course_name, status) VALUES ('ZZEPCO', 'ZZ Course', 'Active')");
        $this->db->exec("INSERT INTO classes (class_id, course_id, course_name, status) VALUES ('ZZEPCO-C', 'ZZEPCO', 'ZZ', 'Active')");

        $response = $this->requestPage('delete.php', ['type' => 'course', 'id' => 'ZZEPCO']);

        $this->assertStringContainsString('Permanently delete', $response['body']);
        $this->assertStringContainsString('classes', $response['body']);
        $this->assertStringContainsString('ZZEPCO', $response['body']);
        $this->assertStringContainsString('GitHub repository will NOT be deleted', $response['body']);
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM courses WHERE course_id = 'ZZEPCO'");
        $stmt->execute();
        $this->assertSame(1, (int)$stmt->fetchColumn(), 'GET must not mutate');
    }

    public function testCourseDeleteButtonVisibilityByRole(): void
    {
        $this->db->exec("INSERT INTO courses (course_id, course_name, status) VALUES ('ZZEPCV', 'ZZ Course V', 'Active')");

        $this->setRole(1); // admin
        $admin = $this->requestPage('course.php', ['id' => 'ZZEPCV']);
        $this->assertStringNotContainsString('Delete Course', $admin['body'], 'admins must not see the course delete control');

        $this->setRole(2); // super
        $super = $this->requestPage('course.php', ['id' => 'ZZEPCV']);
        $this->assertStringContainsString('Delete Course', $super['body'], 'supers must see the course delete control');
        $this->assertStringContainsString('delete.php?type=course', $super['body']);
    }

    // ── Phase 3: access request / resource review / venue ────────────────

    public function testAccessRequestConfirmPageRenders(): void
    {
        $this->setRole(2);
        $this->db->exec("INSERT INTO access_requests (idir, name, status) VALUES ('zzep-ar', 'ZZ Person', 'Denied')");
        $id = (string)$this->db->lastInsertId();

        $response = $this->requestPage('delete.php', ['type' => 'access_request', 'id' => $id]);
        $this->assertStringContainsString('Permanently delete', $response['body']);
        $this->assertStringContainsString('Access Request', $response['body']);
    }

    public function testDeniedRequestListAndDeleteVisibleToSupersOnly(): void
    {
        $this->db->exec("INSERT INTO access_requests (idir, name, status, reviewed_at) VALUES ('zzdenied', 'ZZ Denied', 'Denied', datetime('now'))");

        $this->setRole(1); // admin
        $admin = $this->requestPage('people.php', ['tab' => 'requests']);
        $this->assertStringNotContainsString('Denied requests', $admin['body'], 'admins must not see the denied-requests list');

        $this->setRole(2); // super
        $super = $this->requestPage('people.php', ['tab' => 'requests']);
        $this->assertStringContainsString('Denied requests', $super['body'], 'supers must see the denied-requests list');
        $this->assertStringContainsString('delete.php?type=access_request', $super['body']);
    }

    public function testWhitespacePaddedIdIsNormalizedSoConfirmationStillWorks(): void
    {
        // ?id=%205 matches integer-PK row 5 via SQLite numeric affinity; the
        // endpoint trims the id so the typed token still matches (fail-safe nit).
        $this->setRole(2);
        $this->db->exec("INSERT INTO access_requests (idir, name, status) VALUES ('zzpad', 'ZZ', 'Denied')");
        $id = (string)$this->db->lastInsertId();

        $response = $this->requestPage(
            'delete.php',
            [],
            ['type' => 'access_request', 'id' => ' ' . $id . ' ', 'confirm' => $id, 'csrf_token' => 'valid-csrf'],
            [],
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertSame('success', $response['session']['_flash']['type'] ?? null, $response['body'] ?? '');
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM access_requests WHERE idir = 'zzpad'")->fetchColumn());
    }

    public function testDevPartnerConfirmPageListsCourseLinks(): void
    {
        $this->setRole(2);
        $this->db->exec("INSERT INTO development_partners (id, name) VALUES (9600, 'ZZ Dev Partner')");
        $this->db->exec("INSERT INTO courses_development_partners (course_id, development_partner_id) VALUES ('COURSE001', 9600)");

        $response = $this->requestPage('delete.php', ['type' => 'development_partner', 'id' => '9600']);
        $this->assertStringContainsString('Permanently delete', $response['body']);
        $this->assertStringContainsString('course links', $response['body']);
    }

    public function testDevPartnerDeleteButtonVisibleToSupersOnly(): void
    {
        $this->db->exec("INSERT INTO development_partners (id, name) VALUES (9601, 'ZZ DP Vis')");

        $this->setRole(1); // admin
        $admin = $this->requestPage('partners-development/index.php');
        $this->assertStringNotContainsString('delete.php?type=development_partner', $admin['body'], 'admins must not see the dev-partner delete link');

        $this->setRole(2); // super
        $super = $this->requestPage('partners-development/index.php');
        $this->assertStringContainsString('delete.php?type=development_partner', $super['body'], 'supers must see the dev-partner delete link');
    }

    public function testResourceReviewConfirmPageRenders(): void
    {
        $this->setRole(2);
        $this->db->exec(
            "INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, status)
             VALUES ('ZZEPRR', 'IDIR\\\\TEST001', 'video', 'ZZ Resource', 'Draft')"
        );
        $response = $this->requestPage('delete.php', ['type' => 'resource_review', 'id' => 'ZZEPRR']);
        $this->assertStringContainsString('Permanently delete', $response['body']);
        $this->assertStringContainsString('Resource Review', $response['body']);
    }

    public function testVenueWithClassesIsRefusedAtTheEndpoint(): void
    {
        $this->setRole(2);
        $this->db->exec("INSERT INTO venues (venue_id, venue_name) VALUES (9101, 'ZZ Used Venue')");
        $this->db->exec("INSERT INTO classes (class_id, course_id, venue_id, status) VALUES ('ZZVEP', 'COURSE001', 9101, 'Active')");

        $response = $this->requestPage('delete.php', ['type' => 'venue', 'id' => '9101']);
        $this->assertStringNotContainsString('Permanently delete', $response['body'], 'a blocked venue must not show a confirm card');
        $this->assertSame('danger', $response['session']['_flash']['type'] ?? null);
    }

    public function testVenueWithoutClassesShowsConfirmPageAndButtonVisibility(): void
    {
        $this->db->exec("INSERT INTO venues (venue_id, venue_name) VALUES (9102, 'ZZ Empty Venue')");

        $this->setRole(2);
        $confirm = $this->requestPage('delete.php', ['type' => 'venue', 'id' => '9102']);
        $this->assertStringContainsString('Permanently delete', $confirm['body']);

        $admin = $this->requestPage('venues/view.php', ['id' => '9102']);
        $this->setRole(1);
        $admin = $this->requestPage('venues/view.php', ['id' => '9102']);
        $this->assertStringNotContainsString('Delete Venue', $admin['body'], 'admins must not see the venue delete control');
        $this->setRole(2);
        $super = $this->requestPage('venues/view.php', ['id' => '9102']);
        $this->assertStringContainsString('Delete Venue', $super['body'], 'supers must see the venue delete control');
    }
}
