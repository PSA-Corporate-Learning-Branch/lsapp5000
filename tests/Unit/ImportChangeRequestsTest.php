<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDOException;

require_once dirname(__DIR__, 2) . '/tools/import_change_requests.php';

/**
 * Covers the legacy change-request JSON importer:
 *
 * - courses_changes.approval_status CHECK accepts every value the legacy app
 *   can write (including 'Denied') and still rejects unknown values.
 * - normalizeApprovalStatus() canonicalizes legacy/new-UI variants
 *   ('Pending Approval' → 'Pending', 'Rejected' → 'Denied').
 * - importChangeRequests() normalizes on both insert and update paths, and a
 *   single bad file is skipped with a recorded error instead of rolling back
 *   the whole import.
 */
class ImportChangeRequestsTest extends TestCase
{
    private string $jsonDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->jsonDir = dirname(__DIR__) . '/tmp/change-requests-' . bin2hex(random_bytes(6)) . '/';
        mkdir($this->jsonDir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->jsonDir . '*.json') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->jsonDir)) {
            rmdir($this->jsonDir);
        }
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function writeRequestFile(string $changeid, array $overrides = []): void
    {
        $data = array_merge([
            'changeid' => $changeid,
            'courseid' => 'COURSE001',
            'category' => 'General Update',
            'description' => 'Test change request',
            'scope' => 'Minor',
            'progress' => 'Not Started',
            'approval_status' => 'Pending',
            'date_created' => 1700000000,
            'date_modified' => 1700000000,
        ], $overrides);

        file_put_contents($this->jsonDir . "course-test-change-{$changeid}.json", json_encode($data));
    }

    /**
     * @return array{total_files: int, imported: int, skipped: int, errors: string[], timeline_entries: int, files_recorded: int}
     */
    private function runImport(): array
    {
        ob_start();
        try {
            return importChangeRequests($this->db, $this->jsonDir);
        } finally {
            ob_end_clean();
        }
    }

    private function fetchApprovalStatus(string $changeid): mixed
    {
        $stmt = $this->db->prepare("SELECT approval_status FROM courses_changes WHERE changeid = ?");
        $stmt->execute([$changeid]);
        $row = $stmt->fetch();
        $this->assertNotFalse($row, "Expected courses_changes row for $changeid");
        return $row['approval_status'];
    }

    // ---- Schema: CHECK constraint ----

    /**
     * @dataProvider validApprovalStatusProvider
     */
    public function testCheckConstraintAcceptsValidApprovalStatuses(?string $status): void
    {
        $changeid = 'CHGCHECK-' . bin2hex(random_bytes(4));
        $stmt = $this->db->prepare(
            "INSERT INTO courses_changes (changeid, courseid, category, approval_status) VALUES (?, 'COURSE001', 'General Update', ?)"
        );
        $stmt->execute([$changeid, $status]);

        $this->assertSame($status, $this->fetchApprovalStatus($changeid));
    }

    public static function validApprovalStatusProvider(): array
    {
        return [
            'Pending' => ['Pending'],
            'Approved' => ['Approved'],
            'On Hold' => ['On Hold'],
            'Not Required' => ['Not Required'],
            'Denied' => ['Denied'],
            'empty string' => [''],
            'NULL' => [null],
        ];
    }

    public function testCheckConstraintRejectsUnknownApprovalStatus(): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO courses_changes (changeid, courseid, category, approval_status) VALUES ('CHGCHECK-BAD', 'COURSE001', 'General Update', ?)"
        );

        $this->expectException(PDOException::class);
        $this->expectExceptionMessageMatches('/CHECK constraint failed/i');

        $stmt->execute(['Rejected']);
    }

    // ---- normalizeApprovalStatus() ----

    /**
     * @dataProvider normalizeProvider
     */
    public function testNormalizeApprovalStatus(?string $input, ?string $expected): void
    {
        $this->assertSame($expected, normalizeApprovalStatus($input));
    }

    public static function normalizeProvider(): array
    {
        return [
            'null passes through' => [null, null],
            'empty string passes through' => ['', ''],
            'whitespace-only collapses to empty' => ['   ', ''],
            'Pending passes through' => ['Pending', 'Pending'],
            'Approved passes through' => ['Approved', 'Approved'],
            'On Hold passes through' => ['On Hold', 'On Hold'],
            'Not Required passes through' => ['Not Required', 'Not Required'],
            'Denied passes through' => ['Denied', 'Denied'],
            'new-UI Pending Approval maps to Pending' => ['Pending Approval', 'Pending'],
            'legacy Rejected maps to Denied' => ['Rejected', 'Denied'],
            'surrounding whitespace is trimmed' => ['  Approved  ', 'Approved'],
            'case drift is canonicalized' => ['denied', 'Denied'],
            'unknown value becomes null' => ['Bananas', null],
        ];
    }

    // ---- importChangeRequests(): normalization ----

    public function testImportStoresDeniedApprovalStatus(): void
    {
        $this->writeRequestFile('1001', ['approval_status' => 'Denied']);

        $results = $this->runImport();

        $this->assertSame(1, $results['imported']);
        $this->assertSame([], $results['errors']);
        $this->assertSame('Denied', $this->fetchApprovalStatus('CHG1001'));
    }

    public function testImportNormalizesPendingApprovalAndRejected(): void
    {
        $this->writeRequestFile('1002', ['approval_status' => 'Pending Approval']);
        $this->writeRequestFile('1003', ['approval_status' => 'Rejected']);

        $results = $this->runImport();

        $this->assertSame(2, $results['imported']);
        $this->assertSame('Pending', $this->fetchApprovalStatus('CHG1002'));
        $this->assertSame('Denied', $this->fetchApprovalStatus('CHG1003'));
    }

    public function testImportStoresUnknownApprovalStatusAsNullWithWarning(): void
    {
        $this->writeRequestFile('1004', ['approval_status' => 'Bananas']);

        $results = $this->runImport();

        $this->assertSame(1, $results['imported']);
        $this->assertNull($this->fetchApprovalStatus('CHG1004'));

        $warnings = array_filter(
            $results['errors'],
            fn (string $e) => str_contains($e, 'Bananas') && str_contains($e, 'course-test-change-1004.json')
        );
        $this->assertNotEmpty($warnings, 'Expected a warning naming the file and the unknown value');
    }

    public function testImportNormalizesOnUpdatePath(): void
    {
        $this->writeRequestFile('1005', ['approval_status' => 'Pending']);
        $this->runImport();
        $this->assertSame('Pending', $this->fetchApprovalStatus('CHG1005'));

        // Re-import the same changeid with a legacy variant — exercises UPDATE.
        $this->writeRequestFile('1005', ['approval_status' => 'Rejected']);
        $results = $this->runImport();

        $this->assertSame(1, $results['imported']);
        $this->assertSame('Denied', $this->fetchApprovalStatus('CHG1005'));
    }

    // ---- importChangeRequests(): per-file fault tolerance ----

    public function testBadFileIsSkippedWithoutRollingBackOtherImports(): void
    {
        $this->writeRequestFile('2001', ['approval_status' => 'Approved']);
        // Violates the progress CHECK constraint — insert for this file throws.
        $this->writeRequestFile('2002', ['progress' => 'Wontfix']);
        $this->writeRequestFile('2003', ['approval_status' => 'On Hold']);

        $results = $this->runImport();

        $this->assertSame(2, $results['imported']);
        $this->assertSame(1, $results['skipped']);
        $this->assertSame('Approved', $this->fetchApprovalStatus('CHG2001'));
        $this->assertSame('On Hold', $this->fetchApprovalStatus('CHG2003'));

        $count = $this->db->query("SELECT COUNT(*) FROM courses_changes WHERE changeid = 'CHG2002'")->fetchColumn();
        $this->assertSame(0, (int)$count, 'The bad file must not leave a partial row behind');

        $fileErrors = array_filter(
            $results['errors'],
            fn (string $e) => str_contains($e, 'course-test-change-2002.json')
        );
        $this->assertNotEmpty($fileErrors, 'Expected an error naming the failed file');
    }

    public function testBadUpdateFileLeavesExistingRowUntouched(): void
    {
        $this->writeRequestFile('2004', [
            'approval_status' => 'Approved',
            'progress' => 'In Progress',
            'timeline' => [
                ['field' => 'progress', 'previous_value' => 'Not Started', 'new_value' => 'In Progress', 'changed_at' => 1700000001],
            ],
        ]);
        $this->assertSame(1, $this->runImport()['imported']);

        // Re-import the same changeid with a value that violates the progress
        // CHECK — the update must fail, be recorded, and leave the row as-is.
        $this->writeRequestFile('2004', ['approval_status' => 'On Hold', 'progress' => 'Wontfix']);
        $results = $this->runImport();

        $this->assertSame(0, $results['imported']);
        $this->assertSame(1, $results['skipped']);
        $this->assertNotEmpty($results['errors']);

        $row = $this->db->query("SELECT approval_status, progress FROM courses_changes WHERE changeid = 'CHG2004'")->fetch();
        $this->assertSame('Approved', $row['approval_status']);
        $this->assertSame('In Progress', $row['progress']);

        $timeline = $this->db->query("SELECT COUNT(*) FROM courses_changes_timeline WHERE changeid = 'CHG2004'")->fetchColumn();
        $this->assertSame(1, (int)$timeline, 'Existing timeline rows must survive a failed update');
    }

    /**
     * Legacy JSON carried comments as field='comment' timeline entries. The
     * importer must route them into the dedicated comments table (not the
     * timeline), keep non-comment events in the timeline, and be idempotent on
     * re-import. (#106)
     */
    public function testImportRoutesCommentEntriesToCommentsTable(): void
    {
        $this->writeRequestFile('3001', [
            'timeline' => [
                ['field' => 'progress', 'previous_value' => 'Not Started', 'new_value' => 'In Progress', 'changed_at' => 1700000001],
                ['field' => 'comment', 'previous_value' => null, 'new_value' => 'Legacy comment text', 'changed_by' => 'TEST001', 'changed_at' => 1700000002],
            ],
        ]);

        $this->assertSame(1, $this->runImport()['imported']);

        // The comment landed in courses_changes_comments, NOT the timeline.
        $comment = $this->db->query(
            "SELECT comment, created_by_id FROM courses_changes_comments WHERE changeid = 'CHG3001'"
        )->fetch();
        $this->assertSame('Legacy comment text', $comment['comment'] ?? null);
        $this->assertSame(1, (int) ($comment['created_by_id'] ?? 0));

        $timelineComment = $this->db->query(
            "SELECT COUNT(*) FROM courses_changes_timeline WHERE changeid = 'CHG3001' AND field = 'comment'"
        )->fetchColumn();
        $this->assertSame(0, (int) $timelineComment, 'Comments must not be materialized in the timeline');

        // The non-comment event still populates the timeline.
        $timelineProgress = $this->db->query(
            "SELECT COUNT(*) FROM courses_changes_timeline WHERE changeid = 'CHG3001' AND field = 'progress'"
        )->fetchColumn();
        $this->assertSame(1, (int) $timelineProgress);

        // Re-import is idempotent: no duplicate comment, no re-materialized timeline row.
        $this->runImport();
        $commentCount = $this->db->query(
            "SELECT COUNT(*) FROM courses_changes_comments WHERE changeid = 'CHG3001'"
        )->fetchColumn();
        $this->assertSame(1, (int) $commentCount, 'Re-import must not duplicate the comment');
    }
}
