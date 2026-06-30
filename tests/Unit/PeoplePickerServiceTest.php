<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/validation.php';
require_once __DIR__ . '/../../includes/people_picker_service.php';

/**
 * Issue #108: the shared people-assignment service. Resolves a submitted token
 * (people.id or legacy idir) to an id, searches assignable people with scope
 * filters, and creates shell rows for external assignees.
 */
class PeoplePickerServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    // ── resolvePersonId ────────────────────────────────────────────────────

    public function testResolvePersonIdAcceptsNumericId(): void
    {
        $this->assertSame(1, resolvePersonId($this->db, '1'));
    }

    public function testResolvePersonIdAcceptsIdirCaseInsensitively(): void
    {
        $this->assertSame(1, resolvePersonId($this->db, 'test001'));
        $this->assertSame(1, resolvePersonId($this->db, 'TEST001'));
    }

    public function testResolvePersonIdReturnsNullForUnknownId(): void
    {
        $this->assertNull(resolvePersonId($this->db, '99999'));
    }

    public function testResolvePersonIdReturnsNullForUnknownIdir(): void
    {
        $this->assertNull(resolvePersonId($this->db, 'nobody'));
    }

    public function testResolvePersonIdReturnsNullForEmpty(): void
    {
        $this->assertNull(resolvePersonId($this->db, '   '));
    }

    public function testResolvePersonIdWithBackslashIdirUsesIdirPath(): void
    {
        // A non-numeric idir that contains digits must resolve via the idir path,
        // never be misread as a people.id.
        $this->db->exec("INSERT INTO people (idir, name, status) VALUES ('IDIR\\123', 'Backslash Person', 'Active')");
        $expected = (int)$this->db->query("SELECT id FROM people WHERE idir = 'IDIR\\123'")->fetchColumn();
        $this->assertSame($expected, resolvePersonId($this->db, 'IDIR\\123'));
    }

    // ── searchAssignablePeople ─────────────────────────────────────────────

    public function testSearchActiveExcludesInactiveAndExternal(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, status) VALUES ('inact', 'Inactive Person', 'Inactive')");
        $this->db->exec("INSERT INTO people (idir, name, status, is_external) VALUES ('extp', 'External Person', 'Active', 1)");

        $rows = searchAssignablePeople($this->db, 'Person', 'active');
        $idirs = array_column($rows, 'idir');
        $this->assertNotContains('inact', $idirs);
        $this->assertNotContains('extp', $idirs);
    }

    public function testSearchAllIncludesInactiveButNotExternal(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, status) VALUES ('inact', 'Inactive Person', 'Inactive')");
        $this->db->exec("INSERT INTO people (idir, name, status, is_external) VALUES ('extp', 'External Person', 'Active', 1)");

        $rows = searchAssignablePeople($this->db, 'Person', 'all');
        $idirs = array_column($rows, 'idir');
        $this->assertContains('inact', $idirs);
        $this->assertNotContains('extp', $idirs);
    }

    public function testSearchIncludeExternalRanksInternalFirst(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, status, is_external) VALUES ('extz', 'AAA External', 'Active', 1)");

        $rows = searchAssignablePeople($this->db, '', 'active', true, 50);
        $this->assertNotEmpty($rows);
        // is_external rows must sort after internal rows regardless of name.
        $externalSeen = false;
        foreach ($rows as $r) {
            if ((int)$r['is_external'] === 1) {
                $externalSeen = true;
            } elseif ($externalSeen) {
                $this->fail('An internal person appeared after an external one — ranking is wrong.');
            }
        }
        $this->assertTrue($externalSeen, 'external row should be present when includeExternal=true');
    }

    public function testSearchMatchesNameIdirAndEmail(): void
    {
        $this->assertNotEmpty(searchAssignablePeople($this->db, 'Test User 2', 'active'));
        $this->assertNotEmpty(searchAssignablePeople($this->db, 'TEST002', 'active'));
        $this->assertNotEmpty(searchAssignablePeople($this->db, 'test3@example.com', 'active'));
    }

    public function testSearchRespectsLimit(): void
    {
        $rows = searchAssignablePeople($this->db, '', 'active', false, 2);
        $this->assertLessThanOrEqual(2, count($rows));
    }

    public function testSearchScopeBranchFiltersByLevel3Branch(): void
    {
        $this->db->exec("UPDATE people SET level3_branch = 'Corp Learning - Ops & Tech' WHERE idir = 'TEST003'");
        $rows = searchAssignablePeople($this->db, '', 'branch:Corp Learning - Ops & Tech', false, 50);
        $idirs = array_column($rows, 'idir');
        $this->assertContains('TEST003', $idirs);
        $this->assertNotContains('TEST001', $idirs);
    }

    public function testSearchRowShape(): void
    {
        $rows = searchAssignablePeople($this->db, 'TEST001', 'active');
        $this->assertNotEmpty($rows);
        $row = $rows[0];
        foreach (['id', 'idir', 'name', 'title', 'is_external'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }
        $this->assertSame('Test User 1', $row['name']);
    }

    // ── findOrCreateExternalPerson ─────────────────────────────────────────

    public function testCreateExternalCreatesShellRow(): void
    {
        $id = findOrCreateExternalPerson($this->db, 'Jane External', 'jane@partner.org', 'TEST002');
        $row = $this->db->query("SELECT idir, name, email, status, is_external FROM people WHERE id = $id")->fetch();
        $this->assertSame(1, (int)$row['is_external']);
        $this->assertSame('Active', $row['status']);
        $this->assertSame('Jane External', $row['name']);
        $this->assertSame('jane@partner.org', $row['email']);
        $this->assertStringStartsWith('ext-', $row['idir']);
    }

    public function testCreateExternalIsIdempotentByEmail(): void
    {
        $first = findOrCreateExternalPerson($this->db, 'Jane External', 'jane@partner.org', 'TEST002');
        $second = findOrCreateExternalPerson($this->db, 'Jane Different Name', 'JANE@partner.org', 'TEST002');
        $this->assertSame($first, $second, 'same email (case-insensitive) must return the same shell row');
        $count = (int)$this->db->query("SELECT COUNT(*) FROM people WHERE is_external = 1")->fetchColumn();
        $this->assertSame(1, $count);
    }

    public function testReusesExistingInternalPersonByEmailInsteadOfDuplicating(): void
    {
        // An existing directory person (is_external = 0) — here Inactive, so they
        // are NOT offered in the active-scope picker. Typing their email into the
        // external box must reuse their row, not mint a duplicate shell: people.email
        // has no UNIQUE backstop, so a second row would silently fragment their
        // identity across every person_id assignment. (#108 review finding.)
        $this->db->exec("INSERT INTO people (idir, name, email, status) VALUES ('quietstaff', 'Quiet Staff', 'quiet.staff@gov.bc.ca', 'Inactive')");
        $internalId = (int)$this->db->query("SELECT id FROM people WHERE idir = 'quietstaff'")->fetchColumn();

        // Mixed case on the typed email also locks the COLLATE NOCASE match.
        $resultId = findOrCreateExternalPerson($this->db, 'Quiet Staff Typed', 'Quiet.Staff@GOV.bc.ca', 'TEST002');

        $this->assertSame($internalId, $resultId, 'must reuse the existing internal person, not duplicate');
        $emailCount = (int)$this->db->query("SELECT COUNT(*) FROM people WHERE email = 'quiet.staff@gov.bc.ca' COLLATE NOCASE")->fetchColumn();
        $this->assertSame(1, $emailCount, 'no duplicate row for the same email');
        $extCount = (int)$this->db->query("SELECT COUNT(*) FROM people WHERE is_external = 1")->fetchColumn();
        $this->assertSame(0, $extCount, 'must not mint an external shell for an existing directory person');

        // The reused row must be left untouched (not renamed, not flipped external).
        $reused = $this->db->query("SELECT name, is_external FROM people WHERE id = $internalId")->fetch();
        $this->assertSame('Quiet Staff', $reused['name'], 'existing person name preserved');
        $this->assertSame(0, (int)$reused['is_external']);
    }

    public function testCreateExternalDisambiguatesIdirCollision(): void
    {
        // Pre-occupy the deterministic idir that would be generated for this email.
        $collision = 'ext-' . substr(sha1(strtolower('clash@partner.org')), 0, 10);
        $this->db->exec("INSERT INTO people (idir, name, status) VALUES ('$collision', 'Squatter', 'Active')");

        $id = findOrCreateExternalPerson($this->db, 'Clash Person', 'clash@partner.org', 'TEST002');
        $idir = $this->db->query("SELECT idir FROM people WHERE id = $id")->fetchColumn();
        $this->assertNotSame($collision, $idir, 'must not reuse an occupied idir');
        $this->assertStringStartsWith($collision . '-', $idir);
    }

    public function testCreateExternalRejectsEmptyName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        findOrCreateExternalPerson($this->db, '   ', 'someone@partner.org', 'TEST002');
    }

    public function testCreateExternalRejectsInvalidEmail(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        findOrCreateExternalPerson($this->db, 'No Email', 'not-an-email', 'TEST002');
    }
}
