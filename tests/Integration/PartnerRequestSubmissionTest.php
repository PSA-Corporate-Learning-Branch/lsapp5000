<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

/**
 * The public LearningHUB partner-intake form creates the requested partner and
 * its linked primary contact as one transaction.
 */
class PartnerRequestSubmissionTest extends TestCase
{
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testSubmissionCreatesAPartnerAndLinkedContact(): void
    {
        $response = $this->requestPage(
            'learninghub/partners/new-partner-form.php',
            [],
            [
                'csrf_token' => 'tok',
                'name' => 'Ministry of Testing',
                'description' => 'A production partner request.',
                'link' => 'https://example.gov.bc.ca',
                'employee_facing_contact' => 'learning@example.gov.bc.ca',
                'contact_name' => 'Test User 1',
                'contact_email' => 'test1@example.com',
                'contact_idir' => 'TEST001',
                'contact_title' => 'Facilitator',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'tok']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Request Submitted', $response['body']);

        $row = $this->db->query(
            "SELECT p.status, pc.person_id, pe.idir
               FROM partners p
               INNER JOIN partner_contacts pc ON pc.partner_id = p.id
               INNER JOIN people pe ON pe.id = pc.person_id
              WHERE p.slug = 'ministry-of-testing'"
        )->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse($row);
        $this->assertSame('requested', $row['status']);
        $this->assertSame(1, (int)$row['person_id']);
        $this->assertSame('TEST001', $row['idir']);
    }

    public function testUnauthenticatedSubmissionCreatesAnExternalPersonShell(): void
    {
        $response = $this->requestPage(
            'learninghub/partners/new-partner-form.php',
            [],
            [
                'csrf_token' => 'tok',
                'name' => 'External Learning Society',
                'description' => 'A partner whose contact has no IDIR.',
                'contact_name' => 'Alex External',
                'contact_email' => 'alex.external@example.org',
                'contact_idir' => '',
                'contact_title' => 'Director',
            ],
            ['REMOTE_USER' => ''],
            ['csrf_token' => 'tok']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Request Submitted', $response['body']);

        $row = $this->db->query(
            "SELECT pe.name, pe.email, pe.is_external, pe.account_type
               FROM partners p
               INNER JOIN partner_contacts pc ON pc.partner_id = p.id
               INNER JOIN people pe ON pe.id = pc.person_id
              WHERE p.slug = 'external-learning-society'"
        )->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse($row);
        $this->assertSame('Alex External', $row['name']);
        $this->assertSame('alex.external@example.org', $row['email']);
        $this->assertSame(1, (int)$row['is_external']);
        $this->assertSame('external', $row['account_type']);
    }

    public function testContactFailureRollsBackThePartnerRequest(): void
    {
        $response = $this->requestPage(
            'learninghub/partners/new-partner-form.php',
            [],
            [
                'csrf_token' => 'tok',
                'name' => 'Rollback Partner',
                'description' => 'This request must not be partially saved.',
                'contact_name' => 'Invalid Contact',
                'contact_email' => 'not-an-email',
                'contact_idir' => '',
                'contact_title' => '',
            ],
            ['REMOTE_USER' => ''],
            ['csrf_token' => 'tok']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('An error occurred while submitting your request', $response['body']);
        $this->assertSame(
            0,
            (int)$this->db->query("SELECT COUNT(*) FROM partners WHERE slug = 'rollback-partner'")->fetchColumn()
        );
    }
}
