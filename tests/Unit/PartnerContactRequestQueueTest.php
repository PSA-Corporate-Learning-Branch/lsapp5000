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
            "SELECT pe.idir, pc.person_id
               FROM partner_contacts pc
               INNER JOIN people pe ON pe.id = pc.person_id
              WHERE pc.partner_id = 981"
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

    // ---- review findings on PR #461 ------------------------------------

    /**
     * The grant and the queue transition must be one unit. createLinkedPartnerContact()
     * commits its own transaction when none is open, so the contact used to be durable
     * before the status UPDATE — and that UPDATE checked neither kind nor status. A
     * reviewer dismissing between the SELECT and the UPDATE had their denial silently
     * overwritten with 'Approved'.
     */
    public function testApprovalDoesNotOverwriteADenialThatLandedFirst(): void
    {
        createPartnerContactRequest($this->db, 980, ['idir' => 'raced', 'name' => 'Raced Person', 'email' => 'raced@gov.bc.ca']);
        $id = (int)listPendingPartnerContactRequests($this->db)[0]['id'];

        // Another reviewer denies it before this approval commits.
        dismissPartnerContactRequest($this->db, $id, 'other-reviewer');

        $result = approvePartnerContactRequest($this->db, $id, 'reviewer');

        $this->assertNotSame('success', $result['type']);
        $this->assertSame(
            'Denied',
            $this->db->query("SELECT status FROM access_requests WHERE id = $id")->fetchColumn(),
            'the denial must stand'
        );
        $this->assertSame(
            0,
            (int)$this->db->query(
                "SELECT COUNT(*) FROM partner_contacts pc
                   INNER JOIN people pe ON pe.id = pc.person_id WHERE pe.idir = 'raced'"
            )->fetchColumn(),
            'and no contact may be granted'
        );
    }

    /**
     * Approving twice must not produce two contacts for the same person and partner.
     */
    public function testApprovingTheSameRequestTwiceGrantsOnlyOneContact(): void
    {
        createPartnerContactRequest($this->db, 980, ['idir' => 'once', 'name' => 'Once Only', 'email' => 'once@gov.bc.ca']);
        $id = (int)listPendingPartnerContactRequests($this->db)[0]['id'];

        $first = approvePartnerContactRequest($this->db, $id, 'reviewer');
        $second = approvePartnerContactRequest($this->db, $id, 'reviewer');

        $this->assertSame('success', $first['type']);
        $this->assertNotSame('success', $second['type'], 'the second approval must not succeed');
        $this->assertSame(
            1,
            (int)$this->db->query(
                "SELECT COUNT(*) FROM partner_contacts pc
                   INNER JOIN people pe ON pe.id = pc.person_id
                  WHERE pe.idir = 'once' AND pc.partner_id = 980"
            )->fetchColumn()
        );
    }

    /**
     * A denied applicant must be able to reapply. Previously the service returned
     * 'warning' for the existing Denied row, nothing re-entered the queue, and the
     * caller still fired the "contact requested" email — so an administrator got a
     * ghost request with nothing to review and the applicant got no feedback.
     */
    public function testADeniedApplicantCanReapplyAndTheRequestReopens(): void
    {
        createPartnerContactRequest($this->db, 980, ['idir' => 'secondchance', 'name' => 'Second Chance', 'email' => 'sc@gov.bc.ca']);
        $id = (int)listPendingPartnerContactRequests($this->db)[0]['id'];
        dismissPartnerContactRequest($this->db, $id, 'reviewer');

        $again = createPartnerContactRequest($this->db, 980, [
            'idir' => 'secondchance',
            'name' => 'Second Chance',
            'email' => 'sc@gov.bc.ca',
        ]);

        $this->assertSame('success', $again['type'], 'reapplying must reopen the request');
        $this->assertTrue($again['queued'], 'and must report that the queue actually changed');
        $this->assertCount(1, listPendingPartnerContactRequests($this->db));
    }

    /**
     * An already-approved person is a different case: re-queueing them hides a
     * broken grant. Report it instead, and do not claim the queue changed.
     */
    public function testAnApprovedApplicantIsNotSilentlyRequeued(): void
    {
        createPartnerContactRequest($this->db, 980, ['idir' => 'alreadyin', 'name' => 'Already In', 'email' => 'ai@gov.bc.ca']);
        $id = (int)listPendingPartnerContactRequests($this->db)[0]['id'];
        approvePartnerContactRequest($this->db, $id, 'reviewer');

        $again = createPartnerContactRequest($this->db, 980, [
            'idir' => 'alreadyin',
            'name' => 'Already In',
            'email' => 'ai@gov.bc.ca',
        ]);

        $this->assertSame('warning', $again['type']);
        $this->assertFalse($again['queued'], 'nothing entered the queue, so no notification may be sent');
        $this->assertSame([], listPendingPartnerContactRequests($this->db));
    }

    /**
     * A still-pending duplicate must not re-notify either.
     */
    public function testAPendingDuplicateReportsThatNothingWasQueued(): void
    {
        createPartnerContactRequest($this->db, 980, ['idir' => 'pend', 'name' => 'Pend Ing', 'email' => 'p@gov.bc.ca']);
        $again = createPartnerContactRequest($this->db, 980, ['idir' => 'pend', 'name' => 'Pend Ing', 'email' => 'p@gov.bc.ca']);

        $this->assertFalse($again['queued']);
    }

    /**
     * access_requests.partner_id is a new foreign key, so partner teardown has to
     * account for it or deleting a partner with any request history fails with
     * "FOREIGN KEY constraint failed" (reproduced on PR #461).
     */
    public function testDeletingAPartnerAlsoRemovesItsRequestHistory(): void
    {
        $this->db->exec('PRAGMA foreign_keys = ON');
        createPartnerContactRequest($this->db, 981, ['idir' => 'histperson', 'name' => 'Hist Person', 'email' => 'h@gov.bc.ca']);
        $id = (int)listPendingPartnerContactRequests($this->db)[0]['id'];
        dismissPartnerContactRequest($this->db, $id, 'reviewer');

        $result = deletePartner($this->db, 981);

        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertSame(
            0,
            (int)$this->db->query("SELECT COUNT(*) FROM access_requests WHERE partner_id = 981")->fetchColumn()
        );
    }

    /**
     * Staff onboarding rows carry a NULL partner_id and must survive untouched.
     */
    public function testDeletingAPartnerLeavesStaffRequestsAlone(): void
    {
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->seedStaffRequest('untouched');
        createPartnerContactRequest($this->db, 981, ['idir' => 'goes', 'name' => 'Goes Away', 'email' => 'g@gov.bc.ca']);

        deletePartner($this->db, 981);

        $this->assertSame(
            1,
            (int)$this->db->query("SELECT COUNT(*) FROM access_requests WHERE idir = 'untouched'")->fetchColumn()
        );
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
