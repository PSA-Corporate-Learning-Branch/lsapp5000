<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Issue #458: a partner administrator's profile was indistinguishable from a
 * colleague's, and the people list showed a bare "Partner" flag that named no
 * organization. Both surfaces must say who the person is and which org they
 * administer.
 *
 * Rendered rather than unit-tested because the defect was that correct data
 * never reached the page — asserting on the resolver alone would not have caught
 * it.
 */
class ClpaVisibilityTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        $this->db->exec(
            "INSERT INTO people (idir, id, name, email, status, role_level, account_type)
             VALUES ('clpavis', 701, 'Pat Partner', 'pat.partner@gov.bc.ca', 'Active', 0, 'partner')"
        );
        $this->db->exec(
            "INSERT INTO partners (id, name, slug, status)
             VALUES (951, 'Ministry of Widgets', 'ministry-of-widgets', 'active')"
        );
        $this->db->exec(
            "INSERT INTO partner_contacts (partner_id, person_id, name, role, added_at)
             VALUES (951, 701, 'Pat Partner', 'CLP Admin', '2026-01-01 00:00:00')"
        );
    }

    public function testProfileNamesTheOrganizationTheyAdminister(): void
    {
        $response = $this->requestPage('person.php', ['id' => 'clpavis'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertPageRenders($response);
        $body = (string)$response['body'];
        $this->assertStringContainsString('Ministry of Widgets', $body, 'the profile must name the partner org');
        $this->assertStringContainsString('partner_view.php?id=951', $body, 'and link to it');
    }

    public function testProfileSaysTheyAreNotBranchStaff(): void
    {
        $response = $this->requestPage('person.php', ['id' => 'clpavis'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertStringContainsString(
            'Not a Corporate Learning Branch employee',
            (string)$response['body'],
            'the profile must say the person is external'
        );
    }

    /**
     * The affiliation block is driven by partner_contacts, so a staff member with
     * no contact row must not sprout one — otherwise every profile would carry an
     * empty "Partner" row.
     */
    public function testOrdinaryStaffProfileIsUnchanged(): void
    {
        $response = $this->requestPage('person.php', ['id' => 'TEST001'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertPageRenders($response);
        $this->assertStringNotContainsString('Not a Corporate Learning Branch employee', (string)$response['body']);
        $this->assertStringNotContainsString('Ministry of Widgets', (string)$response['body']);
    }

    public function testPeopleListNamesTheOrganizationNotJustAFlag(): void
    {
        $response = $this->requestPage('people.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertPageRenders($response);
        $body = (string)$response['body'];
        $this->assertStringContainsString('CLPA', $body, 'the account kind must be labelled');
        $this->assertStringContainsString('Ministry of Widgets', $body, 'and the org named, not just flagged');
    }

    /**
     * A committee member is not an administrator. The label must follow the
     * stored role rather than assuming everyone with a contact row is an admin.
     */
    public function testCommitteeMemberIsNotLabelledAnAdministrator(): void
    {
        $this->db->exec("UPDATE partner_contacts SET role = 'CLP Committee member' WHERE person_id = 701");

        $response = $this->requestPage('person.php', ['id' => 'clpavis'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $body = (string)$response['body'];
        $this->assertStringContainsString('CLP Committee member', $body);
        $this->assertStringNotContainsString('CLP Admin', $body);
    }

    /**
     * Retiring the contact row must not turn the profile back into a staff-looking
     * one. account_type is the durable fact; the affiliation list is not.
     */
    public function testPartnerAccountStillReadsAsExternalAfterItsContactIsRetired(): void
    {
        $this->db->exec("UPDATE partner_contacts SET retired_at = '2026-03-01 00:00:00' WHERE person_id = 701");

        $response = $this->requestPage('person.php', ['id' => 'clpavis'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $this->assertPageRenders($response);
        $this->assertStringContainsString(
            'Not a Corporate Learning Branch employee',
            (string)$response['body'],
            'a partner account with no active affiliation must still read as external'
        );
    }

    /**
     * Two thirds of the real role values are blank or 'Unknown'. Those must not
     * reach the page — the org name carries the meaning on its own.
     */
    public function testLegacyRoleNoiseIsNotRendered(): void
    {
        $this->db->exec("UPDATE partner_contacts SET role = 'Unknown' WHERE person_id = 701");

        $response = $this->requestPage('person.php', ['id' => 'clpavis'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);

        $body = (string)$response['body'];
        $this->assertStringContainsString('Ministry of Widgets', $body, 'the org still shows');
        $this->assertStringNotContainsString('>Unknown<', $body, 'but the junk role does not');
    }
}
