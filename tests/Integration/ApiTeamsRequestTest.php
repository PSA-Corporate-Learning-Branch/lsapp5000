<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class ApiTeamsRequestTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("
            UPDATE people
            SET role_level = CASE IDIR
                WHEN 'TEST001' THEN 0
                WHEN 'TEST002' THEN 1
                ELSE role_level
            END,
            Super = CASE IDIR
                WHEN 'TEST002' THEN '0'
                ELSE Super
            END
        ");
    }

    public function testGetTeamReturnsMembersAndChildTeams(): void
    {
        $response = $this->requestPage(
            'api/teams.php',
            ['id' => 'Leaders'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );
        $body = json_decode($response['body'], true);
        $team = $body['data'] ?? [];

        $this->assertSame(200, $response['status']);
        $this->assertSame('Leaders', $team['id'] ?? null);
        $this->assertArrayHasKey('members', $team);
        $this->assertArrayHasKey('child_teams', $team);
        $childIds = array_column($team['child_teams'], 'id');
        $this->assertContains('Coaching', $childIds);
        $this->assertContains('LeadershipDev', $childIds);
    }

    public function testAdminCanCreateTeamViaJsonPost(): void
    {
        $response = $this->requestPage(
            'api/teams.php',
            [],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'team-create-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'team-create-csrf'],
            [],
            'POST',
            json_encode([
                'id' => 'Strategy',
                'name' => 'Strategy and Planning',
                'description' => 'Planning team',
                'is_branch' => 0,
                'sort_order' => 95,
                'parent_team_id' => 'Governance',
            ])
        );
        $body = json_decode($response['body'], true);

        $team = $this->db->query("
            SELECT id, name, description, is_branch, sort_order, parent_team_id
            FROM teams
            WHERE id = 'Strategy'
        ")->fetch();

        $this->assertSame(200, $response['status']);
        $this->assertSame('Strategy', $body['data']['id'] ?? null);
        $this->assertSame('Strategy and Planning', $team['name'] ?? null);
        $this->assertSame('Planning team', $team['description'] ?? null);
        $this->assertSame(0, (int)($team['is_branch'] ?? 1));
        $this->assertSame(95, (int)($team['sort_order'] ?? 0));
        $this->assertSame('Governance', $team['parent_team_id'] ?? null);
    }

    public function testAdminCanPatchTeamFields(): void
    {
        $response = $this->requestPage(
            'api/teams.php',
            ['id' => 'Operations'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'team-patch-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'team-patch-csrf'],
            [],
            'PATCH',
            json_encode([
                'description' => 'Updated ops team',
                'sort_order' => 15,
                'level3_branch' => 'Corp Learning - Ops & Tech Updated',
            ])
        );
        $body = json_decode($response['body'], true);

        $team = $this->db->query("
            SELECT description, sort_order, level3_branch
            FROM teams
            WHERE id = 'Operations'
        ")->fetch();

        $this->assertSame(200, $response['status']);
        $this->assertSame('Updated ops team', $body['data']['description'] ?? null);
        $this->assertSame('Updated ops team', $team['description'] ?? null);
        $this->assertSame(15, (int)($team['sort_order'] ?? 0));
        $this->assertSame('Corp Learning - Ops & Tech Updated', $team['level3_branch'] ?? null);
    }

    public function testDeleteTeamFailsWhenActiveMembersExist(): void
    {
        $response = $this->requestPage(
            'api/teams.php',
            ['id' => 'Operations'],
            [],
            [
                'REMOTE_USER' => 'IDIR\\TEST002',
                'HTTP_X_CSRF_TOKEN' => 'team-delete-csrf',
                'CONTENT_TYPE' => 'application/json',
            ],
            ['csrf_token' => 'team-delete-csrf'],
            [],
            'DELETE'
        );
        $body = json_decode($response['body'], true);
        $stillExists = $this->db->query("SELECT COUNT(*) FROM teams WHERE id = 'Operations'")->fetchColumn();

        $this->assertSame(409, $response['status']);
        $this->assertSame('Cannot delete team: 1 active member(s) still assigned', $body['error']['message'] ?? null);
        $this->assertSame('1', (string)$stillExists);
    }
}
