<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class AccessRequestsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $GLOBALS['db'] = $this->db;
        global $db;
        $db = $this->db;

        require_once __DIR__ . '/../../includes/config.php';
    }

    public function testAccessRequestsTableExists(): void
    {
        $tables = $this->db->query(
            "SELECT name FROM sqlite_master WHERE type='table' AND name='access_requests'"
        )->fetchColumn();

        $this->assertEquals('access_requests', $tables);
    }

    public function testInsertPendingRequest(): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO access_requests (idir, name, email, title, department, division, branch, status)
            VALUES (:idir, :name, :email, :title, :dept, :div, :branch, 'Pending')
        ");
        $stmt->execute([
            ':idir' => 'newuser',
            ':name' => 'New User',
            ':email' => 'new.user@gov.bc.ca',
            ':title' => 'Analyst',
            ':dept' => 'BC Public Service Agency',
            ':div' => 'Human Resources',
            ':branch' => 'HR Operations',
        ]);

        $row = $this->db->query("SELECT * FROM access_requests WHERE idir = 'newuser'")->fetch();
        $this->assertEquals('Pending', $row['status']);
        $this->assertEquals('New User', $row['name']);
        $this->assertNull($row['reviewed_by']);
        $this->assertNotNull($row['created_at']);
    }

    public function testUniqueIdirConstraint(): void
    {
        $this->db->exec("INSERT INTO access_requests (idir, name, status) VALUES ('dupeuser', 'User 1', 'Pending')");

        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO access_requests (idir, name, status) VALUES ('dupeuser', 'User 2', 'Pending')");
    }

    public function testStatusCheckConstraint(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->exec("INSERT INTO access_requests (idir, name, status) VALUES ('badstatus', 'Test', 'Invalid')");
    }

    public function testApproveRequest(): void
    {
        $this->db->exec("
            INSERT INTO access_requests (idir, name, email, title, division, status)
            VALUES ('approvetest', 'Approve Test', 'approve@gov.bc.ca', 'Tester', 'Some Division', 'Pending')
        ");

        // Simulate approval: create person + update request
        $this->db->beginTransaction();

        $this->db->exec("
            INSERT INTO people (IDIR, Name, Email, Title, Status, Super, Role)
            VALUES ('approvetest', 'Approve Test', 'approve@gov.bc.ca', 'Tester', 'Active', '0', NULL)
        ");

        $stmt = $this->db->prepare("
            UPDATE access_requests SET status = 'Approved', reviewed_by = :by, reviewed_at = datetime('now')
            WHERE idir = 'approvetest'
        ");
        $stmt->execute([':by' => 'TEST002']);

        $this->db->commit();

        // Verify person was created
        $person = $this->db->query("SELECT * FROM people WHERE IDIR = 'approvetest'")->fetch();
        $this->assertNotFalse($person);
        $this->assertEquals('Active', $person['Status']);
        $this->assertEquals('0', $person['Super']);

        // Verify request was updated
        $request = $this->db->query("SELECT * FROM access_requests WHERE idir = 'approvetest'")->fetch();
        $this->assertEquals('Approved', $request['status']);
        $this->assertEquals('TEST002', $request['reviewed_by']);
        $this->assertNotNull($request['reviewed_at']);
    }

    public function testDenyRequest(): void
    {
        $this->db->exec("
            INSERT INTO access_requests (idir, name, status)
            VALUES ('denytest', 'Deny Test', 'Pending')
        ");

        $stmt = $this->db->prepare("
            UPDATE access_requests SET status = 'Denied', reviewed_by = :by, reviewed_at = datetime('now')
            WHERE idir = 'denytest'
        ");
        $stmt->execute([':by' => 'TEST002']);

        $request = $this->db->query("SELECT * FROM access_requests WHERE idir = 'denytest'")->fetch();
        $this->assertEquals('Denied', $request['status']);

        // Verify no person was created
        $person = $this->db->query("SELECT * FROM people WHERE IDIR = 'denytest'")->fetch();
        $this->assertFalse($person);
    }

    public function testAutoApproveCorporateLearning(): void
    {
        // Simulate the auto-approve flow for Corporate Learning division
        $this->db->beginTransaction();

        $this->db->exec("
            INSERT INTO people (IDIR, Name, Email, Title, Status, Super, Role)
            VALUES ('cluser', 'CL User', 'cl.user@gov.bc.ca', 'Specialist', 'Active', '0', NULL)
        ");

        $this->db->exec("
            INSERT INTO access_requests (idir, name, email, division, status, reviewed_by, reviewed_at)
            VALUES ('cluser', 'CL User', 'cl.user@gov.bc.ca', 'Corporate Learning', 'Approved', 'auto:corporate-learning', datetime('now'))
        ");

        $this->db->commit();

        $person = $this->db->query("SELECT * FROM people WHERE IDIR = 'cluser'")->fetch();
        $this->assertEquals('Active', $person['Status']);

        $request = $this->db->query("SELECT * FROM access_requests WHERE idir = 'cluser'")->fetch();
        $this->assertEquals('Approved', $request['status']);
        $this->assertEquals('auto:corporate-learning', $request['reviewed_by']);
    }

    public function testPendingRequestsQuery(): void
    {
        $this->db->exec("INSERT INTO access_requests (idir, name, status) VALUES ('pending1', 'Pending 1', 'Pending')");
        $this->db->exec("INSERT INTO access_requests (idir, name, status) VALUES ('pending2', 'Pending 2', 'Pending')");
        $this->db->exec("INSERT INTO access_requests (idir, name, status) VALUES ('approved1', 'Approved 1', 'Approved')");

        $pending = $this->db->query(
            "SELECT * FROM access_requests WHERE status = 'Pending' ORDER BY created_at ASC"
        )->fetchAll();

        $this->assertCount(2, $pending);
        $this->assertEquals('pending1', $pending[0]['idir']);
        $this->assertEquals('pending2', $pending[1]['idir']);
    }

    public function testApiResponseJsonStored(): void
    {
        $apiResponse = json_encode(['name' => 'Test,User', 'level2_division' => 'Corporate Learning']);

        $stmt = $this->db->prepare("
            INSERT INTO access_requests (idir, name, api_response_json, status)
            VALUES ('jsontest', 'Test User', :json, 'Pending')
        ");
        $stmt->execute([':json' => $apiResponse]);

        $row = $this->db->query("SELECT api_response_json FROM access_requests WHERE idir = 'jsontest'")->fetch();
        $decoded = json_decode($row['api_response_json'], true);
        $this->assertEquals('Corporate Learning', $decoded['level2_division']);
    }

    public function testAuditTrailOnInsert(): void
    {
        $this->db->exec("INSERT INTO access_requests (idir, name, status) VALUES ('auditins', 'Audit Ins', 'Pending')");

        $audit = $this->db->query(
            "SELECT * FROM audit_log WHERE entity_type = 'access_requests' AND action = 'insert' ORDER BY id DESC LIMIT 1"
        )->fetch();

        $this->assertNotFalse($audit);
        $this->assertEquals('access_request.inserted', $audit['event_type']);
        $context = json_decode($audit['context_json'], true);
        $this->assertEquals('auditins', $context['idir']);
    }

    public function testAuditTrailOnUpdate(): void
    {
        $this->db->exec("INSERT INTO access_requests (idir, name, status) VALUES ('auditupd', 'Audit Upd', 'Pending')");
        $this->db->exec("UPDATE access_requests SET status = 'Approved', reviewed_by = 'admin' WHERE idir = 'auditupd'");

        $audit = $this->db->query(
            "SELECT * FROM audit_log WHERE entity_type = 'access_requests' AND action = 'update' ORDER BY id DESC LIMIT 1"
        )->fetch();

        $this->assertNotFalse($audit);
        $changes = json_decode($audit['changes_json'], true);
        $this->assertEquals('Pending', $changes['status']['old']);
        $this->assertEquals('Approved', $changes['status']['new']);
    }
}
