<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Locks the delete-safety audit triggers (#272): they must exist in the
 * schema the test DB is built from (tests/setup.sql), and they must actually
 * fire on DELETE. Without this a mirror edit could drop them from setup.sql and
 * nothing would notice until an unaudited deletion happened in production.
 * tools/check_audit_triggers.php separately guards schema.sql-vs-installed drift.
 */
class DeleteAuditTriggersTest extends TestCase
{
    private const NEW_TRIGGERS = [
        'audit_course_changes_del',
        'audit_partner_aliases_del',
        'audit_course_repo_conversion_jobs_del',
        'audit_page_feedback_attachments_upd',
    ];

    public function testAllDeleteSafetyTriggersExist(): void
    {
        $rows = $this->db->query(
            "SELECT name FROM sqlite_master WHERE type = 'trigger'"
        )->fetchAll(\PDO::FETCH_COLUMN);

        foreach (self::NEW_TRIGGERS as $name) {
            $this->assertContains($name, $rows, "missing audit trigger: $name");
        }
    }

    public function testConversionJobDeleteWritesAnAuditRow(): void
    {
        $this->db->exec(
            "INSERT INTO course_repo_conversion_jobs (course_id, repo_name, status)
             VALUES ('C-ZZ', 'zz-repo', 'pending')"
        );
        $id = (int)$this->db->lastInsertId();

        $this->db->prepare("DELETE FROM course_repo_conversion_jobs WHERE id = ?")->execute([$id]);

        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM audit_log
              WHERE entity_type = 'course_repo_conversion_jobs' AND action = 'delete' AND entity_id = ?"
        );
        $stmt->execute([(string)$id]);
        $this->assertSame(1, (int)$stmt->fetchColumn());
    }

    public function testPartnerAliasDeleteWritesAnAuditRow(): void
    {
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (900, 'ZZ', 'zz', 'active')");
        $this->db->exec("INSERT INTO partner_aliases (alias, partner_id) VALUES ('zz-alias', 900)");

        $this->db->exec("DELETE FROM partner_aliases WHERE alias = 'zz-alias'");

        $n = (int)$this->db->query(
            "SELECT COUNT(*) FROM audit_log WHERE entity_type = 'partner_aliases' AND action = 'delete'"
        )->fetchColumn();
        $this->assertSame(1, $n);
    }

    /**
     * The reason the _upd trigger exists (#272): page_feedback_attachments.comment_id
     * is ON DELETE SET NULL, so deleting a comment silently re-points its
     * attachments. That UPDATE must now leave an audit row. This locks the exact
     * behaviour — it fails if the trigger is dropped or the FK is flipped to CASCADE.
     */
    public function testDeletingACommentAuditsTheAttachmentReparent(): void
    {
        $this->db->exec(
            "INSERT INTO page_feedback_threads (id, page_url, page_path, note_body, created_by)
             VALUES (700, '/x', '/x', 'n', 'TEST001')"
        );
        $this->db->exec(
            "INSERT INTO page_feedback_comments (id, thread_id, body, created_by)
             VALUES (710, 700, 'a comment', 'TEST001')"
        );
        $this->db->exec(
            "INSERT INTO page_feedback_attachments (id, thread_id, comment_id, filename, mime_type, size_bytes, storage_path, sha256, created_by)
             VALUES (720, 700, 710, 'f.png', 'image/png', 10, '/tmp/f.png', 'abc', 'TEST001')"
        );

        $this->db->exec("DELETE FROM page_feedback_comments WHERE id = 710");

        // The SET NULL fired (proving FK enforcement is on) ...
        $commentId = $this->db->query("SELECT comment_id FROM page_feedback_attachments WHERE id = 720")->fetchColumn();
        $this->assertNull($commentId, 'comment_id must be nulled by ON DELETE SET NULL');

        // ... and it left exactly one update audit row for the attachment.
        $n = (int)$this->db->query(
            "SELECT COUNT(*) FROM audit_log
              WHERE entity_type = 'page_feedback_attachments' AND action = 'update' AND entity_id = '720'"
        )->fetchColumn();
        $this->assertSame(1, $n, 'the attachment re-parent must be audited');
    }
}
