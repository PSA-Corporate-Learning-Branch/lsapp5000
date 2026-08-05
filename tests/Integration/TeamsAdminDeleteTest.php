<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * teams_admin.php's delete stays admin-level (not on the super-only harness),
 * but was hardened (#272 Phase 4b): it now refuses a team with active members
 * or sub-teams, and tears down its org-function mappings inside a transaction so
 * a NO ACTION foreign key can no longer 500 the request.
 */
class TeamsAdminDeleteTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->prepare("UPDATE people SET role_level = 1 WHERE IDIR = 'TEST001'")->execute();
    }

    private function postDelete(string $teamId): array
    {
        return $this->requestPage(
            'teams_admin.php',
            [],
            ['action' => 'delete', 'id' => $teamId, 'csrf_token' => 'valid-csrf'],
            [],
            ['csrf_token' => 'valid-csrf']
        );
    }

    private function teamExists(string $id): bool
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM teams WHERE id = ?");
        $stmt->execute([$id]);
        return (int)$stmt->fetchColumn() > 0;
    }

    public function testDeleteTeamWithFunctionMappingsSucceedsWithoutA500(): void
    {
        $this->db->exec("INSERT INTO teams (id, name) VALUES ('ZZT', 'ZZ Team')");
        $this->db->exec("INSERT INTO functions (category, name) VALUES ('ops', 'ZZ Function')");
        $fid = (int)$this->db->lastInsertId();
        $this->db->prepare("INSERT INTO functions_teams (function_id, team_id) VALUES (?, 'ZZT')")->execute([$fid]);

        $response = $this->postDelete('ZZT');

        $this->assertNotSame(500, $response['status'] ?? null, 'a team with function mappings must not 500');
        $this->assertFalse($this->teamExists('ZZT'), 'team should be deleted');
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM functions_teams WHERE team_id = 'ZZT'")->fetchColumn(), 'its function mappings are torn down');
        // The function itself survives.
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM functions WHERE id = $fid")->fetchColumn());
    }

    public function testDeleteTeamWithSubTeamIsRefused(): void
    {
        $this->db->exec("INSERT INTO teams (id, name) VALUES ('ZZParent', 'ZZ Parent')");
        $this->db->exec("INSERT INTO teams (id, name, parent_team_id) VALUES ('ZZChild', 'ZZ Child', 'ZZParent')");

        $this->postDelete('ZZParent');

        $this->assertTrue($this->teamExists('ZZParent'), 'a team with sub-teams must not be deleted');
        $this->assertTrue($this->teamExists('ZZChild'));
    }

    public function testDeleteTeamWithActiveMemberIsRefused(): void
    {
        $this->db->exec("INSERT INTO teams (id, name) VALUES ('ZZMemTeam', 'ZZ Mem Team')");
        $this->db->exec("INSERT INTO people (IDIR, name, role, Status, role_level) VALUES ('zzmember', 'ZZ Member', 'ZZMemTeam', 'Active', 0)");

        $this->postDelete('ZZMemTeam');

        $this->assertTrue($this->teamExists('ZZMemTeam'), 'a team with active members must not be deleted');
    }

    public function testDeleteTeamClearsStaleInactiveMemberRoles(): void
    {
        // An Inactive member doesn't block the delete (only Active do), but their
        // role must not be left dangling at the deleted team.
        $this->db->exec("INSERT INTO teams (id, name) VALUES ('ZZInact', 'ZZ Inactive Team')");
        $this->db->exec("INSERT INTO people (IDIR, name, role, Status, role_level) VALUES ('zzinactive', 'ZZ Inactive', 'ZZInact', 'Inactive', 0)");

        $this->postDelete('ZZInact');

        $this->assertFalse($this->teamExists('ZZInact'), 'an Inactive-only team should delete');
        $role = $this->db->query("SELECT role FROM people WHERE IDIR = 'zzinactive'")->fetchColumn();
        $this->assertNull($role, 'the inactive member\'s stale team reference must be cleared, not left dangling');
    }
}
