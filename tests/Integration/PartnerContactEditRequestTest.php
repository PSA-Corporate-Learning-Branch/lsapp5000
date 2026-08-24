<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

/**
 * Drives partners/index.php end-to-end for issue #68: editing an existing
 * partner contact in place, and retiring / restoring one.
 */
class PartnerContactEditRequestTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // The partner admin actions require a super user (role_level 2).
        $this->db->exec("UPDATE people SET role_level = 2, Super = '1' WHERE IDIR = 'TEST001'");
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (60, 'Edit Partner', 'edit-partner', 'active')");
        $this->db->exec(
            "INSERT INTO partner_contacts (partner_id, person_id, role, added_at)
             VALUES (60, 2, '', datetime('now','localtime'))"
        );
    }

    private function contactId(): int
    {
        return (int)$this->db->query("SELECT id FROM partner_contacts WHERE partner_id = 60 LIMIT 1")->fetchColumn();
    }

    private function post(array $post): array
    {
        return $this->requestPage(
            'partners/index.php',
            [],
            array_merge(['csrf_token' => 'tok'], $post),
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'tok']
        );
    }

    public function testEditFormRendersInlineFieldsAndRoleSelect(): void
    {
        $response = $this->requestPage('partners/index.php', ['edit' => 60], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertPageRenders($response);
        $html = $response['body'];

        $this->assertStringContainsString('value="update_contact"', $html, 'Inline Save button must be present');
        $this->assertStringContainsString('value="retire_contact"', $html, 'Retire button must be present');
        $this->assertStringContainsString('CLP Admin', $html, 'Role dropdown option must be present');
        $this->assertStringContainsString('CLP Committee member', $html, 'Role dropdown option must be present');
        // The name shown is the DIRECTORY's, not a copy held on partner_contacts:
        // the fixture links this contact to people id 2 (Test User 2). Editing a
        // person's name belongs on person_edit.php now (#453 phase 3b).
        $this->assertStringContainsString('Test User 2', $html, 'The linked person\'s name must be shown');
        $this->assertStringNotContainsString('>Filters<', $html, 'The list filter sidebar must not appear in the single-partner edit view');
    }

    public function testListViewKeepsFilterSidebar(): void
    {
        $response = $this->requestPage('partners/index.php', [], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('>Filters<', $response['body'], 'The list view keeps the filter sidebar');
    }

    public function testListSearchMatchesAContactsFullPreferredName(): void
    {
        $this->db->exec(
            "UPDATE people SET preferred_name = 'Taylor', last_name = 'Tester' WHERE id = 2"
        );

        $response = $this->requestPage(
            'partners/index.php',
            ['search' => 'Taylor Tester'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001']
        );

        $this->assertPageRenders($response);
        $this->assertStringContainsString('Edit Partner', $response['body']);
    }

    public function testUpdateContactPersists(): void
    {
        $cid = $this->contactId();
        $this->post([
            'action' => 'update_contact',
            'partner_id' => '60',
            'contact_id' => (string)$cid,
            'contact_name' => 'Updated Name',
            'contact_email' => 'updated@example.com',
            'contact_title' => 'Manager',
            'contact_role' => 'CLP Admin',
            'contact_idir' => 'TEST003',
        ]);

        // Saving a contact edits the RELATIONSHIP only (#453 phase 3b). Name,
        // email, title and IDIR are the person's and are edited on
        // person_edit.php — posting them here must not rewrite the directory,
        // and must not re-point the contact at somebody else.
        $row = $this->db->query("SELECT * FROM partner_contacts WHERE id = $cid")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('CLP Admin', $row['role'], 'the role is what this form changes');
        $this->assertSame(2, (int)$row['person_id'], 'the contact must still point at the same person');

        $person = $this->db->query("SELECT name, email FROM people WHERE id = 2")->fetch(PDO::FETCH_ASSOC);
        $this->assertNotSame('Updated Name', $person['name'], 'the directory record must be untouched');
        $this->assertNotSame('updated@example.com', $person['email']);
    }

    public function testUpdateContactDropsNonCanonicalRole(): void
    {
        $cid = $this->contactId();
        $this->post([
            'action' => 'update_contact',
            'partner_id' => '60',
            'contact_id' => (string)$cid,
            'contact_name' => 'Original Name',
            'contact_role' => 'Some Made Up Role',
        ]);
        $this->assertSame('', $this->db->query("SELECT role FROM partner_contacts WHERE id = $cid")->fetchColumn());
    }

    public function testRetireHidesContactThenRestoreBringsItBack(): void
    {
        $cid = $this->contactId();

        $this->post(['action' => 'retire_contact', 'partner_id' => '60', 'contact_id' => (string)$cid]);
        $this->assertNotNull(
            $this->db->query("SELECT retired_at FROM partner_contacts WHERE id = $cid")->fetchColumn(),
            'Retire must set retired_at'
        );
        // A retired contact must drop out of the active-listing query used across the app.
        $activeCount = (int)$this->db->query(
            "SELECT COUNT(*) FROM partner_contacts WHERE partner_id = 60 AND retired_at IS NULL"
        )->fetchColumn();
        $this->assertSame(0, $activeCount, 'Retired contact must not appear in active listings');

        $this->post(['action' => 'restore_contact', 'partner_id' => '60', 'contact_id' => (string)$cid]);
        $this->assertNull(
            $this->db->query("SELECT retired_at FROM partner_contacts WHERE id = $cid")->fetchColumn(),
            'Restore must clear retired_at'
        );
    }

    public function testRestoreConflictShowsAWarningInsteadOfThrowing(): void
    {
        $retiredId = $this->contactId();
        $this->post([
            'action' => 'retire_contact',
            'partner_id' => '60',
            'contact_id' => (string)$retiredId,
        ]);
        $this->db->exec(
            "INSERT INTO partner_contacts (partner_id, person_id, role, added_at)
             VALUES (60, 2, 'CLP Admin', datetime('now','localtime'))"
        );

        $response = $this->post([
            'action' => 'restore_contact',
            'partner_id' => '60',
            'contact_id' => (string)$retiredId,
        ]);

        $this->assertPageRenders($response);
        $this->assertStringContainsString(
            'already has an active contact record',
            $response['body']
        );
        $this->assertNotNull(
            $this->db->query("SELECT retired_at FROM partner_contacts WHERE id = $retiredId")->fetchColumn()
        );
    }

    public function testInvalidCsrfBlocksContactUpdate(): void
    {
        $cid = $this->contactId();
        $response = $this->requestPage(
            'partners/index.php',
            [],
            [
                'csrf_token' => 'wrong',
                'action' => 'update_contact',
                'partner_id' => '60',
                'contact_id' => (string)$cid,
                'contact_name' => 'Should Not Persist',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'tok']
        );

        $this->assertSame(403, $response['status']);
        $this->assertSame(
            '',
            $this->db->query("SELECT role FROM partner_contacts WHERE id = $cid")->fetchColumn(),
            'a rejected update must change nothing'
        );
    }
}
