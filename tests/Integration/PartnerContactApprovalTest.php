<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Issue #453 phase 4, driven through the real admin POST.
 *
 * Approving a partner contact request used to insert person_id via
 *     (SELECT id FROM people WHERE idir = ? COLLATE NOCASE)
 * which yields NULL for anyone not already in `people` — which every partner
 * administrator is. The row was written, the request was spliced out of the
 * queue, the UI said "approved", and LearningHUB authorization granted nothing
 * because it INNER JOINs people on person_id. That is how CIRMO's administrator
 * was approved and then locked out.
 *
 * Tested through the page rather than the service because the service was never
 * the problem — the call site was.
 */
class PartnerContactApprovalTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $this->db->exec("UPDATE people SET role_level = 2 WHERE idir = 'TEST001'");
        $this->db->exec(
            "INSERT INTO partners (id, name, slug, status)
             VALUES (970, 'Ministry of Widgets', 'ministry-of-widgets', 'active')"
        );

        $this->seedRequest('ttestcase', 'Tanya Testcase', 'tanya.testcase@gov.bc.ca');
    }

    private function seedRequest(string $idir, string $name, string $email, int $partnerId = 970): int
    {
        $this->db->prepare(
            "INSERT INTO access_requests (idir, kind, partner_id, name, email, title, status, created_at)
             VALUES (?, 'partner_contact', ?, ?, ?, 'Learning Specialist', 'Pending', '2026-08-21 00:00:00')"
        )->execute([$idir, $partnerId, $name, $email]);

        return (int)$this->db->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    private function pendingRequests(): array
    {
        return $this->db->query(
            "SELECT * FROM access_requests WHERE kind = 'partner_contact' AND status = 'Pending'"
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function approve(?int $requestId = null): array
    {
        $requestId ??= (int)$this->pendingRequests()[0]['id'];

        return $this->requestPage(
            'partners/index.php',
            ['tab' => 'requests'],
            [
                'action' => 'approve_contact_request',
                'request_id' => (string)$requestId,
                'csrf_token' => 'tok',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'tok']
        );
    }

    /**
     * The regression, end to end: approving somebody who is not in `people` must
     * leave them able to actually reach their dashboard.
     */
    public function testApprovingSomeoneNotInTheDirectoryLinksThemToARealPerson(): void
    {
        $this->approve();

        $contact = $this->db->query(
            "SELECT pc.*, pe.idir FROM partner_contacts pc
               INNER JOIN people pe ON pe.id = pc.person_id
              WHERE pc.partner_id = 970 AND pe.idir = 'ttestcase'"
        )->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse($contact, 'the contact must exist');
        $this->assertNotNull($contact['person_id'], 'person_id must never be NULL — this is the whole bug');

        $person = $this->db->query("SELECT * FROM people WHERE id = " . (int)$contact['person_id'])
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('ttestcase', $person['idir']);
        $this->assertSame('partner', $person['account_type']);
        $this->assertSame(0, (int)$person['role_level'], 'approval must not grant internal access');
    }

    /**
     * The authorization query the LearningHUB actually runs. If this returns zero
     * the person is locked out, whatever the contact row looks like.
     */
    public function testTheApprovedContactSatisfiesTheHubAuthorizationJoin(): void
    {
        $this->approve();

        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM partner_contacts pc
               INNER JOIN people pe ON pe.id = pc.person_id
              WHERE pc.partner_id = ? AND pe.idir = ? COLLATE NOCASE AND pc.retired_at IS NULL"
        );
        $stmt->execute([970, 'ttestcase']);

        $this->assertSame(1, (int)$stmt->fetchColumn(), 'the approved admin must pass hubCanManagePartner()');
    }

    public function testTheRequestLeavesTheQueueOnSuccess(): void
    {
        $this->approve();

        $this->assertSame([], $this->pendingRequests(), 'an approved request must not stay pending');
        $this->assertSame(
            'Approved',
            $this->db->query("SELECT status FROM access_requests WHERE idir = 'ttestcase'")->fetchColumn(),
            'and is kept as a record rather than deleted'
        );
    }

    /**
     * The old handler spliced the queue unconditionally, so a failed approval lost
     * the request AND granted nothing. A request that cannot be approved has to
     * stay put so it can be corrected and retried.
     */
    public function testAFailedApprovalKeepsTheRequestAndWritesNoContact(): void
    {
        $this->db->exec("DELETE FROM access_requests WHERE kind = 'partner_contact'");
        $this->seedRequest('unknown', 'Unknown', 'unknown@gov.bc.ca');

        $this->approve();

        $this->assertCount(1, $this->pendingRequests(), 'the request must stay pending');
        $this->assertSame(
            0,
            (int)$this->db->query("SELECT COUNT(*) FROM partner_contacts WHERE partner_id = 970")->fetchColumn(),
            'and no contact may be written'
        );
    }

    /**
     * A partner admin who is already Branch staff — one real contact is a super
     * user across three partners — must be linked, not rewritten.
     */
    public function testApprovingExistingStaffLinksWithoutDemotingThem(): void
    {
        $this->db->exec("DELETE FROM access_requests WHERE kind = 'partner_contact'");
        $this->seedRequest('test001', 'Test User 1', 'test1@example.com');

        $this->approve();

        $person = $this->db->query("SELECT account_type, role_level FROM people WHERE idir = 'TEST001'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('staff', $person['account_type'], 'must not be demoted to a partner account');
        $this->assertSame(2, (int)$person['role_level'], 'must not lose super');
    }
}
