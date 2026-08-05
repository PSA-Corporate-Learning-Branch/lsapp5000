<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * The bulk class-date request flow: Review & submit → read-only summary →
 * Confirm → completion summary. Blocking validation (e.g. past dates) bounces back
 * to the editable form with values preserved and nothing inserted; a successful
 * confirm inserts the requests and emails the requestor a confirmation.
 */
class ClassBulkRequestFlowTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    private function requestedCount(): int
    {
        return (int) $this->db->query(
            "SELECT COUNT(*) FROM classes WHERE course_id = 'COURSE001' AND status = 'Requested'"
        )->fetchColumn();
    }

    public function testPastDateBouncesToEditWithErrorAndNoInsert(): void
    {
        $past = date('Y-m-d', strtotime('-3 days'));

        $review = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            ['csrf_token' => 'bi-csrf', 'action' => 'review', 'StartDate' => [$past], 'RowKey' => ['1']],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'bi-csrf']
        );

        // Nothing is created; the draft carries the validation error.
        $this->assertSame(0, $this->requestedCount(), 'a past date must not create any class');
        $session = $review['session'] ?? [];
        $this->assertArrayHasKey('bulk_insert_draft', $session);
        $this->assertNotEmpty($session['bulk_insert_draft']['errors'] ?? []);

        // The edit stage surfaces the error and preserves the entered date.
        $edit = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001', 'stage' => 'edit'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            $session
        );
        $this->assertSame(200, $edit['status']);
        $this->assertStringContainsString('in the past', $edit['body']);
        $this->assertStringContainsString($past, $edit['body'], 'the entered date is preserved for editing');
    }

    public function testReviewSummaryThenConfirmInsertsEmailsAndShowsSummary(): void
    {
        $d1 = date('Y-m-d', strtotime('+21 days'));

        // Phase 1 — review.
        $review = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            [
                'csrf_token' => 'bi-csrf',
                'action' => 'review',
                'StartDate' => [$d1],
                'RowKey' => ['1'],
                'RequestNotes' => ['Please schedule this one'],
                'Facilitating' => ['1' => ['3']],
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'bi-csrf']
        );
        $session = $review['session'] ?? [];
        $this->assertArrayHasKey('bulk_insert_draft', $session);
        $this->assertSame(0, $this->requestedCount(), 'review must not create anything yet');

        // The review page renders a read-only summary with the resolved facilitator.
        $reviewPage = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001', 'stage' => 'review'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            $session
        );
        $this->assertSame(200, $reviewPage['status']);
        $this->assertStringContainsString('Confirm', $reviewPage['body']);
        $this->assertStringContainsString('name="action" value="commit"', $reviewPage['body']);
        $this->assertStringContainsString('Test User 3', $reviewPage['body'], 'facilitator name resolved for the summary');

        // Phase 2 — commit (echoing the draft nonce the review page carried).
        $nonce = $session['bulk_insert_draft']['nonce'] ?? '';
        $commit = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            ['csrf_token' => 'bi-csrf', 'action' => 'commit', 'draft_nonce' => $nonce],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            $session
        );
        $this->assertContains($commit['status'], [302, 303]);
        $this->assertSame(1, $this->requestedCount(), 'confirm creates exactly the requested class');

        // A single confirmation email is queued to the requestor (TEST002).
        $queued = $this->db->query(
            "SELECT recipient_email, subject FROM email_queue"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $this->assertCount(1, $queued, 'only the active requestor template fires (LST template is dormant)');
        $this->assertSame('test2@example.com', $queued[0]['recipient_email']);
        $this->assertStringContainsString('Test Course 1', $queued[0]['subject']);

        // The draft is cleared and a result is stashed for the completion view.
        $commitSession = $commit['session'] ?? [];
        $this->assertArrayNotHasKey('bulk_insert_draft', $commitSession);
        $this->assertArrayHasKey('bulk_insert_result', $commitSession);

        // The done stage shows the completion summary mentioning the LST.
        $done = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001', 'stage' => 'done'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            $commitSession
        );
        $this->assertSame(200, $done['status']);
        $this->assertStringContainsString('Learning Support Team', $done['body']);
        $this->assertStringContainsString('1 class date requested', $done['body']);
    }

    public function testCommitWithoutDraftRedirectsWithoutInserting(): void
    {
        // A stray commit (no draft in session) must not create anything.
        $commit = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            ['csrf_token' => 'bi-csrf', 'action' => 'commit'],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'bi-csrf']
        );
        $this->assertContains($commit['status'], [302, 303]);
        $this->assertSame(0, $this->requestedCount());
    }

    public function testCommitReValidatesDraftAndBlocksInvalidRows(): void
    {
        // The safety property of the two-phase design: commit re-validates the
        // stashed draft and refuses to insert even if a stale/tampered draft with
        // an invalid (past) date reaches it directly.
        $past = date('Y-m-d', strtotime('-10 days'));
        $session = [
            'csrf_token' => 'bi-csrf',
            'bulk_insert_draft' => [
                'course_id' => 'COURSE001',
                'rows' => [[
                    'row_key' => '1',
                    'start_date' => $past,
                    'start_time' => '08:30',
                    'end_time' => '16:30',
                    'min_enroll' => 5,
                    'max_enroll' => 20,
                    'dedicated' => 'ELM',
                    'webinar_link' => '',
                    'venue_city' => '',
                    'notes' => 'tampered',
                    'facilitators' => [],
                ]],
                'errors' => [],
                'nonce' => 'test-nonce',
            ],
        ];

        $commit = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            ['csrf_token' => 'bi-csrf', 'action' => 'commit', 'draft_nonce' => 'test-nonce'],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            $session
        );
        $this->assertContains($commit['status'], [302, 303]);
        $this->assertSame(0, $this->requestedCount(), 'commit must re-validate and reject a past-dated draft');
    }

    public function testStaleDraftNonceIsRejected(): void
    {
        // A confirm carrying a nonce that no longer matches the current draft (e.g.
        // a second tab re-submitted for this course) must not commit.
        $d1 = date('Y-m-d', strtotime('+21 days'));
        $review = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            ['csrf_token' => 'bi-csrf', 'action' => 'review', 'StartDate' => [$d1], 'RowKey' => ['1']],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'bi-csrf']
        );
        $session = $review['session'] ?? [];

        $commit = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            ['csrf_token' => 'bi-csrf', 'action' => 'commit', 'draft_nonce' => 'stale-wrong-nonce'],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            $session
        );
        $this->assertContains($commit['status'], [302, 303]);
        $this->assertSame(0, $this->requestedCount(), 'a mismatched draft nonce must fail closed');
    }

    public function testElearningDoesNotRequireOnlineLink(): void
    {
        // Self-paced eLearning courses must not force a required link (regression):
        // the field is not marked required, and a blank-link submit passes review.
        $this->db->exec("UPDATE courses SET delivery_method_id = 6 WHERE course_id = 'COURSE001'");
        $d1 = date('Y-m-d', strtotime('+21 days'));

        $render = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );
        $this->assertSame(200, $render['status']);
        // The link field for a self-paced course is optional (no HTML required attr).
        $this->assertStringNotContainsString('name="WebinarLink[]" value="" required', $render['body']);

        $review = $this->requestPage(
            'class-bulk-insert.php',
            ['courseid' => 'COURSE001'],
            ['csrf_token' => 'bi-csrf', 'action' => 'review', 'StartDate' => [$d1], 'RowKey' => ['1'], 'WebinarLink' => ['']],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'bi-csrf']
        );
        $session = $review['session'] ?? [];
        $this->assertArrayHasKey('bulk_insert_draft', $session);
        $this->assertEmpty($session['bulk_insert_draft']['errors'] ?? ['x'], 'eLearning blank link must pass review');
    }
}
