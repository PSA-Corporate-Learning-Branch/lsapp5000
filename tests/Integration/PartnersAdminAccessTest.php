<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Runtime coverage for #463: level-1 admins administer partnerships, while an
 * ordinary authenticated user keeps the existing read-only partner-list view.
 */
class PartnersAdminAccessTest extends TestCase
{
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE people SET role_level = 1 WHERE idir = 'TEST001'");
        $this->db->exec(
            "INSERT INTO partners (id, name, slug, status)
             VALUES (9898, 'Level One Partner', 'level-one-partner', 'requested')"
        );
    }

    public function testAdminCanOpenRequestsTab(): void
    {
        $response = $this->requestPage(
            'partners/index.php',
            ['tab' => 'requests'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Pending Partner Requests', $response['body']);
        $this->assertStringContainsString('Level One Partner', $response['body']);
    }

    public function testAdminCanApprovePartnerRequest(): void
    {
        $response = $this->requestPage(
            'partners/index.php',
            ['tab' => 'requests'],
            [
                'action' => 'approve',
                'id' => '9898',
                'csrf_token' => 'tok',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'tok']
        );

        $this->assertPageRenders($response);
        $this->assertSame(
            'active',
            $this->db->query('SELECT status FROM partners WHERE id = 9898')->fetchColumn()
        );
    }

    public function testAdminCanOpenPartnerAliases(): void
    {
        $response = $this->requestPage(
            'partners/aliases.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Partner Aliases', $response['body']);
        $this->assertStringNotContainsString('Access Denied', $response['body']);
    }

    public function testOrdinaryUserCannotMutateOrOpenAliases(): void
    {
        $this->db->exec("UPDATE people SET role_level = 0 WHERE idir = 'TEST001'");

        $postResponse = $this->requestPage(
            'partners/index.php',
            ['tab' => 'requests'],
            [
                'action' => 'reject',
                'id' => '9898',
                'csrf_token' => 'tok',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'tok']
        );

        $this->assertPageRenders($postResponse);
        $this->assertSame(
            'requested',
            $this->db->query('SELECT status FROM partners WHERE id = 9898')->fetchColumn(),
            'a level-0 POST must leave partner data unchanged'
        );

        $aliasResponse = $this->requestPage(
            'partners/aliases.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );
        $this->assertSame(403, $aliasResponse['status']);
        $this->assertStringContainsString('Only administrators can manage partner aliases', $aliasResponse['body']);
    }
}
