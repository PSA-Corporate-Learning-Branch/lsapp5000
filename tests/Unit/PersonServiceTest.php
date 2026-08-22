<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/person_service.php';

class PersonServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    private function fetchPerson(int $id): ?array
    {
        $stmt = $this->db->prepare("SELECT id, IDIR, Name FROM people WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function testRenameUpdatesPeopleIdir(): void
    {
        $result = renamePersonIdir($this->db, 1, 'TEST001A', 'TEST002');
        $this->assertSame('success', $result['type']);
        $this->assertSame('TEST001', $result['old_idir']);
        $this->assertSame('TEST001A', $result['new_idir']);

        $person = $this->fetchPerson(1);
        $this->assertSame('TEST001A', $person['idir']);
    }

    public function testRenameDoesNotTouchPersonFks(): void
    {
        $this->db->exec("UPDATE courses SET requested_by_person_id = 1, modified_by_person_id = 1 WHERE course_id = 'COURSE001'");
        $this->db->exec("UPDATE classes SET requested_by_person_id = 1, modified_by_person_id = 1, assigned_person_id = 1 WHERE class_id = 'CLASS001'");

        $result = renamePersonIdir($this->db, 1, 'TEST001A', 'TEST002');
        $this->assertSame('success', $result['type']);

        $course = $this->db->query("SELECT requested_by_person_id, modified_by_person_id FROM courses WHERE course_id = 'COURSE001'")->fetch();
        $this->assertSame(1, (int)$course['requested_by_person_id'], 'FK by people.id is rename-immune by design');
        $this->assertSame(1, (int)$course['modified_by_person_id'], 'FK by people.id is rename-immune by design');

        $class = $this->db->query("SELECT requested_by_person_id, modified_by_person_id, assigned_person_id FROM classes WHERE class_id = 'CLASS001'")->fetch();
        $this->assertSame(1, (int)$class['requested_by_person_id']);
        $this->assertSame(1, (int)$class['modified_by_person_id']);
        $this->assertSame(1, (int)$class['assigned_person_id']);
    }

    /**
     * This used to assert that a rename CASCADED into partner_contacts.idir, and
     * that an unlinked contact kept the stale value. Since #453 phase 3b the
     * edge holds no idir at all — it joins through person_id — so a rename is
     * simply invisible to it, and there is no second copy left to go stale.
     */
    public function testRenameIsInvisibleToPartnerContacts(): void
    {
        $this->db->exec("INSERT INTO partners (id, name) VALUES (1, 'Test Partner')");
        $this->db->exec(
            "INSERT INTO partner_contacts (partner_id, person_id, role, added_at)
             VALUES (1, 1, 'CLP Admin', '2026-01-01 00:00:00')"
        );

        $result = renamePersonIdir($this->db, 1, 'TEST001A', 'TEST002');
        $this->assertSame('success', $result['type'], $result['message']);

        require_once __DIR__ . '/../../includes/partner_service.php';
        $contacts = partnerContactsForDisplay($this->db, 1);

        $this->assertCount(1, $contacts, 'the contact still resolves after the rename');
        $this->assertSame('TEST001A', $contacts[0]['idir'], 'and follows the new IDIR automatically');
    }

    public function testRenameDoesNotRewriteAuditLogActor(): void
    {
        $this->db->exec("INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor) VALUES ('change', 'people', 'TEST001', 'update', 'TEST001')");

        renamePersonIdir($this->db, 1, 'TEST001A', 'TEST002');

        $count = $this->db->query("SELECT COUNT(*) FROM audit_log WHERE actor = 'TEST001'")->fetchColumn();
        $this->assertGreaterThan(0, (int)$count, 'Historical audit_log.actor rows must remain unchanged');
    }

    public function testRenameWritesExplicitAuditEvent(): void
    {
        renamePersonIdir($this->db, 1, 'TEST001A', 'TEST002');

        $row = $this->db->query("SELECT actor, entity_id, context_json FROM audit_log WHERE action = 'rename_idir' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertNotFalse($row, 'rename_idir audit row must be written');
        $this->assertSame('TEST002', $row['actor']);
        $this->assertSame('1', (string)$row['entity_id']);
        $context = json_decode($row['context_json'], true);
        $this->assertSame('TEST001', $context['old']);
        $this->assertSame('TEST001A', $context['new']);
    }

    public function testRenameRejectsDuplicateIdirCaseInsensitive(): void
    {
        $result = renamePersonIdir($this->db, 1, 'test002', 'TEST002');
        $this->assertSame('danger', $result['type']);

        $person = $this->fetchPerson(1);
        $this->assertSame('TEST001', $person['idir'], 'IDIR must not change on validation failure');
    }

    public function testRenameRejectsEmptyIdir(): void
    {
        $result = renamePersonIdir($this->db, 1, '', 'TEST002');
        $this->assertSame('danger', $result['type']);
        $this->assertSame('TEST001', $this->fetchPerson(1)['idir']);
    }

    public function testRenameRejectsInvalidFormat(): void
    {
        $result = renamePersonIdir($this->db, 1, 'has spaces', 'TEST002');
        $this->assertSame('danger', $result['type']);
        $this->assertSame('TEST001', $this->fetchPerson(1)['idir']);
    }

    public function testRenameRejectsNoOpSameIdir(): void
    {
        $result = renamePersonIdir($this->db, 1, 'TEST001', 'TEST002');
        $this->assertSame('danger', $result['type']);
    }

    public function testRenameRejectsUnknownPerson(): void
    {
        $result = renamePersonIdir($this->db, 9999, 'NEWIDIR', 'TEST002');
        $this->assertSame('danger', $result['type']);
    }

    public function testRenameLeavesTheIdirUnchangedOnFailure(): void
    {
        $this->db->exec("INSERT INTO partners (id, name) VALUES (1, 'Test Partner')");
        $this->db->exec(
            "INSERT INTO partner_contacts (partner_id, person_id, role, added_at)
             VALUES (1, 1, 'CLP Admin', '2026-01-01 00:00:00')"
        );

        $result = renamePersonIdir($this->db, 1, 'test002', 'TEST002');
        $this->assertSame('danger', $result['type']);

        $idir = $this->db->query("SELECT idir FROM people WHERE id = 1")->fetchColumn();
        $this->assertSame('TEST001', $idir, 'a rejected rename must not touch the person');
    }

    // ----- createPerson (#281: admin Add Person) -------------------------

    /**
     * A demographic-directory record shaped like the real API response, with
     * the keys buildOnboardingProfile()/extract*() actually consume.
     *
     * @return array<string, string>
     */
    private function directoryRecord(): array
    {
        return [
            'first_name' => 'Nadia',
            'last_name' => 'Fontaine',
            'email' => 'nadia.fontaine@gov.bc.ca',
            'position_title' => 'Program Assistant',
            'phone' => '250-555-0100',
            'Organization' => 'Public Service Agency',
            'level1_program' => 'BC Public Service Agency',
            'level2_division' => 'Corporate Learning',
            'level3_branch' => 'Corp Learning - Ops & Tech',
            'GUID' => 'ABC123GUID',
        ];
    }

    private function fetchPersonByIdir(string $idir): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM people WHERE idir = ? COLLATE NOCASE");
        $stmt->execute([$idir]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function testCreatePersonInternalWithDirectoryHit(): void
    {
        $result = createPerson(
            $this->db,
            ['mode' => 'internal', 'idir' => 'NFONTAIN'],
            'TEST002',
            fn (string $idir): ?array => $this->directoryRecord()
        );

        $this->assertSame('success', $result['type'], $result['message'] ?? '');
        $this->assertSame('NFONTAIN', $result['idir']);

        $person = $this->fetchPersonByIdir('NFONTAIN');
        $this->assertNotNull($person);
        $this->assertSame('Nadia Fontaine', $person['name']);
        $this->assertSame('nadia.fontaine@gov.bc.ca', $person['email']);
        $this->assertSame('Program Assistant', $person['title']);
        $this->assertSame('Operations', $person['role'], 'branch resolves to a team via resolveTeamFromBranch');
        $this->assertSame('Corp Learning - Ops & Tech', $person['level3_branch']);
        $this->assertSame('ABC123GUID', $person['guid']);
        $this->assertSame('Active', $person['status']);
        $this->assertNotEmpty($person['last_audited_at'], 'directory-backed rows count as audited');

        // Welcome email queued to the new person (account.created, submitter type).
        $queued = $this->db->query("SELECT COUNT(*) FROM email_queue WHERE recipient_email = 'nadia.fontaine@gov.bc.ca'")->fetchColumn();
        $this->assertGreaterThan(0, (int)$queued);
    }

    public function testCreatePersonFormValuesWinOverDirectory(): void
    {
        // The lookup pre-filled the form and the admin then edited name/title —
        // the form is the state; the directory only fills structural columns.
        $result = createPerson(
            $this->db,
            ['mode' => 'internal', 'idir' => 'NFONTAIN', 'name' => 'Nadia F.', 'title' => 'Acting Coordinator'],
            'TEST002',
            fn (string $idir): ?array => $this->directoryRecord()
        );

        $this->assertSame('success', $result['type']);
        $person = $this->fetchPersonByIdir('NFONTAIN');
        $this->assertSame('Nadia F.', $person['name']);
        $this->assertSame('Acting Coordinator', $person['title']);
        $this->assertSame('ABC123GUID', $person['guid'], 'structural fields still come from the directory');
    }

    public function testCreatePersonInternalDirectoryMissAllowsManualCompletion(): void
    {
        $result = createPerson(
            $this->db,
            ['mode' => 'internal', 'idir' => 'NEWHIRE1', 'name' => 'Brand New Hire', 'email' => 'new.hire@gov.bc.ca'],
            'TEST002',
            fn (string $idir): ?array => null
        );

        $this->assertSame('success', $result['type']);
        $person = $this->fetchPersonByIdir('NEWHIRE1');
        $this->assertSame('Brand New Hire', $person['name']);
        $this->assertNull($person['last_audited_at'], 'unverified rows stay unaudited so the nightly people-audit reconciles them');
        $this->assertTrue($person['guid'] === null || $person['guid'] === '', 'no directory record, no guid');
    }

    public function testCreatePersonInternalDirectoryMissWithoutNameFails(): void
    {
        $result = createPerson(
            $this->db,
            ['mode' => 'internal', 'idir' => 'NEWHIRE2'],
            'TEST002',
            fn (string $idir): ?array => null
        );

        $this->assertSame('danger', $result['type']);
        $this->assertNull($this->fetchPersonByIdir('NEWHIRE2'));
    }

    public function testCreatePersonDuplicateIdirReturnsExistingCaseInsensitively(): void
    {
        $before = (int)$this->db->query("SELECT COUNT(*) FROM people")->fetchColumn();

        $result = createPerson(
            $this->db,
            ['mode' => 'internal', 'idir' => 'test001'],
            'TEST002',
            fn (string $idir): ?array => null
        );

        $this->assertSame('warning', $result['type']);
        $this->assertTrue($result['existing'] ?? false);
        $this->assertSame(1, $result['person_id']);
        $this->assertSame($before, (int)$this->db->query("SELECT COUNT(*) FROM people")->fetchColumn(), 'no duplicate row created');
    }

    public function testCreatePersonRejectsInvalidIdir(): void
    {
        $result = createPerson(
            $this->db,
            ['mode' => 'internal', 'idir' => 'bad idir!'],
            'TEST002',
            fn (string $idir): ?array => null
        );

        $this->assertSame('danger', $result['type']);
    }

    public function testCreatePersonExternal(): void
    {
        $result = createPerson(
            $this->db,
            ['mode' => 'external', 'name' => 'Outside Facilitator', 'email' => 'facilitator@example.org'],
            'TEST002'
        );

        $this->assertSame('success', $result['type']);
        $person = $this->fetchPersonByIdir((string)$result['idir']);
        $this->assertSame(1, (int)$person['is_external']);
        $this->assertStringStartsWith('ext-', (string)$person['idir']);

        // Externals never get the account.created welcome (no IDIR login story).
        $queued = $this->db->query("SELECT COUNT(*) FROM email_queue WHERE recipient_email = 'facilitator@example.org'")->fetchColumn();
        $this->assertSame(0, (int)$queued);
    }

    public function testCreatePersonExternalReusesExistingEmail(): void
    {
        $this->db->exec("INSERT INTO people (idir, name, email, status, is_external) VALUES ('ext-abc', 'Existing Ext', 'shared@example.org', 'Active', 1)");
        $before = (int)$this->db->query("SELECT COUNT(*) FROM people")->fetchColumn();

        $result = createPerson(
            $this->db,
            ['mode' => 'external', 'name' => 'Existing Ext', 'email' => 'shared@example.org'],
            'TEST002'
        );

        $this->assertTrue($result['existing'] ?? false);
        $this->assertSame($before, (int)$this->db->query("SELECT COUNT(*) FROM people")->fetchColumn());
    }

    public function testCreatePersonExternalRequiresValidEmail(): void
    {
        $result = createPerson(
            $this->db,
            ['mode' => 'external', 'name' => 'No Email', 'email' => 'not-an-email'],
            'TEST002'
        );

        $this->assertSame('danger', $result['type']);
    }
}
