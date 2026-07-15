<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once dirname(__DIR__, 2) . '/includes/course_change_comment_service.php';
require_once dirname(__DIR__, 2) . '/tools/migrate_change_comments_to_table.php';

/**
 * Course change-request comments live in their own table
 * (courses_changes_comments) — the single source of truth (#106). These tests
 * pin the two guarantees that motivated the move: comment content lands in
 * exactly one place (never the timeline), and the backfill migration is
 * audit-honest and idempotent.
 */
class ChangeCommentServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, description, scope, progress, created_by_id, date_modified)
            VALUES ('CHG-SVC-001', 'COURSE001', 'Content Update', 'Desc', 'Minor', 'Not Started', 1, 1)
        ");
    }

    public function testAddChangeCommentWritesToCommentsTableNotTimeline(): void
    {
        addChangeComment($this->db, 'CHG-SVC-001', 'Hello world', 1);

        // Exactly one comment row, in the dedicated table.
        $comment = $this->db->query(
            "SELECT comment, created_by_id FROM courses_changes_comments WHERE changeid = 'CHG-SVC-001'"
        )->fetch();
        $this->assertSame('Hello world', $comment['comment'] ?? null);
        $this->assertSame(1, (int) ($comment['created_by_id'] ?? 0));

        // No comment row in the timeline — single source of truth.
        $timelineComments = $this->db->query(
            "SELECT COUNT(*) FROM courses_changes_timeline WHERE changeid = 'CHG-SVC-001' AND field = 'comment'"
        )->fetchColumn();
        $this->assertSame(0, (int) $timelineComments);

        // Exactly one audit row for the comment — no double-log.
        $auditRows = $this->db->query(
            "SELECT COUNT(*) FROM audit_log WHERE event_type = 'courses_changes_comments.inserted'"
        )->fetchColumn();
        $this->assertSame(1, (int) $auditRows);
    }

    public function testAddChangeCommentBumpsDateModified(): void
    {
        addChangeComment($this->db, 'CHG-SVC-001', 'Touches modified', 1);
        $modified = (int) $this->db->query(
            "SELECT date_modified FROM courses_changes WHERE changeid = 'CHG-SVC-001'"
        )->fetchColumn();
        // Seeded as 1; the bump replaces it with a real unix timestamp.
        $this->assertGreaterThan(1000000000, $modified);
    }

    public function testMigrationMovesTimelineCommentsAuditHonestlyAndIdempotently(): void
    {
        // Seed two legacy comment rows + one non-comment event in the timeline.
        $this->db->exec("
            INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by_id, changed_at) VALUES
            ('CHG-SVC-001', 'comment', NULL, 'First legacy comment', 1, 1700000001),
            ('CHG-SVC-001', 'progress', 'Not Started', 'In Progress', 1, 1700000002),
            ('CHG-SVC-001', 'comment', NULL, 'Second legacy comment', 2, 1700000003)
        ");

        // Clear audit noise from seeding so we can assert the migration's own footprint.
        $this->db->exec("DELETE FROM audit_log");

        $result = migrateChangeCommentsToTable($this->db);
        $this->assertSame(2, $result['moved']);
        $this->assertFalse($result['already']);

        // Both comments moved with correct column mapping (new_value->comment,
        // changed_by_id->created_by_id, changed_at->created_at).
        $comments = $this->db->query(
            "SELECT comment, created_by_id, created_at FROM courses_changes_comments WHERE changeid = 'CHG-SVC-001' ORDER BY created_at"
        )->fetchAll();
        $this->assertCount(2, $comments);
        $this->assertSame('First legacy comment', $comments[0]['comment']);
        $this->assertSame(1, (int) $comments[0]['created_by_id']);
        $this->assertSame(1700000001, (int) $comments[0]['created_at']);
        $this->assertSame('Second legacy comment', $comments[1]['comment']);
        $this->assertSame(2, (int) $comments[1]['created_by_id']);

        // No comment rows remain in the timeline; the non-comment event survives.
        $this->assertSame(0, (int) $this->db->query(
            "SELECT COUNT(*) FROM courses_changes_timeline WHERE field = 'comment'"
        )->fetchColumn());
        $this->assertSame(1, (int) $this->db->query(
            "SELECT COUNT(*) FROM courses_changes_timeline WHERE field = 'progress'"
        )->fetchColumn());

        // Audit-honest: no per-row storm — zero comment-insert / timeline-delete
        // rows from the move, exactly one summary row.
        $this->assertSame(0, (int) $this->db->query(
            "SELECT COUNT(*) FROM audit_log WHERE event_type = 'courses_changes_comments.inserted'"
        )->fetchColumn());
        $this->assertSame(0, (int) $this->db->query(
            "SELECT COUNT(*) FROM audit_log WHERE event_type = 'courses_changes_timeline.deleted'"
        )->fetchColumn());
        $this->assertSame(1, (int) $this->db->query(
            "SELECT COUNT(*) FROM audit_log WHERE event_type = 'courses_changes_comments.migrated'"
        )->fetchColumn());

        // Triggers were recreated: a subsequent insert fires exactly one audit row.
        $this->db->exec("
            INSERT INTO courses_changes_comments (changeid, comment, created_by_id, created_at)
            VALUES ('CHG-SVC-001', 'post-migration', 1, 1700000009)
        ");
        $this->assertSame(1, (int) $this->db->query(
            "SELECT COUNT(*) FROM audit_log WHERE event_type = 'courses_changes_comments.inserted'"
        )->fetchColumn());

        // Idempotent: a second run is a clean no-op.
        $second = migrateChangeCommentsToTable($this->db);
        $this->assertSame(0, $second['moved']);
        $this->assertTrue($second['already']);
    }
}
