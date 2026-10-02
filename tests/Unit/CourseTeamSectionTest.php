<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/course/_team.php';

/**
 * Course Team panel: loader and template, without course.php or a session
 * (#509). Request behaviour lives in Integration/CourseTeamRequestTest.
 */
class CourseTeamSectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // Fixture: COURSE001 has TEST001 Instructor and TEST002 Developer, both active.
        $this->db->exec("UPDATE people SET preferred_name = 'Tess', last_name = 'Two' WHERE id = 2");
    }

    private function seat(int $personId, string $role, string $date, ?string $endedAt = null): void
    {
        $stmt = $this->db->prepare('INSERT INTO courses_people (course_id, person_id, role, date, ended_at) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute(['COURSE001', $personId, $role, $date, $endedAt]);
    }

    /** @return array<string, mixed> */
    private function load(bool $admin = false): array
    {
        $actor = $admin ? new \Actor('TEST002', 2, 2) : new \Actor('TEST003', 3, 0);
        return courseTeamLoad($this->db, 'COURSE001', $actor);
    }

    /** @param array<string, mixed> $data */
    private function render(array $data, string $message = '', string $type = ''): string
    {
        ob_start();
        courseTeamRender($data, [
            'base' => '/lsapp', 'courseId' => 'COURSE001', 'csrfToken' => 'tok-123',
            'message' => $message, 'messageType' => $type,
        ]);
        return (string)ob_get_clean();
    }

    // ── Loader ───────────────────────────────────────────────────────────

    public function testGroupsActiveRolesPerPersonInRoleOrder(): void
    {
        // Instructor (sort 4) was added before Course Steward (sort 1).
        $this->seat(1, 'Course Steward', '2025-06-01');

        $members = $this->load()['members'];

        $this->assertSame(['TEST001', 'TEST002'], array_column($members, 'idir'));
        $this->assertSame(['Course Steward', 'Instructor'], array_column($members[0]['roles'], 'role'));
        $this->assertSame('Tess Two', $members[1]['name']);
    }

    public function testRetiredStintsAreFormerEvenForSomeoneStillOnTheTeam(): void
    {
        $this->seat(1, 'Developer', '2024-01-01', '2024-12-31 10:00:00');
        $this->seat(3, 'Reviewer', '2023-05-01', '2023-09-01 10:00:00');

        $data = $this->load();

        // People keep the original first-appearance order (role, then newest
        // date first): TEST002's 2025 Developer row precedes TEST001's 2024 one.
        $this->assertSame(['TEST002', 'TEST001'], array_column($data['members'], 'idir'), 'TEST003 has no active role');
        $this->assertSame(
            [['TEST001', 'Developer', '2024-01-01', '2024-12-31 10:00:00'], ['TEST003', 'Reviewer', '2023-05-01', '2023-09-01 10:00:00']],
            array_map(fn ($f) => [$f['idir'], $f['role'], $f['date'], $f['ended_at']], $data['former'])
        );
    }

    public function testRequiredRoleFlags(): void
    {
        $data = $this->load();
        $this->assertFalse($data['hasSteward']);
        $this->assertTrue($data['hasDeveloper']);

        $this->seat(3, 'Course Steward', '2025-06-01');
        $this->assertTrue($this->load()['hasSteward']);
    }

    public function testRolesListMarksRequired(): void
    {
        $roles = $this->load()['roles'];

        $this->assertSame(['name' => 'Course Steward', 'required' => true], $roles[0]);
        $this->assertSame(['name' => 'Facilitator', 'required' => false], $roles[2]);
    }

    public function testOnlyAdminsCanManageButEveryoneGetsThePicker(): void
    {
        $user = $this->load();
        $admin = $this->load(true);

        $this->assertFalse($user['canManage']);
        $this->assertTrue($admin['canManage']);
        $this->assertStringContainsString('name="member_person"', $user['pickerHtml']);
    }

    // ── Template ─────────────────────────────────────────────────────────

    public function testTemplateRendersFromSuppliedDataWithoutADatabase(): void
    {
        $data = $this->load(true);
        $saved = $GLOBALS['db'] ?? null;
        $GLOBALS['db'] = null;
        try {
            $html = $this->render($data);
        } finally {
            $GLOBALS['db'] = $saved;
        }

        $this->assertStringStartsWith('<div id="course-team-section">', trim($html));
        $this->assertHtmlContainsOnce($html, 'id="course-team-section"');
        $this->assertStringContainsString('/lsapp/person.php?id=TEST002', $html);
        $this->assertStringContainsString('Tess Two', $html);
        $this->assertStringContainsString('value="tok-123"', $html);
        $this->assertStringContainsString('No Course Steward assigned', $html);
        $this->assertStringNotContainsString('No Developer assigned', $html);
    }

    public function testRetireControlsAreAdminOnly(): void
    {
        $this->assertStringNotContainsString('retire_team_member', $this->render($this->load()));

        $html = $this->render($this->load(true));
        $this->assertStringContainsString('name="action" value="retire_team_member"', $html);
        $this->assertStringContainsString('name="member_idir" value="TEST002"', $html);
        $this->assertStringContainsString('name="member_role" value="Developer"', $html);
        $this->assertStringContainsString('name="member_date" value="2025-01-01"', $html);
        $this->assertStringContainsString('hx-target="#course-team-section"', $html);
        $this->assertStringContainsString('hx-confirm="Retire Tess Two from Developer? Their service record will be preserved."', $html);
    }

    public function testFormerMembersWithAdminControls(): void
    {
        $this->seat(3, 'Reviewer', '2023-05-01', '2023-09-01 10:00:00');

        $user = $this->render($this->load());
        $this->assertStringContainsString('Former members (1)', $user);
        $this->assertStringContainsString('2023-05-01–2023-09-01', $user);
        $this->assertStringNotContainsString('reinstate_team_member', $user);

        $admin = $this->render($this->load(true));
        $this->assertStringContainsString('name="action" value="reinstate_team_member"', $admin);
        $this->assertStringContainsString('name="action" value="delete_team_history"', $admin);
    }

    public function testEscapesNamesOnce(): void
    {
        $this->db->exec("UPDATE people SET preferred_name = 'A&B', last_name = '<Two>' WHERE id = 2");

        $html = $this->render($this->load(true));

        $this->assertStringContainsString('A&amp;B &lt;Two&gt;', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html, 'callers pass raw values; escape exactly once');
    }

    public function testShowsResultMessageAndAddForm(): void
    {
        $html = $this->render($this->load(), 'Reviewer added.', 'success');

        $this->assertStringContainsString('alert-success', $html);
        $this->assertStringContainsString('Reviewer added.', $html);
        $this->assertStringContainsString('name="action" value="add_team_member"', $html);
        $this->assertStringContainsString('<option value="Course Steward">Course Steward *</option>', $html);
        $this->assertStringContainsString('name="member_person"', $html);
    }
}
