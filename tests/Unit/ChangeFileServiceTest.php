<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use InvalidArgumentException;

require_once dirname(__DIR__, 2) . '/includes/course_change_file_service.php';

/**
 * Change-request attachments (#439, #440, #446).
 *
 * Pins the three things that were broken: the allowlist accepts the formats
 * people actually attach (and still rejects content that lies about its
 * extension), an attachment can be removed at all, and a removal is scoped to
 * its own change request.
 */
class ChangeFileServiceTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, description, scope, progress, created_by_id, date_modified)
            VALUES ('CHG-FILE-001', 'COURSE001', 'Content Update', 'Desc', 'Minor', 'Not Started', 1, 1),
                   ('CHG-FILE-002', 'COURSE001', 'Content Update', 'Other', 'Minor', 'Not Started', 1, 1)
        ");

        $this->tmpDir = sys_get_temp_dir() . '/lsapp-changefile-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    private function writeTemp(string $name, string $bytes): string
    {
        $path = $this->tmpDir . '/' . $name;
        file_put_contents($path, $bytes);
        return $path;
    }

    // ── Allowlist ────────────────────────────────────────────────────

    /**
     * The formats the branch actually attaches. HTML and Outlook messages were
     * rejected outright before (#440), and .pptx was too despite already
     * existing in the imported legacy data.
     */
    public function testAllowlistCoversTheFormatsPeopleAttach(): void
    {
        $extensions = changeFileAllowedExtensions();

        foreach (['pdf', 'docx', 'xlsx', 'pptx', 'html', 'htm', 'msg', 'eml', 'png', 'jpg', 'csv', 'txt'] as $ext) {
            $this->assertContains($ext, $extensions, "$ext should be an accepted attachment type");
        }
    }

    public function testHtmlUploadIsAccepted(): void
    {
        $path = $this->writeTemp('page.html', "<html><body><p>Notes</p></body></html>");

        $this->assertSame('html', assertChangeFileAcceptable('page.html', $path, filesize($path)));
    }

    public function testPlainTextFileIsAccepted(): void
    {
        $path = $this->writeTemp('notes.txt', "just some notes\n");

        $this->assertSame('txt', assertChangeFileAcceptable('notes.txt', $path, filesize($path)));
    }

    /**
     * The MIME check still has to bite: an executable renamed to .pdf must not
     * ride in on its extension.
     */
    public function testContentThatContradictsTheExtensionIsRejected(): void
    {
        $path = $this->writeTemp('payload.pdf', "\x7fELF\x02\x01\x01\x00" . str_repeat("\x00", 64));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/does not look like a PDF file/');
        assertChangeFileAcceptable('payload.pdf', $path, filesize($path));
    }

    public function testUnknownExtensionIsRejectedWithAHelpfulMessage(): void
    {
        $path = $this->writeTemp('script.php', "<?php echo 'hi';");

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/not an accepted file type/');
        assertChangeFileAcceptable('script.php', $path, filesize($path));
    }

    public function testOversizeFileIsRejected(): void
    {
        $path = $this->writeTemp('big.txt', 'x');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/over the 10 MB limit/');
        assertChangeFileAcceptable('big.txt', $path, CHANGE_FILE_MAX_BYTES + 1);
    }

    public function testEmptyFileIsRejected(): void
    {
        $path = $this->writeTemp('empty.txt', '');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/is empty/');
        assertChangeFileAcceptable('empty.txt', $path, 0);
    }

    /** A traversal attempt must not survive into the stored display name. */
    public function testSafeNameStripsPathsAndHostileCharacters(): void
    {
        $this->assertSame('passwd', changeFileSafeName('../../etc/passwd'));
        $this->assertSame('report 2026.docx', changeFileSafeName('report 2026.docx'));
        $this->assertSame('evilscript.txt', changeFileSafeName('evil<script>.txt'));
    }

    /** Storage names must satisfy download-file.php's strict lookup pattern. */
    public function testStorageNameIsOpaqueAndDownloadable(): void
    {
        $name = changeFileStorageName('CHG-FILE-001', 'msg');

        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9._-]+$/', $name);
        $this->assertStringEndsWith('.msg', $name);
        $this->assertNotSame($name, changeFileStorageName('CHG-FILE-001', 'msg'));
    }

    // ── Removal (#440, #446) ─────────────────────────────────────────

    public function testDeleteChangeFileRemovesTheRow(): void
    {
        $this->db->exec(
            "INSERT INTO courses_changes_files (id, changeid, filename, original_filename)
             VALUES (91, 'CHG-FILE-001', 'CHG-FILE-001_aaaa.txt', 'notes.txt')"
        );

        $result = deleteChangeFile($this->db, 'CHG-FILE-001', 91);

        $this->assertTrue($result['removed']);
        $this->assertSame('notes.txt', $result['original_filename']);
        $this->assertSame(
            0,
            (int) $this->db->query("SELECT COUNT(*) FROM courses_changes_files WHERE id = 91")->fetchColumn()
        );
    }

    /** The delete must be audited — the trigger does it, so don't double-log. */
    public function testDeleteChangeFileIsAuditedExactlyOnce(): void
    {
        $this->db->exec(
            "INSERT INTO courses_changes_files (id, changeid, filename, original_filename)
             VALUES (92, 'CHG-FILE-001', 'CHG-FILE-001_bbbb.txt', 'notes.txt')"
        );

        deleteChangeFile($this->db, 'CHG-FILE-001', 92);

        $rows = (int) $this->db->query(
            "SELECT COUNT(*) FROM audit_log
             WHERE event_type = 'courses_changes_files.deleted' AND entity_id = '92'"
        )->fetchColumn();
        $this->assertSame(1, $rows);
    }

    /**
     * A file id belonging to a different change request must not be deletable
     * through a request the user happens to be editing.
     */
    public function testDeleteChangeFileIsScopedToItsChangeRequest(): void
    {
        $this->db->exec(
            "INSERT INTO courses_changes_files (id, changeid, filename, original_filename)
             VALUES (93, 'CHG-FILE-002', 'CHG-FILE-002_cccc.txt', 'other.txt')"
        );

        $result = deleteChangeFile($this->db, 'CHG-FILE-001', 93);

        $this->assertFalse($result['removed'], 'cross-request delete must not succeed');
        $this->assertSame(
            1,
            (int) $this->db->query("SELECT COUNT(*) FROM courses_changes_files WHERE id = 93")->fetchColumn()
        );
    }

    public function testDeletingAMissingFileReportsNotRemoved(): void
    {
        $result = deleteChangeFile($this->db, 'CHG-FILE-001', 4242);

        $this->assertFalse($result['removed']);
        $this->assertNull($result['original_filename']);
    }

    /**
     * The legacy import recorded the same filename against more than one row.
     * Deleting one must not turn the survivor into a dead link (#439).
     */
    public function testSharedFileIsNotUnlinkedWhileAnotherRowStillReferencesIt(): void
    {
        $dir = changeFileUploadsDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $shared = 'CHG-FILE-shared-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($dir . $shared, 'shared bytes');

        $ins = $this->db->prepare(
            "INSERT INTO courses_changes_files (id, changeid, filename, original_filename) VALUES (?, ?, ?, 'shared.txt')"
        );
        $ins->execute([94, 'CHG-FILE-001', $shared]);
        $ins->execute([95, 'CHG-FILE-002', $shared]);

        try {
            $result = deleteChangeFile($this->db, 'CHG-FILE-001', 94);

            $this->assertTrue($result['removed']);
            $this->assertFalse($result['file_deleted'], 'bytes must survive while row 95 still points at them');
            $this->assertTrue(changeFileIsAvailable($shared));
        } finally {
            @unlink($dir . $shared);
        }
    }

    /** The last reference going away does take the bytes with it. */
    public function testLastReferenceRemovesTheBytes(): void
    {
        $dir = changeFileUploadsDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $only = 'CHG-FILE-only-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($dir . $only, 'bytes');

        $ins = $this->db->prepare(
            "INSERT INTO courses_changes_files (id, changeid, filename, original_filename) VALUES (?, ?, ?, 'only.txt')"
        );
        $ins->execute([96, 'CHG-FILE-001', $only]);

        try {
            $result = deleteChangeFile($this->db, 'CHG-FILE-001', 96);

            $this->assertTrue($result['file_deleted']);
            $this->assertFalse(changeFileIsAvailable($only));
        } finally {
            @unlink($dir . $only);
        }
    }

    // ── Availability (#439) ──────────────────────────────────────────

    /**
     * The imported legacy rows name files that were never copied to this
     * server. changeFileIsAvailable() is what lets the UI say so instead of
     * offering a link that 404s.
     */
    public function testLegacyReferenceWithNoBytesReportsUnavailable(): void
    {
        $this->assertFalse(changeFileIsAvailable(
            'course-20221012165706-change-6a5fe2eed1566-codes-and-pay-advice.msg'
        ));
    }

    public function testAvailabilityRejectsTraversal(): void
    {
        $this->assertFalse(changeFileIsAvailable('../../database/schema.sql'));
        $this->assertFalse(changeFileIsAvailable(''));
    }
}
