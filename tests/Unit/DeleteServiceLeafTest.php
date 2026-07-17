<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/delete_service.php';

/**
 * Phase 3 of #272: the cheap-win entities on the harness — two leaves
 * (access request, resource review) and one block-if-in-use entity (venue).
 * These exercise the empty-teardown path and the new "blockers" refusal.
 */
class DeleteServiceLeafTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    // ── access request (leaf; deleting a denied one unblocks re-request) ──

    public function testDeleteAccessRequestRemovesItAndIsAudited(): void
    {
        $this->db->exec("INSERT INTO access_requests (idir, name, status) VALUES ('zzlockout', 'ZZ Person', 'Denied')");
        $id = (string)$this->db->lastInsertId();

        $plan = deletePlan($this->db, 'access_request', $id);
        $this->assertTrue($plan['ok']);
        $this->assertSame('Access Request', $plan['label']);
        $this->assertSame($id, $plan['confirm_token']);

        $result = executeDelete($this->db, 'access_request', $id, $id);
        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM access_requests WHERE idir = 'zzlockout'")->fetchColumn());
        $this->assertGreaterThanOrEqual(1, (int)$this->db->query(
            "SELECT COUNT(*) FROM audit_log WHERE entity_type = 'access_requests' AND action = 'delete'"
        )->fetchColumn());
    }

    public function testWrongTokenKeepsTheAccessRequest(): void
    {
        $this->db->exec("INSERT INTO access_requests (idir, name, status) VALUES ('zzkeep', 'ZZ', 'Denied')");
        $id = (string)$this->db->lastInsertId();
        $result = executeDelete($this->db, 'access_request', $id, 'nope');
        $this->assertSame('danger', $result['type']);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM access_requests WHERE idir = 'zzkeep'")->fetchColumn());
    }

    // ── resource review (leaf) ──

    public function testDeleteResourceReviewRemovesIt(): void
    {
        $this->db->exec(
            "INSERT INTO resource_reviews (review_id, created_by, resource_type, resource_name, status)
             VALUES ('ZZRR', 'zz', 'video', 'ZZ Resource', 'Draft')"
        );
        $result = executeDelete($this->db, 'resource_review', 'ZZRR', 'ZZRR');
        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM resource_reviews WHERE review_id = 'ZZRR'")->fetchColumn());
    }

    // ── venue (block-if-in-use) ──

    public function testDeleteVenueWithNoClassesSucceeds(): void
    {
        $this->db->exec("INSERT INTO venues (venue_id, venue_name) VALUES (9001, 'ZZ Empty Venue')");
        $result = executeDelete($this->db, 'venue', '9001', '9001');
        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM venues WHERE venue_id = 9001")->fetchColumn());
    }

    public function testDeleteVenueWithClassesIsRefused(): void
    {
        $this->db->exec("INSERT INTO venues (venue_id, venue_name) VALUES (9002, 'ZZ Used Venue')");
        $this->db->exec("INSERT INTO classes (class_id, course_id, venue_id, status) VALUES ('ZZVC', 'COURSE001', 9002, 'Active')");

        // The plan refuses (so the GET shows the reason instead of a confirm page).
        $plan = deletePlan($this->db, 'venue', '9002');
        $this->assertFalse($plan['ok']);
        $this->assertStringContainsString('class', strtolower($plan['message']));

        // And a direct POST (even with the right token) is refused too.
        $result = executeDelete($this->db, 'venue', '9002', '9002');
        $this->assertSame('danger', $result['type']);
        $this->assertStringContainsString('Cannot delete', $result['message']);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM venues WHERE venue_id = 9002")->fetchColumn(), 'venue must survive');
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM classes WHERE class_id = 'ZZVC'")->fetchColumn(), 'its class must be untouched');
    }
}
