<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class AdminPageAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE people SET role_level = 1, Super = '1' WHERE IDIR = 'TEST002'");
        $this->db->exec("
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('people.updated', 'people', 'TEST001', 'update', 'TEST002', '127.0.0.1', '{\"field\":\"Title\"}')
        ");
    }

    public function testGuidancePageRejectsOrdinaryUsers(): void
    {
        $response = $this->requestPage(
            'course-changes/guidance.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertSame(403, $response['status']);
        $this->assertStringContainsString('Insufficient Privileges', $response['body']);
    }

    public function testAuditPageRejectsOrdinaryUsers(): void
    {
        $response = $this->requestPage(
            'audit/index.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertSame(403, $response['status']);
        $this->assertStringContainsString('Insufficient Privileges', $response['body']);
    }

    public function testAdminCanRenderAuditPage(): void
    {
        $response = $this->requestPage(
            'audit/index.php',
            [],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('Audit Log', $response['body']);
        $this->assertStringContainsString('append-only', $response['body']);
        $this->assertStringContainsString('people.updated', $response['body']);
    }

    public function testAdminCanExportAuditCsv(): void
    {
        $response = $this->requestPage(
            'audit/index.php',
            ['export' => 'csv'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );

        $this->assertSame(200, $response['status']);
        $this->assertStringContainsString('id,timestamp,event_type,entity_type,entity_id,action,actor,ip_address,changes,context', $response['body']);
        $this->assertStringContainsString('people.updated,people,TEST001,update,TEST002,127.0.0.1', $response['body']);
    }
}
