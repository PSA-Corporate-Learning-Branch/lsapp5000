<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class TeamsAndFunctionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testTeamsArePopulated(): void
    {
        $stmt = $this->db->query("SELECT * FROM teams ORDER BY sort_order");
        $teams = $stmt->fetchAll();

        $this->assertGreaterThanOrEqual(9, count($teams));

        $ids = array_column($teams, 'id');
        $this->assertContains('Operations', $ids);
        $this->assertContains('Employees', $ids);
        $this->assertContains('Leaders', $ids);
    }

    public function testTeamBranchFlag(): void
    {
        $stmt = $this->db->query("SELECT * FROM teams WHERE is_branch = 1");
        $branches = $stmt->fetchAll();
        $this->assertNotEmpty($branches);

        $stmt = $this->db->query("SELECT * FROM teams WHERE is_branch = 0");
        $nonBranches = $stmt->fetchAll();
        $this->assertNotEmpty($nonBranches);

        $nonBranchIds = array_column($nonBranches, 'id');
        $this->assertContains('Internal', $nonBranchIds);
        $this->assertContains('External', $nonBranchIds);
    }

    public function testTeamsSortOrder(): void
    {
        $stmt = $this->db->query("SELECT * FROM teams ORDER BY sort_order");
        $teams = $stmt->fetchAll();

        for ($i = 1; $i < count($teams); $i++) {
            $this->assertGreaterThanOrEqual(
                $teams[$i - 1]['sort_order'],
                $teams[$i]['sort_order'],
                'Teams should be in ascending sort_order'
            );
        }
    }

    public function testTeamLevel3BranchMapping(): void
    {
        $stmt = $this->db->query("SELECT id, level3_branch FROM teams WHERE level3_branch IS NOT NULL ORDER BY sort_order");
        $mapped = $stmt->fetchAll();

        $this->assertCount(4, $mapped);

        $byId = array_column($mapped, 'level3_branch', 'id');
        $this->assertEquals('Corp Learning - Ops & Tech', $byId['Operations']);
        $this->assertEquals('Corp Learning - All EEs', $byId['Employees']);
        $this->assertEquals('Corp Learning - People Leaders', $byId['Leaders']);
        $this->assertEquals('Corp Learning - Gov, Eval & Pl', $byId['Governance']);
    }

    public function testTeamParentRelationship(): void
    {
        $stmt = $this->db->query("SELECT id, parent_team_id FROM teams WHERE parent_team_id IS NOT NULL");
        $children = $stmt->fetchAll();

        $this->assertCount(2, $children);

        $byId = array_column($children, 'parent_team_id', 'id');
        $this->assertEquals('Leaders', $byId['Coaching']);
        $this->assertEquals('Leaders', $byId['LeadershipDev']);
    }

    public function testTeamsWithNoParentAreTopLevel(): void
    {
        $count = $this->db->query("SELECT COUNT(*) FROM teams WHERE parent_team_id IS NULL")->fetchColumn();
        $this->assertEquals(7, $count); // All except Coaching and LeadershipDev
    }

    public function testGetTeamMembers(): void
    {
        // TEST003 has Role = 'Operations', which matches the team id 'Operations'
        $stmt = $this->db->prepare("
            SELECT p.*, t.name as team_name
            FROM people p
            JOIN teams t ON p.Role = t.id
            WHERE t.id = ?
        ");
        $stmt->execute(['Operations']);
        $members = $stmt->fetchAll();

        $this->assertNotEmpty($members);
        $this->assertEquals('Test User 3', $members[0]['Name']);
        $this->assertEquals('Operations & Technology', $members[0]['team_name']);
    }

    public function testCreateFunction(): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO functions (category, name, description)
            VALUES (?, ?, ?)
        ");
        $result = $stmt->execute(['Management', 'Budget Planning', 'Annual budget planning and oversight']);
        $this->assertTrue($result);

        $id = $this->db->lastInsertId();
        $stmt = $this->db->prepare("SELECT * FROM functions WHERE id = ?");
        $stmt->execute([$id]);
        $function = $stmt->fetch();

        $this->assertEquals('Management', $function['category']);
        $this->assertEquals('Budget Planning', $function['name']);
    }

    public function testAssignPersonToFunction(): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO functions_people (function_id, person_id) VALUES (?, ?)
        ");
        $result = $stmt->execute([3, 'TEST003']);
        $this->assertTrue($result);

        $stmt = $this->db->prepare("
            SELECT f.name as function_name, p.Name as person_name
            FROM functions_people fp
            JOIN functions f ON fp.function_id = f.id
            JOIN people p ON fp.person_id = p.IDIR
            WHERE fp.function_id = ? AND fp.person_id = ?
        ");
        $stmt->execute([3, 'TEST003']);
        $assignment = $stmt->fetch();

        $this->assertEquals('LMS Administration', $assignment['function_name']);
        $this->assertEquals('Test User 3', $assignment['person_name']);
    }

    public function testGetFunctionsForPerson(): void
    {
        // TEST001 is assigned to functions 1 and 2 in the fixture
        $stmt = $this->db->prepare("
            SELECT f.*
            FROM functions f
            JOIN functions_people fp ON f.id = fp.function_id
            WHERE fp.person_id = ?
            ORDER BY f.id
        ");
        $stmt->execute(['TEST001']);
        $functions = $stmt->fetchAll();

        $this->assertCount(2, $functions);
        $this->assertEquals('Course Delivery', $functions[0]['name']);
        $this->assertEquals('Course Design', $functions[1]['name']);
    }

    public function testGetPeopleForFunction(): void
    {
        $stmt = $this->db->prepare("
            SELECT p.Name, p.IDIR
            FROM people p
            JOIN functions_people fp ON p.IDIR = fp.person_id
            WHERE fp.function_id = ?
        ");
        $stmt->execute([1]);
        $people = $stmt->fetchAll();

        $this->assertCount(1, $people);
        $this->assertEquals('TEST001', $people[0]['IDIR']);
    }

    public function testFunctionsByCategory(): void
    {
        $stmt = $this->db->query("
            SELECT category, COUNT(*) as count
            FROM functions
            GROUP BY category
            ORDER BY category
        ");
        $categories = $stmt->fetchAll();

        $this->assertCount(2, $categories);
        $categoryNames = array_column($categories, 'category');
        $this->assertContains('Facilitation', $categoryNames);
        $this->assertContains('Technology', $categoryNames);
    }

    public function testDeleteFunctionCascadesAssignments(): void
    {
        // Verify assignment exists
        $stmt = $this->db->prepare("SELECT COUNT(*) as cnt FROM functions_people WHERE function_id = ?");
        $stmt->execute([1]);
        $this->assertEquals(1, $stmt->fetch()['cnt']);

        // Delete the function
        $this->db->exec("DELETE FROM functions WHERE id = 1");

        // Assignment should be cascade-deleted
        $stmt->execute([1]);
        $this->assertEquals(0, $stmt->fetch()['cnt']);
    }

    public function testDuplicateFunctionPersonAssignment(): void
    {
        // TEST001 is already assigned to function 1
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO functions_people (function_id, person_id) VALUES (1, 'TEST001')");
    }

    public function testForeignKeyFunctionToNonExistentPerson(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO functions_people (function_id, person_id) VALUES (1, 'NONEXISTENT')");
    }
}
