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

    private string $requestsFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $this->db->exec("UPDATE people SET role_level = 2 WHERE idir = 'TEST001'");
        $this->db->exec(
            "INSERT INTO partners (id, name, slug, status)
             VALUES (970, 'Ministry of Widgets', 'ministry-of-widgets', 'active')"
        );

        $this->requestsFile = sys_get_temp_dir() . '/lsapp-tests/partner_contact_requests.json';
        @mkdir(dirname($this->requestsFile), 0777, true);
        $this->writeQueue([[
            'partner_id' => 970,
            'partner_slug' => 'ministry-of-widgets',
            'partner_name' => 'Ministry of Widgets',
            'name' => 'Tanya Testcase',
            'email' => 'tanya.testcase@gov.bc.ca',
            'idir' => 'ttestcase',
            'title' => 'Learning Specialist',
            'timestamp' => '2026-08-21T00:00:00+00:00',
        ]]);
    }

    protected function tearDown(): void
    {
        @unlink($this->requestsFile);
        parent::tearDown();
    }

    /** @param list<array<string, mixed>> $requests */
    private function writeQueue(array $requests): void
    {
        file_put_contents($this->requestsFile, json_encode($requests, JSON_PRETTY_PRINT));
    }

    /** @return list<array<string, mixed>> */
    private function readQueue(): array
    {
        return json_decode((string)file_get_contents($this->requestsFile), true) ?: [];
    }

    private function approve(int $index = 0): array
    {
        return $this->requestPage(
            'partners/index.php',
            ['tab' => 'requests'],
            [
                'action' => 'approve_contact_request',
                'req_index' => (string)$index,
                'csrf_token' => 'tok',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'tok'],
            ['STORAGE_DIR' => dirname($this->requestsFile) . '/']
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
            "SELECT * FROM partner_contacts WHERE partner_id = 970 AND idir = 'ttestcase'"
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

        $this->assertSame([], $this->readQueue(), 'an approved request must not linger');
    }

    /**
     * The old handler spliced the queue unconditionally, so a failed approval lost
     * the request AND granted nothing. A request that cannot be approved has to
     * stay put so it can be corrected and retried.
     */
    public function testAFailedApprovalKeepsTheRequestAndWritesNoContact(): void
    {
        $this->writeQueue([[
            'partner_id' => 970,
            'partner_name' => 'Ministry of Widgets',
            'name' => 'Unknown',
            'email' => 'unknown@gov.bc.ca',
            'idir' => 'unknown',
            'title' => '',
            'timestamp' => '2026-08-21T00:00:00+00:00',
        ]]);

        $this->approve();

        $this->assertCount(1, $this->readQueue(), 'the request must stay in the queue');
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
        $this->writeQueue([[
            'partner_id' => 970,
            'partner_name' => 'Ministry of Widgets',
            'name' => 'Test User 1',
            'email' => 'test1@example.com',
            'idir' => 'TEST001',
            'title' => 'Admin',
            'timestamp' => '2026-08-21T00:00:00+00:00',
        ]]);

        $this->approve();

        $person = $this->db->query("SELECT account_type, role_level FROM people WHERE idir = 'TEST001'")
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('staff', $person['account_type'], 'must not be demoted to a partner account');
        $this->assertSame(2, (int)$person['role_level'], 'must not lose super');
    }
}
