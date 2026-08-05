<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Tests for the ELM enrolment sync heartbeat (#318) —
 * sync/includes/enrolment_sync_service.php::notifyEnrolmentSyncRun().
 */
class EnrolmentSyncHeartbeatTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../sync/includes/enrolment_sync_service.php';
        $GLOBALS['db'] = $this->db;
    }

    public function testHeartbeatQueuesWhenWired(): void
    {
        $this->db->exec("INSERT INTO people (idir, first_name, last_name, email, role_level) VALUES ('tele2', 'Tele', 'Metry', 'tele2@gov.bc.ca', 0)");
        $personId = (int)$this->db->lastInsertId();
        $this->db->exec("INSERT INTO functions (category, name, description) VALUES ('Technology Support', 'Telemetry Monitoring', '')");
        $functionId = (int)$this->db->lastInsertId();
        $this->db->exec("INSERT INTO functions_people (function_id, person_id) VALUES ($functionId, $personId)");
        $this->db->exec("UPDATE email_templates SET recipient_function_id = $functionId, is_active = 1 WHERE slug = 'elm-enrolment-sync-heartbeat'");

        $result = notifyEnrolmentSyncRun($this->db, 250, 12, '2026-07-24 06:00:00', '2026-07-24 07:15:00');

        $this->assertSame(1, $result['heartbeat']);
        $row = $this->db->query("SELECT subject, body_text FROM email_queue ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertStringContainsString('ELM enrolment sync ran 2026-07-24', $row['subject']);
        $this->assertStringContainsString('12', $row['subject']);
        $this->assertStringContainsString('250', $row['subject']);
        $this->assertStringContainsString('2026-07-24 06:00:00', $row['body_text'], 'export file age is part of the signal');
    }

    public function testHeartbeatSilentWhileDormant(): void
    {
        // Fresh DB: template seeded inactive/unwired — nothing queued, no error.
        $result = notifyEnrolmentSyncRun($this->db, 250, 0, null, '2026-07-24 07:15:00');
        $this->assertSame(0, $result['heartbeat']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
    }

    public function testHeartbeatIsNotDigestEligible(): void
    {
        $flag = $this->db->query("SELECT allow_daily_digest FROM email_templates WHERE slug = 'elm-enrolment-sync-heartbeat'")->fetchColumn();
        $this->assertSame(0, (int)$flag, 'a heartbeat must always arrive instantly');
    }
}
