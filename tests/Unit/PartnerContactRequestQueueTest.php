<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Issue #453 phase 4 part 2: partner contact requests move out of
 * storage/partner_contact_requests.json and into `access_requests`.
 *
 * The JSON file was approved by ARRAY INDEX — `req_index` plus `array_splice` —
 * so two concurrent approvals spliced the wrong row, and the queue had no audit
 * trail at all.
 *
 * The dangerous part of the fold is that `access_requests` already holds staff
 * onboarding requests, and approving one of those grants an internal account. A
 * partner request leaking into the staff approval queue on people.php would let
 * an admin grant internal access by mistake, so `kind` is load-bearing and every
 * read filters on it. Those are the first tests here on purpose.
 */
class PartnerContactRequestQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/partner_service.php';

        $this->db->exec(
            "INSERT INTO partners (id, name, slug, status) VALUES
                (980, 'Ministry of Widgets', 'ministry-of-widgets', 'active'),
                (981, 'Office of Gadgets', 'office-of-gadgets', 'active')"
        );
    }

    private function seedStaffRequest(string $idir = 'staffhopeful'): void
    {
        $this->db->prepare(
            "INSERT INTO access_requests (idir, kind, name, email, status)
             VALUES (?, 'staff', 'Staff Hopeful', 'staff.hopeful@gov.bc.ca', 'Pending')"
        )->execute([$idir]);
    }

    // ---- the escalation guard ------------------------------------------

    public function testPartnerRequestsDoNotAppearInTheStaffQueue(): void
    {
        $this->seedStaffRequest();
        createPartnerContactRequest($this->db, 980, [
            'idir' => 'clpahopeful',
            'name' => 'Clpa Hopeful',
            'email' => 'clpa@gov.bc.ca',
        ]);

        $staffPending = $this->db->query(
            "SELECT idir FROM access_requests WHERE kind = 'staff' AND status = 'Pending'"
        )->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertSame(['staffhopeful'], $staffPending, 'the staff queue must contain only staff requests');
    }

    public function testStaffRequestsDoNotAppearInThePartnerQueue(): void
    {
        $this->seedStaffRequest();
        createPartnerContactRequest($this->db, 980, [
            'idir' => 'clpahopeful',
            'name' => 'Clpa Hopeful',
            'email' => 'clpa@gov.bc.ca',
        ]);

        $partnerPending = array_column(listPendingPartnerContactRequests($this->db), 'idir');
        $this->assertSame(['clpahopeful'], $partnerPending);
    }

    // ---- what the UNIQUE constraint has to allow -----------------------

    /**
     * The old `idir UNIQUE` could not express this: one person administering two
     * partners needs two rows.
     */
    public function testOnePersonCanRequestTwoDifferentPartners(): void
    {
        $first = createPartnerContactRequest($this->db, 980, ['idir' => 'twohats', 'name' => 'Two Hats', 'email' => 'two@gov.bc.ca']);
        $second = createPartnerContactRequest($this->db, 981, ['idir' => 'twohats', 'name' => 'Two Hats', 'email' => 'two@gov.bc.ca']);

        $this->assertSame('success', $first['type']);
        $this->assertSame('success', $second['type'], $second['message']);
        $this->assertCount(2, listPendingPartnerContactRequests($this->db));
    }

    /**
     * And a partner request must not collide with that same person's staff
     * onboarding request.
     */
    public function testAPartnerRequestCoexistsWithTheSamePersonsStaffRequest(): void
    {
        $this->seedStaffRequest('bothqueues');

        $result = createPartnerContactRequest($this->db, 980, [
            'idir' => 'bothqueues',
            'name' => 'Both Queues',
            'email' => 'both@gov.bc.ca',
        ]);

        $this->assertSame('success', $result['type'], $result['message']);
    }

    /**
     * SQLite treats NULLs as distinct in a unique index, so a plain
     * UNIQUE(idir, kind, partner_id) would not constrain staff rows at all —
     * partner_id is NULL for every one of them. The index uses
     * COALESCE(partner_id, 0) for exactly this reason, and onboarding.php reads
     * its single row with LIMIT 1, so a duplicate would silently shadow one.
     */
    public function testTheStaffQueueStillRejectsADuplicateRequest(): void
    {
        $this->seedStaffRequest('onlyonce');

        $this->expectException(\PDOException::class);
        $this->seedStaffRequest('onlyonce');
    }

    public function testASecondRequestForTheSamePartnerIsRejected(): void
    {
        createPartnerContactRequest($this->db, 980, ['idir' => 'dupe', 'name' => 'Dupe Person', 'email' => 'dupe@gov.bc.ca']);
        $again = createPartnerContactRequest($this->db, 980, ['idir' => 'dupe', 'name' => 'Dupe Person', 'email' => 'dupe@gov.bc.ca']);

        $this->assertSame('warning', $again['type']);
        $this->assertCount(1, listPendingPartnerContactRequests($this->db));
    }

    // ---- approval is keyed by id, not array position -------------------

    /**
     * The JSON queue spliced by array index, so approving request 0 while another
     * admin had just removed request 0 approved the wrong person. Ids do not
     * shift.
     */
    public function testApprovalIsAddressedByIdSoConcurrentReviewCannotHitTheWrongRow(): void
    {
        createPartnerContactRequest($this->db, 980, ['idir' => 'first', 'name' => 'First Person', 'email' => 'first@gov.bc.ca']);
        createPartnerContactRequest($this->db, 981, ['idir' => 'second', 'name' => 'Second Person', 'email' => 'second@gov.bc.ca']);

        $pending = listPendingPartnerContactRequests($this->db);
        $secondId = (int)$pending[1]['id'];

        // Another reviewer dismisses the first request in the meantime.
        dismissPartnerContactRequest($this->db, (int)$pending[0]['id'], 'reviewer');

        $result = approvePartnerContactRequest($this->db, $secondId, 'reviewer');

        $this->assertSame('success', $result['type'], $result['message']);
        $contact = $this->db->query(
            "SELECT pc.idir, pc.person_id FROM partner_contacts pc WHERE pc.partner_id = 981"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('second', $contact['idir'], 'the right person must be approved');
        $this->assertNotNull($contact['person_id']);
    }

    public function testApprovalCreatesTheLinkedContactAndMarksTheRequestApproved(): void
    {
        createPartnerContactRequest($this->db, 980, ['idir' => 'newclpa', 'name' => 'New Clpa', 'email' => 'new@gov.bc.ca']);
        $id = (int)listPendingPartnerContactRequests($this->db)[0]['id'];

        $result = approvePartnerContactRequest($this->db, $id, 'reviewer');
        $this->assertSame('success', $result['type'], $result['message']);

        $row = $this->db->query("SELECT status, reviewed_by FROM access_requests WHERE id = $id")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('Approved', $row['status']);
        $this->assertSame('reviewer', $row['reviewed_by']);

        $person = $this->db->query("SELECT account_type FROM people WHERE idir = 'newclpa'")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('partner', $person['account_type']);
    }

    /**
     * A request that cannot be granted must stay Pending so it can be corrected,
     * rather than being marked Approved with nothing behind it.
     */
    public function testAFailedApprovalLeavesTheRequestPending(): void
    {
        $this->db->prepare(
            "INSERT INTO access_requests (idir, kind, partner_id, name, email, status)
             VALUES ('unknown', 'partner_contact', 980, 'Unknown', 'unknown@gov.bc.ca', 'Pending')"
        )->execute();
        $id = (int)$this->db->query("SELECT id FROM access_requests WHERE idir = 'unknown'")->fetchColumn();

        $result = approvePartnerContactRequest($this->db, $id, 'reviewer');

        $this->assertSame('danger', $result['type']);
        $this->assertSame('Pending', $this->db->query("SELECT status FROM access_requests WHERE id = $id")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM partner_contacts")->fetchColumn());
    }

    public function testDismissMarksDeniedRatherThanDeleting(): void
    {
        createPartnerContactRequest($this->db, 980, ['idir' => 'nope', 'name' => 'No Pe', 'email' => 'nope@gov.bc.ca']);
        $id = (int)listPendingPartnerContactRequests($this->db)[0]['id'];

        dismissPartnerContactRequest($this->db, $id, 'reviewer');

        $row = $this->db->query("SELECT status, reviewed_by FROM access_requests WHERE id = $id")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('Denied', $row['status'], 'the record is kept — the JSON queue simply lost dismissed requests');
        $this->assertSame('reviewer', $row['reviewed_by']);
        $this->assertSame([], listPendingPartnerContactRequests($this->db));
    }

    /**
     * The whole queue now sits behind audit triggers, which the JSON file never had.
     */
    public function testRequestsAreAudited(): void
    {
        $this->db->exec("DELETE FROM audit_log");
        createPartnerContactRequest($this->db, 980, ['idir' => 'audited', 'name' => 'Aud Ited', 'email' => 'aud@gov.bc.ca']);

        $ctx = $this->db->query(
            "SELECT context_json FROM audit_log WHERE entity_type = 'access_requests' AND action = 'insert'"
        )->fetchColumn();
        $this->assertNotFalse($ctx, 'an insert audit row must exist');

        $decoded = json_decode((string)$ctx, true);
        $this->assertSame('partner_contact', $decoded['kind'], 'the trigger must record kind');
        $this->assertSame(980, (int)$decoded['partner_id'], 'and which partner');
    }

    public function testListIncludesThePartnerNameForDisplay(): void
    {
        createPartnerContactRequest($this->db, 980, ['idir' => 'named', 'name' => 'Na Med', 'email' => 'named@gov.bc.ca']);

        $this->assertSame('Ministry of Widgets', listPendingPartnerContactRequests($this->db)[0]['partner_name']);
    }
}
