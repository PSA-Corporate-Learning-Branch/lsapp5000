<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Course Team through course.php: normal POST (PRG), htmx fragment, and the
 * full page (#509). The #108 picker add paths live in CoursesPeoplePersonIdTest.
 */
class CourseTeamRequestTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // TEST001 (id 1) plain user, TEST002 (id 2) super. Fixture: COURSE001
        // has TEST001 Instructor and TEST002 Developer, both from 2025-01-01.
    }

    /**
     * @param array<string, string> $post
     * @return array<string, mixed>
     */
    private function post(array $post, string $user, bool $htmx = false): array
    {
        $server = ['REMOTE_USER' => 'IDIR\\' . $user];
        if ($htmx) {
            $server['HTTP_HX_REQUEST'] = 'true';
        }
        return $this->requestPage('course.php', ['id' => 'COURSE001'], $post + ['csrf_token' => 'valid-csrf'], $server, ['csrf_token' => 'valid-csrf']);
    }

    private function endedAt(int $personId, string $role): ?string
    {
        $stmt = $this->db->prepare("SELECT ended_at FROM courses_people WHERE course_id = 'COURSE001' AND person_id = ? AND role = ?");
        $stmt->execute([$personId, $role]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : $value;
    }

    /** @return array<string, string> */
    private function retireDeveloper(): array
    {
        return ['action' => 'retire_team_member', 'member_idir' => 'TEST002', 'member_role' => 'Developer', 'member_date' => '2025-01-01'];
    }

    public function testNonAdminCannotRetireByCraftedPost(): void
    {
        $response = $this->post($this->retireDeveloper(), 'TEST001');

        $this->assertRedirectsTo($response, '/course.php?id=COURSE001');
        $this->assertFlashMessage($response, 'Only admins', 'danger');
        $this->assertNull($this->endedAt(2, 'Developer'));
    }

    public function testAdminRetireRedirectsWithFlash(): void
    {
        $response = $this->post($this->retireDeveloper(), 'TEST002');

        $this->assertRedirectsTo($response, '/course.php?id=COURSE001');
        $this->assertFlashMessage($response, 'Team member retired.', 'success');
        $this->assertNotNull($this->endedAt(2, 'Developer'));
    }

    public function testHtmxRetireReturnsOnlyTheTeamSection(): void
    {
        $response = $this->post($this->retireDeveloper(), 'TEST002', true);

        $this->assertPageRenders($response);
        $body = $response['body'];
        $this->assertHtmlContainsOnce($body, 'id="course-team-section"');
        $this->assertStringContainsString('Team member retired.', $body);
        $this->assertStringContainsString('hx-swap-oob', $body, 'screen-reader announcement kept');
        $this->assertStringContainsString('Former members (1)', $body);
        $this->assertStringNotContainsString('<html', $body);
        $this->assertStringNotContainsString('id="course-links-section"', $body);
    }

    public function testDeletingAMissingEntrySaysSo(): void
    {
        $response = $this->post(
            ['action' => 'delete_team_history', 'member_idir' => 'TEST001', 'member_role' => 'Developer', 'member_date' => '1999-01-01'],
            'TEST002'
        );

        $this->assertFlashMessage($response, 'no longer', 'warning');
    }

    public function testFullPageShowsRetireControlsToAdminsOnly(): void
    {
        $user = $this->renderPage('course.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $admin = $this->renderPage('course.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);

        $this->assertHtmlContainsOnce($user, 'id="course-team-section"');
        $this->assertStringNotContainsString('retire_team_member', $user);
        $this->assertStringContainsString('name="action" value="add_team_member"', $user, 'anyone can add');
        $this->assertStringContainsString('retire_team_member', $admin);
    }

    public function testExternalPartnerCourseShowsPartnerContactsInsteadOfTeam(): void
    {
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (900, 'Other Ministry Learning', 'other-ministry', 'active')");
        $this->db->exec("UPDATE courses SET learninghub_partner_id = 900 WHERE course_id = 'COURSE001'");
        $this->db->exec("INSERT INTO partner_contacts (partner_id, person_id, role) VALUES (900, 3, 'admin')");

        $html = $this->renderPage('course.php', ['id' => 'COURSE001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertStringNotContainsString('id="course-team-section"', $html);
        $this->assertStringContainsString('data-pf-anchor="course-partner-contacts"', $html);
        $this->assertStringContainsString('managed by Other Ministry Learning', $html);
        $this->assertStringContainsString('/lsapp/person.php?id=TEST003', $html);
    }
}
