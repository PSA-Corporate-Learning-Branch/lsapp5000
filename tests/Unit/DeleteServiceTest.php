<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

require_once __DIR__ . '/../../includes/delete_service.php';

/**
 * The delete harness proven on the Course Change Request canary: cascade,
 * server-side typed-token gating, post-commit file unlink, and transactional
 * rollback. TestCase registers the audit UDFs and builds the schema from
 * setup.sql, so the real ON DELETE CASCADE + audit _del triggers fire here.
 */
class DeleteServiceTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        // UPLOADS_DIR is a define() (immutable, process-global), so it must be
        // STABLE across every test in this run — a per-test random dir would
        // leave the hook reading the first test's path. Derive tmpDir from it so
        // the two always agree, and clean the dir between tests instead.
        if (!defined('UPLOADS_DIR')) {
            define('UPLOADS_DIR', sys_get_temp_dir() . '/lsapp-del-test-uploads/');
        }
        // delete_service.php builds paths as UPLOADS_DIR . 'course-changes' . SEP.
        $this->tmpDir = UPLOADS_DIR . 'course-changes';
        if (!is_dir($this->tmpDir)) {
            mkdir($this->tmpDir, 0777, true);
        }
        $this->cleanTmpDir();
    }

    protected function tearDown(): void
    {
        $this->cleanTmpDir();
        parent::tearDown();
    }

    private function cleanTmpDir(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
    }

    /**
     * Seed a change request with one row in each of the four child tables and,
     * optionally, a real file on disk backing the courses_changes_files row.
     * Returns the on-disk filename used (or null).
     */
    private function seedChangeRequest(string $changeid, bool $withFile = true): ?string
    {
        $this->db->prepare(
            "INSERT INTO courses_changes (changeid, courseid, category, description, progress)
             VALUES (?, 'COURSE001', 'Content Update', 'Sentinel request', 'Not Started')"
        )->execute([$changeid]);
        $this->db->prepare("INSERT INTO courses_changes_comments (changeid, comment) VALUES (?, 'a comment')")->execute([$changeid]);
        $this->db->prepare("INSERT INTO courses_changes_timeline (changeid, field, new_value) VALUES (?, 'progress', 'x')")->execute([$changeid]);
        $this->db->prepare("INSERT INTO courses_changes_links (changeid, url) VALUES (?, 'https://example.test')")->execute([$changeid]);

        $filename = null;
        if ($withFile) {
            $filename = $changeid . '_' . bin2hex(random_bytes(8)) . '.txt';
            file_put_contents($this->tmpDir . '/' . $filename, 'payload');
            $this->db->prepare("INSERT INTO courses_changes_files (changeid, filename, original_filename) VALUES (?, ?, 'orig.txt')")
                     ->execute([$changeid, $filename]);
        }
        return $filename;
    }

    private function rowCount(string $table, string $changeid): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM $table WHERE changeid = ?");
        $stmt->execute([$changeid]);
        return (int)$stmt->fetchColumn();
    }

    private function auditDeleteCount(string $changeid): int
    {
        // Parent audit row keys on changeid; children key on their own id but
        // carry changeid in context_json. Count every delete row mentioning it.
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM audit_log WHERE action = 'delete' AND context_json LIKE ?"
        );
        $stmt->execute(['%' . $changeid . '%']);
        return (int)$stmt->fetchColumn();
    }

    // ── deletePlan ───────────────────────────────────────────────────────

    public function testPlanReportsLabelCountsAndToken(): void
    {
        $this->seedChangeRequest('ZZPLAN');
        $plan = deletePlan($this->db, 'course_change_request', 'ZZPLAN');

        $this->assertTrue($plan['ok']);
        $this->assertSame('Course Change Request', $plan['label']);
        $this->assertSame('ZZPLAN', $plan['confirm_token']);
        $this->assertSame(1, $plan['counts']['comments']);
        $this->assertSame(1, $plan['counts']['timeline events']);
        $this->assertSame(1, $plan['counts']['links']);
        $this->assertSame(1, $plan['counts']['attachments']);
    }

    public function testPlanRejectsUnknownTypeAndMissingRecord(): void
    {
        $this->assertFalse(deletePlan($this->db, 'bogus', 'x')['ok']);
        $this->assertFalse(deletePlan($this->db, 'course_change_request', 'NOPE')['ok']);
    }

    // ── executeDelete: the happy path ────────────────────────────────────

    public function testDeleteCascadesChildrenAndUnlinksFile(): void
    {
        $filename = $this->seedChangeRequest('ZZDEL');
        $filePath = $this->tmpDir . '/' . $filename;
        $this->assertFileExists($filePath);

        $result = executeDelete($this->db, 'course_change_request', 'ZZDEL', 'ZZDEL');

        $this->assertSame('success', $result['type'], $result['message']);
        $this->assertSame(0, $this->rowCount('courses_changes', 'ZZDEL'));
        $this->assertSame(0, $this->rowCount('courses_changes_comments', 'ZZDEL'));
        $this->assertSame(0, $this->rowCount('courses_changes_timeline', 'ZZDEL'));
        $this->assertSame(0, $this->rowCount('courses_changes_links', 'ZZDEL'));
        $this->assertSame(0, $this->rowCount('courses_changes_files', 'ZZDEL'));
        $this->assertFileDoesNotExist($filePath, 'attachment must be unlinked after commit');
    }

    public function testDeleteWritesAuditRowsForParentAndEveryChild(): void
    {
        $this->seedChangeRequest('ZZAUD');
        executeDelete($this->db, 'course_change_request', 'ZZAUD', 'ZZAUD');
        // parent + comment + timeline + link + file = 5
        $this->assertSame(5, $this->auditDeleteCount('ZZAUD'));
    }

    // ── executeDelete: the guards ────────────────────────────────────────

    public function testWrongTypedTokenDeletesNothing(): void
    {
        $filename = $this->seedChangeRequest('ZZKEEP');
        $result = executeDelete($this->db, 'course_change_request', 'ZZKEEP', 'not-the-id');

        $this->assertSame('danger', $result['type']);
        $this->assertSame(1, $this->rowCount('courses_changes', 'ZZKEEP'), 'row must survive a bad token');
        $this->assertSame(1, $this->rowCount('courses_changes_comments', 'ZZKEEP'));
        $this->assertSame(0, $this->auditDeleteCount('ZZKEEP'), 'no delete audit rows on a blocked delete');
        $this->assertFileExists($this->tmpDir . '/' . $filename, 'file must not be touched on a blocked delete');
    }

    public function testWhitespaceOnlyDifferenceInTokenIsTolerated(): void
    {
        $this->seedChangeRequest('ZZTRIM', false);
        $result = executeDelete($this->db, 'course_change_request', 'ZZTRIM', '  ZZTRIM  ');
        $this->assertSame('success', $result['type'], 'surrounding whitespace is trimmed');
        $this->assertSame(0, $this->rowCount('courses_changes', 'ZZTRIM'));
    }

    public function testUnknownTypeIsRejectedWithoutMutation(): void
    {
        $this->seedChangeRequest('ZZUNK', false);
        $result = executeDelete($this->db, 'bogus_type', 'ZZUNK', 'ZZUNK');
        $this->assertSame('danger', $result['type']);
        $this->assertSame(1, $this->rowCount('courses_changes', 'ZZUNK'));
    }

    public function testMissingRecordIsRejected(): void
    {
        $result = executeDelete($this->db, 'course_change_request', 'GHOST', 'GHOST');
        $this->assertSame('danger', $result['type']);
    }

    // ── executeDelete: atomicity ─────────────────────────────────────────

    public function testUnlinkHookRefusesToEscapeItsUploadDir(): void
    {
        // A stored filename with a traversal component pointing at a SIBLING
        // dir whose name merely starts with "course-changes" must not be
        // unlinked — the containment check anchors on a separator boundary.
        $evilDir = dirname($this->tmpDir) . '/course-changes-evil';
        mkdir($evilDir, 0777, true);
        $victim = $evilDir . '/secret.txt';
        file_put_contents($victim, 'do not delete me');

        try {
            $result = deleteUnlinkFilesCourseChangeRequest($this->db, ['../course-changes-evil/secret.txt']);
            $this->assertSame(0, $result['unlinked']);
            $this->assertSame(1, $result['failed']);
            $this->assertFileExists($victim, 'a sibling-dir file must never be unlinked');
        } finally {
            @unlink($victim);
            @rmdir($evilDir);
        }
    }

    public function testFailureMidDeleteRollsBackAndKeepsTheFile(): void
    {
        $filename = $this->seedChangeRequest('ZZROLL');
        // Force the parent DELETE to abort: a BEFORE DELETE trigger that raises.
        $this->db->exec(
            "CREATE TRIGGER zz_block_delete BEFORE DELETE ON courses_changes
             WHEN OLD.changeid = 'ZZROLL' BEGIN SELECT RAISE(ABORT, 'boom'); END"
        );

        $result = executeDelete($this->db, 'course_change_request', 'ZZROLL', 'ZZROLL');

        $this->db->exec("DROP TRIGGER zz_block_delete");

        $this->assertSame('danger', $result['type']);
        $this->assertSame(1, $this->rowCount('courses_changes', 'ZZROLL'), 'row intact after rollback');
        $this->assertSame(1, $this->rowCount('courses_changes_comments', 'ZZROLL'), 'children intact after rollback');
        $this->assertFileExists($this->tmpDir . '/' . $filename, 'file must survive a rolled-back delete');
    }
}
