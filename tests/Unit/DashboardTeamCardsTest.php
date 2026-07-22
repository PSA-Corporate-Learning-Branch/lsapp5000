<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once dirname(__DIR__, 2) . '/includes/config.php';
require_once dirname(__DIR__, 2) . '/includes/dashboard_render.php';
require_once dirname(__DIR__, 2) . '/includes/dashboard/_team-cards.php';

/**
 * Branch-teams dashboard widget headcount (#77).
 *
 * The dashboard team-card badge must match the Teams page, which excludes the
 * Executive Director from their team's member count (the ED is featured on their
 * own card, not counted as a team member). The directory sync can set the ED's
 * people.role to a branch team (e.g. Operations), so a raw COUNT over-reports
 * that team by one — this pins the exclusion.
 */
class DashboardTeamCardsTest extends TestCase
{
    /** @return array{teams: list<array<string,mixed>>, directors: array<string,mixed>} */
    private function loadCards(): array
    {
        return dashboardLoadTeamCards($this->db, [
            'base' => '', 'user' => [], 'weekOffset' => 0, 'tax' => '',
        ]);
    }

    private function memberCount(array $result, string $teamId): ?int
    {
        foreach ($result['teams'] as $team) {
            if ($team['id'] === $teamId) {
                return (int) $team['member_count'];
            }
        }
        return null;
    }

    private function insertPerson(string $idir, string $role, ?string $director, string $status = 'Active'): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO people (idir, name, role, director, status) VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->execute([$idir, ucfirst($idir), $role, $director, $status]);
    }

    public function testTeamCountExcludesExecutiveDirector(): void
    {
        // A branch team with three active people, one of whom is the ED whose
        // role points at this team (the state the directory sync produces).
        $this->db->exec("INSERT INTO teams (id, name, is_branch, sort_order) VALUES ('ZZOPS', 'Ops Under Test', 1, 900)");
        $this->insertPerson('zz_ed', 'ZZOPS', 'Executive Director');
        $this->insertPerson('zz_dir', 'ZZOPS', 'Director');
        $this->insertPerson('zz_staff', 'ZZOPS', null);

        // Three on the team, but the ED must not be counted — matches teams.php.
        $this->assertSame(2, $this->memberCount($this->loadCards(), 'ZZOPS'));
    }

    public function testTeamCountUnaffectedWithoutAnExecutiveDirector(): void
    {
        $this->db->exec("INSERT INTO teams (id, name, is_branch, sort_order) VALUES ('ZZGOV', 'Gov Under Test', 1, 901)");
        $this->insertPerson('zz_gov_dir', 'ZZGOV', 'Director');
        $this->insertPerson('zz_gov_a', 'ZZGOV', null);
        $this->insertPerson('zz_gov_b', 'ZZGOV', null);

        $this->assertSame(3, $this->memberCount($this->loadCards(), 'ZZGOV'));
    }

    public function testInactivePeopleAndTheEdBothExcluded(): void
    {
        $this->db->exec("INSERT INTO teams (id, name, is_branch, sort_order) VALUES ('ZZLEAD', 'Lead Under Test', 1, 902)");
        $this->insertPerson('zz_lead_ed', 'ZZLEAD', 'Executive Director');
        $this->insertPerson('zz_lead_active', 'ZZLEAD', null);
        $this->insertPerson('zz_lead_inactive', 'ZZLEAD', null, 'Inactive');

        $this->assertSame(1, $this->memberCount($this->loadCards(), 'ZZLEAD'));
    }
}
