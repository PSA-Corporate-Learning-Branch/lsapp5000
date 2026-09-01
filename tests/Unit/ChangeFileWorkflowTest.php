<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once dirname(__DIR__, 2) . '/includes/course_change_file_service.php';

/**
 * End-to-end behaviour of change-request attachments through the actual pages
 * (#439, #440, #446).
 *
 * The service unit tests cover the rules; these cover the wiring, which is
 * where all three bugs actually lived.
 */
class ChangeFileWorkflowTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, description, scope, progress, created_by_id, date_created, date_modified)
            VALUES ('CHG-WF-001', 'COURSE001', 'Content Update', 'Original description', 'Minor', 'Not Started', 1, 1, 1)
        ");
    }

    // ── #446: the wizard's Remove button ─────────────────────────────

    /**
     * The regression itself, pinned on the predicate rather than the redirect.
     *
     * The Remove button posts the file's array index, so the FIRST file posts
     * "0" — and the old `!empty($_POST['remove_file'])` guard read that as
     * absent, skipped the removal, and fell through to the advance-a-step
     * redirect. The user saw the file survive and the wizard jump to step 7.
     *
     * Asserted here rather than on the Location header because the render
     * harness runs pages under the CLI SAPI, where header() is a no-op and
     * headers_list() is always empty (same reason PartnerAccountGateTest pins
     * its destination with a pure helper).
     */
    public function testFirstFileRemovalIsRecognised(): void
    {
        $this->assertSame(0, changeWizardRemovalIndex(['remove_file' => '0']));
    }

    public function testLaterFileRemovalIsRecognised(): void
    {
        $this->assertSame(1, changeWizardRemovalIndex(['remove_file' => '1']));
        $this->assertSame(7, changeWizardRemovalIndex(['remove_file' => '7']));
    }

    /** Continuing past step 6 must not look like a removal. */
    public function testContinueIsNotARemoval(): void
    {
        $this->assertNull(changeWizardRemovalIndex([]));
        $this->assertNull(changeWizardRemovalIndex(['remove_file' => '']));
    }

    /** Junk in the field must not resolve to index 0 and delete the first file. */
    public function testNonNumericRemovalValueIsIgnored(): void
    {
        $this->assertNull(changeWizardRemovalIndex(['remove_file' => 'abc']));
        $this->assertNull(changeWizardRemovalIndex(['remove_file' => '-1']));
        $this->assertNull(changeWizardRemovalIndex(['remove_file' => ['0']]));
    }

    /**
     * The wizard actually splices the right entry out of the draft — the
     * predicate being right is only half of it.
     */
    public function testRemovingTheFirstWizardFileLeavesTheSecond(): void
    {
        $draft = [
            'courseid' => 'COURSE001',
            'category' => 'Content Update',
            'scope' => 'Minor',
            'description' => 'A description long enough to pass the step guard.',
            'temp_files' => [
                ['name' => 'first.txt',  'tmp_name' => '/nonexistent/first.txt',  'size' => 10, 'type' => 'text/plain'],
                ['name' => 'second.txt', 'tmp_name' => '/nonexistent/second.txt', 'size' => 20, 'type' => 'text/plain'],
            ],
        ];

        $response = $this->requestPage(
            'course-changes/create.php',
            ['courseid' => 'COURSE001', 'step' => '6'],
            ['csrf_token' => 'wf-csrf', 'courseid' => 'COURSE001', 'current_step' => '6', 'remove_file' => '0'],
            [],
            ['csrf_token' => 'wf-csrf', 'change_request_draft' => $draft]
        );

        $remaining = $response['session']['change_request_draft']['temp_files'] ?? [];
        $this->assertCount(1, $remaining, 'the first file should have been removed');
        $this->assertSame('second.txt', $remaining[0]['name'] ?? null);
    }

    public function testRemovingTheSecondWizardFileLeavesTheFirst(): void
    {
        $draft = [
            'courseid' => 'COURSE001',
            'category' => 'Content Update',
            'scope' => 'Minor',
            'description' => 'A description long enough to pass the step guard.',
            'temp_files' => [
                ['name' => 'first.txt',  'tmp_name' => '/nonexistent/first.txt',  'size' => 10, 'type' => 'text/plain'],
                ['name' => 'second.txt', 'tmp_name' => '/nonexistent/second.txt', 'size' => 20, 'type' => 'text/plain'],
            ],
        ];

        $response = $this->requestPage(
            'course-changes/create.php',
            ['courseid' => 'COURSE001', 'step' => '6'],
            ['csrf_token' => 'wf-csrf', 'courseid' => 'COURSE001', 'current_step' => '6', 'remove_file' => '1'],
            [],
            ['csrf_token' => 'wf-csrf', 'change_request_draft' => $draft]
        );

        $remaining = $response['session']['change_request_draft']['temp_files'] ?? [];
        $this->assertCount(1, $remaining);
        $this->assertSame('first.txt', $remaining[0]['name'] ?? null);
    }

    /** Continuing without touching Remove must keep every file. */
    public function testContinuingFromStepSixKeepsFiles(): void
    {
        $draft = [
            'courseid' => 'COURSE001',
            'category' => 'Content Update',
            'scope' => 'Minor',
            'description' => 'A description long enough to pass the step guard.',
            'temp_files' => [
                ['name' => 'first.txt', 'tmp_name' => '/nonexistent/first.txt', 'size' => 10, 'type' => 'text/plain'],
            ],
        ];

        $response = $this->requestPage(
            'course-changes/create.php',
            ['courseid' => 'COURSE001', 'step' => '6'],
            ['csrf_token' => 'wf-csrf', 'courseid' => 'COURSE001', 'current_step' => '6'],
            [],
            ['csrf_token' => 'wf-csrf', 'change_request_draft' => $draft]
        );

        $this->assertCount(1, $response['session']['change_request_draft']['temp_files'] ?? []);
    }

    // ── #440: removing an existing attachment ────────────────────────

    public function testEditRemovesTheTickedAttachment(): void
    {
        $this->db->exec(
            "INSERT INTO courses_changes_files (id, changeid, filename, original_filename, uploaded_at)
             VALUES (81, 'CHG-WF-001', 'CHG-WF-001_dead.txt', 'obsolete.txt', 1)"
        );

        $this->requestPage(
            'course-changes/controller.php',
            [],
            [
                'csrf_token' => 'wf-csrf',
                'action' => 'update',
                'changeid' => 'CHG-WF-001',
                'category' => 'Content Update',
                'description' => 'Original description',
                'scope' => 'Minor',
                'approval_status' => 'Not Required',
                'progress' => 'Not Started',
                'remove_files' => ['81'],
            ],
            [],
            ['csrf_token' => 'wf-csrf']
        );

        $this->assertSame(
            0,
            (int) $this->db->query("SELECT COUNT(*) FROM courses_changes_files WHERE id = 81")->fetchColumn(),
            'the ticked attachment should be gone'
        );
    }

    /** The removal is recorded on the request's timeline, like every other edit. */
    public function testRemovalIsRecordedOnTheTimeline(): void
    {
        $this->db->exec(
            "INSERT INTO courses_changes_files (id, changeid, filename, original_filename, uploaded_at)
             VALUES (82, 'CHG-WF-001', 'CHG-WF-001_beef.txt', 'gone.txt', 1)"
        );

        $this->requestPage(
            'course-changes/controller.php',
            [],
            [
                'csrf_token' => 'wf-csrf',
                'action' => 'update',
                'changeid' => 'CHG-WF-001',
                'category' => 'Content Update',
                'description' => 'Original description',
                'scope' => 'Minor',
                'approval_status' => 'Not Required',
                'progress' => 'Not Started',
                'remove_files' => ['82'],
            ],
            [],
            ['csrf_token' => 'wf-csrf']
        );

        $entry = $this->db->query(
            "SELECT previous_value FROM courses_changes_timeline
             WHERE changeid = 'CHG-WF-001' AND field = 'file_removed'"
        )->fetchColumn();
        $this->assertSame('gone.txt', $entry);
    }

    /** Not ticking anything must leave the attachments alone. */
    public function testSavingWithoutTickingRemoveKeepsAttachments(): void
    {
        $this->db->exec(
            "INSERT INTO courses_changes_files (id, changeid, filename, original_filename, uploaded_at)
             VALUES (83, 'CHG-WF-001', 'CHG-WF-001_keep.txt', 'keep.txt', 1)"
        );

        $this->requestPage(
            'course-changes/controller.php',
            [],
            [
                'csrf_token' => 'wf-csrf',
                'action' => 'update',
                'changeid' => 'CHG-WF-001',
                'category' => 'Content Update',
                'description' => 'Edited description',
                'scope' => 'Minor',
                'approval_status' => 'Not Required',
                'progress' => 'Not Started',
            ],
            [],
            ['csrf_token' => 'wf-csrf']
        );

        $this->assertSame(
            1,
            (int) $this->db->query("SELECT COUNT(*) FROM courses_changes_files WHERE id = 83")->fetchColumn()
        );
    }

    /**
     * A file id from a different change request must not be deletable by
     * forging remove_files[] on a request the user can edit.
     */
    public function testCannotRemoveAnotherRequestsAttachment(): void
    {
        $this->db->exec("
            INSERT INTO courses_changes (changeid, courseid, category, description, scope, progress, created_by_id, date_created, date_modified)
            VALUES ('CHG-WF-002', 'COURSE001', 'Content Update', 'Other', 'Minor', 'Not Started', 1, 1, 1)
        ");
        $this->db->exec(
            "INSERT INTO courses_changes_files (id, changeid, filename, original_filename, uploaded_at)
             VALUES (84, 'CHG-WF-002', 'CHG-WF-002_other.txt', 'other.txt', 1)"
        );

        $this->requestPage(
            'course-changes/controller.php',
            [],
            [
                'csrf_token' => 'wf-csrf',
                'action' => 'update',
                'changeid' => 'CHG-WF-001',
                'category' => 'Content Update',
                'description' => 'Original description',
                'scope' => 'Minor',
                'approval_status' => 'Not Required',
                'progress' => 'Not Started',
                'remove_files' => ['84'],
            ],
            [],
            ['csrf_token' => 'wf-csrf']
        );

        $this->assertSame(
            1,
            (int) $this->db->query("SELECT COUNT(*) FROM courses_changes_files WHERE id = 84")->fetchColumn(),
            'a forged file id from another request must not be deleted'
        );
    }

    // ── #440: a bad attachment must not discard the user's work ──────

    /**
     * The nastiest part of #440. processFiles() threw from inside the open
     * transaction, so attaching a .msg rolled back the description, links and
     * comment the user had just written — and told them only "File type not
     * allowed". The edit must now survive, with the skipped file reported.
     */
    public function testUnsupportedAttachmentDoesNotDiscardTheEdit(): void
    {
        $badFile = sys_get_temp_dir() . '/lsapp-wf-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($badFile, "<?php echo 'nope';");

        try {
            $response = $this->requestPage(
                'course-changes/controller.php',
                [],
                [
                    'csrf_token' => 'wf-csrf',
                    'action' => 'update',
                    'changeid' => 'CHG-WF-001',
                    'category' => 'Content Update',
                    'description' => 'Description the user typed and must not lose',
                    'scope' => 'Minor',
                    'approval_status' => 'Not Required',
                    'progress' => 'Not Started',
                ],
                [],
                ['csrf_token' => 'wf-csrf'],
                [],
                null,
                null,
                [
                    'uploaded_files' => [
                        'name' => ['payload.php'],
                        'tmp_name' => [$badFile],
                        'size' => [filesize($badFile)],
                        'error' => [UPLOAD_ERR_OK],
                        'type' => ['application/x-php'],
                    ],
                ]
            );

            $description = $this->db->query(
                "SELECT description FROM courses_changes WHERE changeid = 'CHG-WF-001'"
            )->fetchColumn();
            $this->assertSame(
                'Description the user typed and must not lose',
                $description,
                'the edit must be saved even though an attachment was rejected'
            );

            $this->assertSame(
                0,
                (int) $this->db->query("SELECT COUNT(*) FROM courses_changes_files WHERE changeid = 'CHG-WF-001'")->fetchColumn(),
                'the rejected file must not be stored'
            );

            $this->assertStringContainsString(
                'skipped',
                (string) ($response['session']['error'] ?? ''),
                'the user must be told which attachment did not make it'
            );
        } finally {
            @unlink($badFile);
        }
    }
}
