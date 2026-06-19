<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../tools/course_link_migration.php';

class CourseNotesAndLinksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    // ── courses_notes ───────────────────────────────────────────────────

    public function testCoursesNotesTableExists(): void
    {
        $tables = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='courses_notes'")->fetchColumn();
        $this->assertEquals('courses_notes', $tables);
    }

    public function testInsertAndRetrieveNote(): void
    {
        $this->db->exec("INSERT INTO courses_notes (course_id, note, created_by_id) VALUES ('COURSE001', 'Test note content', 1)");

        $stmt = $this->db->prepare("SELECT * FROM courses_notes WHERE course_id = ?");
        $stmt->execute(['COURSE001']);
        $note = $stmt->fetch();

        $this->assertEquals('Test note content', $note['note']);
        $this->assertEquals(1, (int)$note['created_by_id']);
        $this->assertNotEmpty($note['created_at']);
    }

    public function testUpdateNote(): void
    {
        $this->db->exec("INSERT INTO courses_notes (course_id, note, created_by_id) VALUES ('COURSE001', 'Original', 1)");
        $id = $this->db->lastInsertId();

        $this->db->prepare("UPDATE courses_notes SET note = ?, updated_at = datetime('now') WHERE id = ?")->execute(['Updated', $id]);

        $stmt = $this->db->prepare("SELECT note, updated_at FROM courses_notes WHERE id = ?");
        $stmt->execute([$id]);
        $note = $stmt->fetch();

        $this->assertEquals('Updated', $note['note']);
        $this->assertNotNull($note['updated_at']);
    }

    public function testDeleteNote(): void
    {
        $this->db->exec("INSERT INTO courses_notes (course_id, note, created_by_id) VALUES ('COURSE001', 'To delete', 1)");
        $id = $this->db->lastInsertId();

        $this->db->prepare("DELETE FROM courses_notes WHERE id = ?")->execute([$id]);

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM courses_notes WHERE id = ?");
        $stmt->execute([$id]);
        $this->assertEquals(0, $stmt->fetchColumn());
    }

    public function testNoteAuditTriggerOnInsert(): void
    {
        $this->db->exec("INSERT INTO courses_notes (course_id, note, created_by_id) VALUES ('COURSE001', 'Audited note', 1)");

        $stmt = $this->db->query("SELECT context_json FROM audit_log WHERE entity_type = 'courses_notes' AND action = 'insert' ORDER BY id DESC LIMIT 1");
        $context = json_decode($stmt->fetchColumn(), true);

        $this->assertEquals('Audited note', $context['note']);
        $this->assertEquals('COURSE001', $context['course_id']);
    }

    public function testNoteAuditTriggerOnDelete(): void
    {
        $this->db->exec("INSERT INTO courses_notes (course_id, note, created_by_id) VALUES ('COURSE001', 'Will delete', 1)");
        $id = $this->db->lastInsertId();
        $this->db->prepare("DELETE FROM courses_notes WHERE id = ?")->execute([$id]);

        $stmt = $this->db->query("SELECT context_json FROM audit_log WHERE entity_type = 'courses_notes' AND action = 'delete' ORDER BY id DESC LIMIT 1");
        $context = json_decode($stmt->fetchColumn(), true);

        $this->assertEquals('Will delete', $context['note']);
    }

    public function testMultipleNotesPerCourse(): void
    {
        $this->db->exec("INSERT INTO courses_notes (course_id, note, created_by_id) VALUES ('COURSE001', 'Note 1', 1)");
        $this->db->exec("INSERT INTO courses_notes (course_id, note, created_by_id) VALUES ('COURSE001', 'Note 2', 2)");
        $this->db->exec("INSERT INTO courses_notes (course_id, note, created_by_id) VALUES ('COURSE002', 'Note 3', 1)");

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM courses_notes WHERE course_id = ?");
        $stmt->execute(['COURSE001']);
        $this->assertEquals(2, $stmt->fetchColumn());
    }

    // ── courses_links ───────────────────────────────────────────────────

    public function testCoursesLinksTableExists(): void
    {
        $tables = $this->db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='courses_links'")->fetchColumn();
        $this->assertEquals('courses_links', $tables);
    }

    public function testInsertAndRetrieveLink(): void
    {
        $this->db->exec("INSERT INTO courses_links (course_id, url, link_type_id, description, created_by_id) VALUES ('COURSE001', 'https://example.com', 1, 'A test link', 1)");

        $stmt = $this->db->prepare("SELECT * FROM courses_links WHERE course_id = ?");
        $stmt->execute(['COURSE001']);
        $link = $stmt->fetch();

        $this->assertEquals('https://example.com', $link['url']);
        $this->assertEquals(1, (int)$link['link_type_id']);
        $this->assertEquals('A test link', $link['description']);
        $this->assertEquals(1, (int)$link['created_by_id']);
    }

    public function testUpdateLink(): void
    {
        $this->db->exec("INSERT INTO courses_links (course_id, url, link_type_id, created_by_id) VALUES ('COURSE001', 'https://old.com', 1, 1)");
        $id = $this->db->lastInsertId();

        $this->db->prepare("UPDATE courses_links SET url = ?, link_type_id = ?, updated_at = datetime('now') WHERE id = ?")->execute(['https://new.com', 3, $id]);

        $stmt = $this->db->prepare("SELECT url, link_type_id, updated_at FROM courses_links WHERE id = ?");
        $stmt->execute([$id]);
        $link = $stmt->fetch();

        $this->assertEquals('https://new.com', $link['url']);
        $this->assertEquals(3, (int)$link['link_type_id']);
        $this->assertNotNull($link['updated_at']);
    }

    public function testDeleteLink(): void
    {
        $this->db->exec("INSERT INTO courses_links (course_id, url, link_type_id, created_by_id) VALUES ('COURSE001', 'https://delete.me', 1, 1)");
        $id = $this->db->lastInsertId();

        $this->db->prepare("DELETE FROM courses_links WHERE id = ?")->execute([$id]);

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM courses_links WHERE id = ?");
        $stmt->execute([$id]);
        $this->assertEquals(0, $stmt->fetchColumn());
    }

    public function testLinkAuditTriggerOnInsert(): void
    {
        $this->db->exec("INSERT INTO courses_links (course_id, url, link_type_id, created_by_id) VALUES ('COURSE001', 'https://audit.test', 1, 1)");

        $stmt = $this->db->query("SELECT context_json FROM audit_log WHERE entity_type = 'courses_links' AND action = 'insert' ORDER BY id DESC LIMIT 1");
        $context = json_decode($stmt->fetchColumn(), true);

        $this->assertEquals('https://audit.test', $context['url']);
        $this->assertEquals(1, $context['link_type_id']);
    }

    public function testLinkAuditTriggerOnUpdate(): void
    {
        $this->db->exec("INSERT INTO courses_links (course_id, url, link_type_id, created_by_id) VALUES ('COURSE001', 'https://old.com', 1, 1)");
        $id = $this->db->lastInsertId();

        $this->db->prepare("UPDATE courses_links SET link_type_id = ? WHERE id = ?")->execute([3, $id]);

        $stmt = $this->db->query("SELECT changes_json FROM audit_log WHERE entity_type = 'courses_links' AND action = 'update' ORDER BY id DESC LIMIT 1");
        $changes = json_decode($stmt->fetchColumn(), true);

        $this->assertArrayHasKey('link_type_id', $changes);
        $this->assertEquals(1, $changes['link_type_id']['old']);
        $this->assertEquals(3, $changes['link_type_id']['new']);
    }

    public function testLinkSortOrder(): void
    {
        $this->db->exec("INSERT INTO courses_links (course_id, url, link_type_id, sort_order) VALUES ('COURSE001', 'https://b.com', 3, 20)");
        $this->db->exec("INSERT INTO courses_links (course_id, url, link_type_id, sort_order) VALUES ('COURSE001', 'https://a.com', 1, 10)");

        $stmt = $this->db->prepare("SELECT url FROM courses_links WHERE course_id = ? ORDER BY sort_order");
        $stmt->execute(['COURSE001']);
        $links = $stmt->fetchAll();

        $this->assertEquals('https://a.com', $links[0]['url']);
        $this->assertEquals('https://b.com', $links[1]['url']);
    }

    public function testLinkDescriptionOptional(): void
    {
        $this->db->exec("INSERT INTO courses_links (course_id, url, link_type_id) VALUES ('COURSE001', 'https://nodesc.com', 1)");

        $stmt = $this->db->prepare("SELECT description FROM courses_links WHERE url = ?");
        $stmt->execute(['https://nodesc.com']);
        $this->assertNull($stmt->fetchColumn());
    }

    public function testLegacyCourseLinkMigrationBackfillsCourseLinks(): void
    {
        $this->db->exec("
            UPDATE courses
            SET registration_link = 'https://example.com/register',
                repository_url = 'https://github.com/example/repo'
            WHERE course_id = 'COURSE001'
        ");

        $stats = migrateLegacyCourseLinks($this->db);

        $stmt = $this->db->prepare("
            SELECT link_type_id, url, created_by_id
            FROM courses_links
            WHERE course_id = ?
            ORDER BY sort_order
        ");
        $stmt->execute(['COURSE001']);
        $links = $stmt->fetchAll();

        // registration_link is a first-class column now and is NOT mapped to a
        // course link — only repository_url migrates.
        $this->assertSame(1, $stats['migrated']);
        $this->assertCount(1, $links);
        $this->assertSame(9, (int)$links[0]['link_type_id']);
        $this->assertSame('https://github.com/example/repo', $links[0]['url']);
        $this->assertNull($links[0]['created_by_id'], 'Migration-sourced rows have no created_by_id');
        // The registration URL was deliberately not copied into courses_links.
        $regCount = $this->db->query(
            "SELECT COUNT(*) FROM courses_links WHERE url = 'https://example.com/register'"
        )->fetchColumn();
        $this->assertSame(0, (int)$regCount);

        $rerun = migrateLegacyCourseLinks($this->db);
        $this->assertSame(0, $rerun['migrated']);
        $this->assertGreaterThanOrEqual(1, $rerun['skipped_exists']);
    }

    // ── Course Team (courses_people with freeform roles) ────────────────

    /**
     * Phase 4 helper: insert a courses_people row identified by IDIR.
     * Resolves the IDIR to person_id via subquery so existing test data
     * (which writes IDIRs) can keep flowing through the rebuilt schema.
     *
     * Tests insert people rows without an explicit id (the column is
     * INTEGER UNIQUE, not auto-increment), so backfill any NULL ids
     * from rowid before the join.
     */
    private function insertCoursePerson(string $courseId, string $idir, string $role, string $date): void
    {
        // Phase E (people): backfill ids against the snake_case storage table
        // `people` — views don't expose rowid.
        $this->db->exec("UPDATE people SET id = rowid WHERE id IS NULL");
        $stmt = $this->db->prepare(
            "INSERT INTO courses_people (course_id, person_id, role, date)
             SELECT ?, id, ?, ? FROM people WHERE IDIR = ? COLLATE NOCASE"
        );
        $stmt->execute([$courseId, $role, $date, $idir]);
    }

    public function testAddFreeformRole(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, Name, Status) VALUES ('facilitator1', 'Test Facilitator', 'Active')");
        $this->insertCoursePerson('COURSE001', 'facilitator1', 'Facilitator', '2026-03-27');

        $stmt = $this->db->prepare("
            SELECT cp.*, p.idir FROM courses_people cp
            JOIN people p ON p.id = cp.person_id
            WHERE cp.course_id = ? AND cp.role = 'Facilitator'
        ");
        $stmt->execute(['COURSE001']);
        $member = $stmt->fetch();

        $this->assertEquals('facilitator1', $member['idir']);
        $this->assertEquals('Facilitator', $member['role']);
    }

    public function testMultipleRolesPerCourse(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, Name, Status) VALUES ('person_a', 'Person A', 'Active')");
        $this->db->exec("INSERT INTO people (IDIR, Name, Status) VALUES ('person_b', 'Person B', 'Active')");
        $this->db->exec("INSERT INTO people (IDIR, Name, Status) VALUES ('person_c', 'Person C', 'Active')");

        $this->insertCoursePerson('COURSE001', 'person_a', 'Course Steward', '2026-01-01');
        $this->insertCoursePerson('COURSE001', 'person_b', 'Developer', '2026-01-01');
        $this->insertCoursePerson('COURSE001', 'person_c', 'Facilitator', '2026-01-01');

        $stmt = $this->db->prepare("SELECT COUNT(DISTINCT role) FROM courses_people WHERE course_id = ?");
        $stmt->execute(['COURSE001']);
        $this->assertGreaterThanOrEqual(3, $stmt->fetchColumn());
    }

    public function testRoleTimeline(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, Name, Status) VALUES ('dev_old', 'Old Dev', 'Active')");
        $this->db->exec("INSERT INTO people (IDIR, Name, Status) VALUES ('dev_new', 'New Dev', 'Active')");

        $this->insertCoursePerson('COURSE001', 'dev_old', 'Developer', '2025-01-01');
        $this->insertCoursePerson('COURSE001', 'dev_new', 'Developer', '2026-03-01');

        $stmt = $this->db->prepare("
            SELECT p.IDIR, cp.date FROM courses_people cp
            JOIN people p ON p.id = cp.person_id
            WHERE cp.course_id = ? AND cp.role = 'Developer' ORDER BY cp.date DESC
        ");
        $stmt->execute(['COURSE001']);
        $developers = $stmt->fetchAll();

        $this->assertEquals('dev_new', $developers[0]['idir']);
        $this->assertGreaterThanOrEqual(2, count($developers));
    }

    public function testRemoveTeamMember(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, Name, Status) VALUES ('to_remove', 'Remove Me', 'Active')");
        $this->insertCoursePerson('COURSE001', 'to_remove', 'Facilitator', '2026-03-01');

        $this->db->prepare("
            DELETE FROM courses_people
            WHERE course_id = ?
              AND person_id = (SELECT id FROM people WHERE IDIR = ? COLLATE NOCASE)
              AND role = ? AND date = ?
        ")->execute(['COURSE001', 'to_remove', 'Facilitator', '2026-03-01']);

        $stmt = $this->db->prepare("
            SELECT COUNT(*) FROM courses_people cp
            JOIN people p ON p.id = cp.person_id
            WHERE cp.course_id = ? AND p.IDIR = 'to_remove'
        ");
        $stmt->execute(['COURSE001']);
        $this->assertEquals(0, $stmt->fetchColumn());
    }

    public function testTeamMemberAuditOnInsert(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, Name, Status) VALUES ('audit_member', 'Audit Member', 'Active')");
        $this->insertCoursePerson('COURSE001', 'audit_member', 'Subject Matter Expert', '2026-03-27');

        $stmt = $this->db->query("SELECT context_json FROM audit_log WHERE entity_type = 'courses_people' AND action = 'insert' ORDER BY id DESC LIMIT 1");
        $context = json_decode($stmt->fetchColumn(), true);

        $this->assertEquals('Subject Matter Expert', $context['role']);
        $expectedId = (int)$this->db->query("SELECT id FROM people WHERE IDIR = 'audit_member'")->fetchColumn();
        $this->assertEquals($expectedId, $context['person_id']);
    }

    public function testTeamMemberAuditOnDelete(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, Name, Status) VALUES ('del_member', 'Del Member', 'Active')");
        $this->insertCoursePerson('COURSE001', 'del_member', 'Facilitator', '2026-03-27');
        $delMemberId = (int)$this->db->query("SELECT id FROM people WHERE IDIR = 'del_member'")->fetchColumn();
        $this->db->prepare("
            DELETE FROM courses_people
            WHERE course_id = 'COURSE001' AND person_id = ? AND role = 'Facilitator'
        ")->execute([$delMemberId]);

        $stmt = $this->db->query("SELECT context_json FROM audit_log WHERE entity_type = 'courses_people' AND action = 'delete' ORDER BY id DESC LIMIT 1");
        $context = json_decode($stmt->fetchColumn(), true);

        $this->assertEquals('Facilitator', $context['role']);
        $this->assertEquals($delMemberId, $context['person_id']);
    }

    public function testStewardLookupWithBothRoleNames(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, Name, Email, Status) VALUES ('old_steward', 'Old Steward', 'old@test.com', 'Active')");
        $this->insertCoursePerson('COURSE001', 'old_steward', 'steward', '2025-01-01');

        $this->db->exec("INSERT INTO people (IDIR, Name, Email, Status) VALUES ('new_steward', 'New Steward', 'new@test.com', 'Active')");
        $this->insertCoursePerson('COURSE002', 'new_steward', 'Course Steward', '2026-01-01');

        $stmt = $this->db->prepare("
            SELECT p.email FROM courses_people cp
            JOIN people p ON p.id = cp.person_id
            WHERE cp.course_id = ? AND cp.role IN ('Course Steward', 'steward')
              AND p.email IS NOT NULL AND p.email != '' AND p.status = 'Active'
        ");

        $stmt->execute(['COURSE001']);
        $emails = array_column($stmt->fetchAll(), 'email');
        $this->assertContains('old@test.com', $emails);

        $stmt->execute(['COURSE002']);
        $emails = array_column($stmt->fetchAll(), 'email');
        $this->assertContains('new@test.com', $emails);
    }
}
