<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class DocumentationOwnerServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Required in setUp, not at file scope (email_service is loaded lazily
        // inside notify to avoid the db_connection clobber).
        require_once __DIR__ . '/../../includes/documentation_owner_service.php';

        $this->db->exec("INSERT INTO people (id, idir, name, email) VALUES (800, 'OWNER01', 'Olive Owner', 'olive@gov.bc.ca')");
        $this->db->exec("INSERT INTO people (id, idir, name, email) VALUES (801, 'EDITOR1', 'Ed Editor', 'ed@gov.bc.ca')");
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha) VALUES " .
            "('docs/guides/courses.md', 'courses.md', 'docs/guides', 'Courses', '', 's1')"
        );
    }

    public function testClaimThenGetOwner(): void
    {
        $result = claimDocumentationOwner($this->db, 'docs/guides/courses.md', 'OWNER01');
        $this->assertTrue($result['ok']);
        $owner = getDocumentationOwner($this->db, 'docs/guides/courses.md');
        $this->assertNotNull($owner);
        $this->assertSame('OWNER01', $owner['idir']);
        $this->assertSame('Olive Owner', $owner['name']);
    }

    public function testClaimRefusedWhenOwnedByAnother(): void
    {
        claimDocumentationOwner($this->db, 'docs/guides/courses.md', 'OWNER01');
        $result = claimDocumentationOwner($this->db, 'docs/guides/courses.md', 'EDITOR1');
        $this->assertFalse($result['ok']);
        $this->assertSame('already_owned', $result['error']);
        $this->assertSame('OWNER01', getDocumentationOwner($this->db, 'docs/guides/courses.md')['idir']);
    }

    public function testClaimIsIdempotentForSameOwner(): void
    {
        claimDocumentationOwner($this->db, 'docs/guides/courses.md', 'OWNER01');
        $result = claimDocumentationOwner($this->db, 'docs/guides/courses.md', 'OWNER01');
        $this->assertTrue($result['ok']);
        $count = (int)$this->db->query("SELECT COUNT(*) FROM documentation_page_owners")->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testRelease(): void
    {
        claimDocumentationOwner($this->db, 'docs/guides/courses.md', 'OWNER01');
        releaseDocumentationOwner($this->db, 'docs/guides/courses.md');
        $this->assertNull(getDocumentationOwner($this->db, 'docs/guides/courses.md'));
    }

    public function testClaimAndReleaseAreAudited(): void
    {
        claimDocumentationOwner($this->db, 'docs/guides/courses.md', 'OWNER01');
        releaseDocumentationOwner($this->db, 'docs/guides/courses.md');
        $events = $this->db->query(
            "SELECT event_type FROM audit_log WHERE entity_type = 'documentation_page_owners' ORDER BY id"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(
            ['documentation_page_owners.inserted', 'documentation_page_owners.deleted'],
            $events
        );
    }

    public function testRenameCascades(): void
    {
        claimDocumentationOwner($this->db, 'docs/guides/courses.md', 'OWNER01');
        $moved = renameDocumentationOwner($this->db, 'docs/guides/courses.md', 'docs/guides/catalog.md');
        $this->assertSame(1, $moved);
        $this->assertNull(getDocumentationOwner($this->db, 'docs/guides/courses.md'));
        $this->assertSame('OWNER01', getDocumentationOwner($this->db, 'docs/guides/catalog.md')['idir']);
    }

    public function testNotifyEmailsOwnerOnForeignEdit(): void
    {
        claimDocumentationOwner($this->db, 'docs/guides/courses.md', 'OWNER01');
        $result = notifyDocumentationOwnerOfUpdate($this->db, 'docs/guides/courses.md', 'EDITOR1');
        $this->assertSame(1, $result['notified']);

        $row = $this->db->query(
            "SELECT recipient_email, subject FROM email_queue ORDER BY id DESC LIMIT 1"
        )->fetch(\PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertSame('olive@gov.bc.ca', $row['recipient_email']);
        $this->assertStringContainsString('Courses', $row['subject']);
    }

    public function testNotifySuppressedWhenOwnerEditsOwnPage(): void
    {
        claimDocumentationOwner($this->db, 'docs/guides/courses.md', 'OWNER01');
        $result = notifyDocumentationOwnerOfUpdate($this->db, 'docs/guides/courses.md', 'OWNER01');
        $this->assertSame(0, $result['notified']);
        $this->assertSame('self_edit', $result['reason']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM email_queue')->fetchColumn());
    }

    public function testNotifyNoOpWhenUnowned(): void
    {
        $result = notifyDocumentationOwnerOfUpdate($this->db, 'docs/guides/courses.md', 'EDITOR1');
        $this->assertSame(0, $result['notified']);
        $this->assertSame('no_owner', $result['reason']);
    }

    public function testListOwnedByIsScopedAndAlphabetical(): void
    {
        $this->db->exec(
            "INSERT INTO github_docs (path, name, directory, title, content, sha) VALUES " .
            "('docs/guides/venues.md', 'venues.md', 'docs/guides', 'Venues', '', 's2')"
        );
        claimDocumentationOwner($this->db, 'docs/guides/venues.md', 'OWNER01');
        claimDocumentationOwner($this->db, 'docs/guides/courses.md', 'OWNER01');

        $owned = listDocumentationOwnedBy($this->db, 'OWNER01');
        $this->assertSame(['Courses', 'Venues'], array_column($owned, 'title'));
        $this->assertTrue($owned[0]['exists']);
        // Another user owns nothing.
        $this->assertCount(0, listDocumentationOwnedBy($this->db, 'EDITOR1'));
    }

    public function testListOwnedByFlagsStalePage(): void
    {
        claimDocumentationOwner($this->db, 'docs/guides/courses.md', 'OWNER01');
        $this->db->exec("DELETE FROM github_docs WHERE path = 'docs/guides/courses.md'");
        $owned = listDocumentationOwnedBy($this->db, 'OWNER01');
        $this->assertCount(1, $owned);
        $this->assertFalse($owned[0]['exists']);
        $this->assertNotSame('', $owned[0]['title']);
    }

    public function testAssignSetsOwnerOnUnownedPage(): void
    {
        $result = assignDocumentationOwner($this->db, 'docs/guides/courses.md', 800);
        $this->assertTrue($result['ok']);
        $this->assertSame('OWNER01', getDocumentationOwner($this->db, 'docs/guides/courses.md')['idir']);
    }

    public function testAssignReassignsAndAuditsBoth(): void
    {
        claimDocumentationOwner($this->db, 'docs/guides/courses.md', 'OWNER01');
        $result = assignDocumentationOwner($this->db, 'docs/guides/courses.md', 801);
        $this->assertTrue($result['ok']);
        $this->assertSame('EDITOR1', getDocumentationOwner($this->db, 'docs/guides/courses.md')['idir']);
        // A reassignment is a release of the old owner + a claim by the new one.
        $events = $this->db->query(
            "SELECT event_type FROM audit_log WHERE entity_type = 'documentation_page_owners' ORDER BY id"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertSame(
            [
                'documentation_page_owners.inserted', // original claim
                'documentation_page_owners.deleted',  // release on reassign
                'documentation_page_owners.inserted', // new owner
            ],
            $events
        );
    }

    public function testAssignToSamePersonIsNoOp(): void
    {
        claimDocumentationOwner($this->db, 'docs/guides/courses.md', 'OWNER01');
        $result = assignDocumentationOwner($this->db, 'docs/guides/courses.md', 800);
        $this->assertTrue($result['ok']);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM documentation_page_owners")->fetchColumn());
    }

    public function testAssignRejectsUnknownPerson(): void
    {
        $result = assignDocumentationOwner($this->db, 'docs/guides/courses.md', 99999);
        $this->assertFalse($result['ok']);
        $this->assertSame('unknown_user', $result['error']);
    }
}
