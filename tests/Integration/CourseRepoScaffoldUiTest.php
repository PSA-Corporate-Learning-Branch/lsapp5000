<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * UI wiring for Phase B repo scaffolding:
 *   - course_request.php Taxonomies step (2) records the model + repo opt-in and,
 *     on submit (step 7), enqueues a deferred (awaiting_approval) scaffold job.
 *   - course_edit.php admin controls enqueue a pending job, promote a deferred
 *     one, and surface the awaiting-approval prompt.
 *
 * The service layer itself is unit-tested in CourseRepoScaffoldServiceTest; these
 * assert the pages reach those services and persist the expected job rows.
 */
class CourseRepoScaffoldUiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    /** @return array<string,string> */
    private function admin(): array
    {
        return ['REMOTE_USER' => 'IDIR\\TEST002']; // role_level 2 in the fixture
    }

    /**
     * A submit-ready draft: the wizard's earlier steps populate every key the
     * final INSERT reads, so include the blank-but-present ones a real run carries.
     * (Content folder/source are deliberately omitted — the wizard no longer
     * collects them, so the INSERT must tolerate their absence.)
     *
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    private function draft(array $overrides): array
    {
        return array_merge([
            'effective_date' => '',
            'repository_url' => '',
            'elm_course_id' => '',
            'chefs_form_id' => '',
        ], $overrides);
    }

    private function scaffoldJobCount(): int
    {
        return (int)$this->db->query(
            "SELECT COUNT(*) FROM course_repo_conversion_jobs WHERE job_type = 'scaffold'"
        )->fetchColumn();
    }

    // --- course_request.php (wizard) ----------------------------------------

    public function testStep2RendersRepoOptInCheckbox(): void
    {
        $response = $this->requestPage('course_request.php', ['step' => '2'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('name="repo_requested"', $response['body']);
    }

    public function testStep2StoresRepoOptInInDraft(): void
    {
        // The Taxonomies step now carries the model + repo opt-in alongside the
        // required topic/audience/delivery selects, so post valid ones too or the
        // step-2 validation redirects before the draft is persisted.
        $response = $this->requestPage(
            'course_request.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'current_step' => '2',
                'topic_id' => '1',
                'audience_id' => '1',
                'delivery_method_id' => '1',
                'completion_model' => 'simple',
                'repo_requested' => '1',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf', 'course_request_draft' => ['course_name' => 'X', 'course_short' => 'X']]
        );
        $this->assertNull($response['error'] ?? null);
        $this->assertSame(1, $response['session']['course_request_draft']['repo_requested'] ?? null);
        $this->assertSame('simple', $response['session']['course_request_draft']['completion_model'] ?? null);
    }

    public function testStep2PreservesModelAndRepoOptInOnValidationFailure(): void
    {
        // Missing required taxonomy re-renders step 2 with an error, but the model
        // pick and repo opt-in must survive the redirect — the draft is persisted
        // before the early-exit guard, just like every other field repopulates.
        $response = $this->requestPage(
            'course_request.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'current_step' => '2',
                // topic_id / audience_id / delivery_method_id deliberately omitted
                'completion_model' => 'cohort',
                'repo_requested' => '1',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf', 'course_request_draft' => ['course_name' => 'X', 'course_short' => 'X']]
        );
        $this->assertNull($response['error'] ?? null);
        // Validation fired ...
        $this->assertStringContainsString('required', (string)($response['session']['error'] ?? ''));
        // ... yet the just-made model + repo choices were preserved, not reverted.
        $this->assertSame('cohort', $response['session']['course_request_draft']['completion_model'] ?? null);
        $this->assertSame(1, $response['session']['course_request_draft']['repo_requested'] ?? null);
    }

    public function testSubmitEnqueuesAwaitingApprovalJobWhenOptedIn(): void
    {
        $session = [
            'csrf_token' => 'valid-csrf',
            'course_request_draft' => $this->draft([
                'course_name' => 'Brand New Course',
                'course_short' => 'BNC',
                'course_description' => 'Desc',
                'completion_model' => 'simple',
                'repo_requested' => 1,
            ]),
        ];
        $response = $this->requestPage(
            'course_request.php',
            [],
            ['csrf_token' => 'valid-csrf', 'current_step' => '7'],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            $session
        );
        $this->assertNull($response['error'] ?? null);

        $job = $this->db->query(
            "SELECT j.status, j.job_type, j.requested_by, c.course_name
               FROM course_repo_conversion_jobs j
               JOIN courses c ON c.course_id = j.course_id
              WHERE j.job_type = 'scaffold'"
        )->fetch();
        $this->assertNotFalse($job, 'a scaffold job should be enqueued on submit');
        $this->assertSame('awaiting_approval', $job['status']);
        $this->assertSame('Brand New Course', $job['course_name']);
        $this->assertSame('TEST001', $job['requested_by']);
    }

    public function testSubmitDoesNotEnqueueWhenNotOptedIn(): void
    {
        $session = [
            'csrf_token' => 'valid-csrf',
            'course_request_draft' => $this->draft([
                'course_name' => 'No Repo Course',
                'course_short' => 'NRC',
                'completion_model' => 'simple',
                // repo_requested absent
            ]),
        ];
        $response = $this->requestPage(
            'course_request.php',
            [],
            ['csrf_token' => 'valid-csrf', 'current_step' => '7'],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            $session
        );
        $this->assertNull($response['error'] ?? null);
        $this->assertSame(0, $this->scaffoldJobCount());
    }

    // --- course_edit.php (admin controls) -----------------------------------

    public function testEditScaffoldActionEnqueuesPendingJob(): void
    {
        $this->db->exec("UPDATE courses SET completion_model = 'simple' WHERE course_id = 'COURSE001'");

        $response = $this->requestPage(
            'course_edit.php',
            ['id' => 'COURSE001'],
            ['csrf_token' => 'valid-csrf', 'repo_action' => 'scaffold_repo'],
            $this->admin(),
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertNull($response['error'] ?? null);

        $job = $this->db->query(
            "SELECT status, job_type, requested_by FROM course_repo_conversion_jobs WHERE course_id = 'COURSE001'"
        )->fetch();
        $this->assertNotFalse($job);
        $this->assertSame('pending', $job['status']);
        $this->assertSame('scaffold', $job['job_type']);
        $this->assertSame('TEST002', $job['requested_by']);
    }

    public function testEditRejectsScaffoldForModelWithoutTemplate(): void
    {
        // COURSE001 defaults to completion_model='undefined' (no repo_template).
        $response = $this->requestPage(
            'course_edit.php',
            ['id' => 'COURSE001'],
            ['csrf_token' => 'valid-csrf', 'repo_action' => 'scaffold_repo'],
            $this->admin(),
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertNull($response['error'] ?? null);
        $this->assertSame(0, $this->scaffoldJobCount());
        // The page flashes a warning rather than queuing a doomed job.
        $this->assertSame('warning', $response['session']['_flash']['type'] ?? null);
    }

    public function testEditPromoteActionPromotesDeferredJob(): void
    {
        $this->db->exec(
            "INSERT INTO course_repo_conversion_jobs (course_id, repo_name, job_type, status, requested_by)
             VALUES ('COURSE001', 'course001', 'scaffold', 'awaiting_approval', 'TEST001')"
        );
        $jobId = (int)$this->db->lastInsertId();

        $response = $this->requestPage(
            'course_edit.php',
            ['id' => 'COURSE001'],
            ['csrf_token' => 'valid-csrf', 'repo_action' => 'promote_scaffold', 'job_id' => (string)$jobId],
            $this->admin(),
            ['csrf_token' => 'valid-csrf']
        );
        $this->assertNull($response['error'] ?? null);
        $this->assertSame(
            'pending',
            $this->db->query("SELECT status FROM course_repo_conversion_jobs WHERE id = {$jobId}")->fetchColumn()
        );
    }

    public function testEditRendersAwaitingApprovalPrompt(): void
    {
        $this->db->exec(
            "INSERT INTO course_repo_conversion_jobs (course_id, repo_name, job_type, status, requested_by)
             VALUES ('COURSE001', 'course001', 'scaffold', 'awaiting_approval', 'TEST001')"
        );

        $response = $this->requestPage('course_edit.php', ['id' => 'COURSE001'], [], $this->admin());
        $this->assertPageRenders($response);
        $this->assertStringContainsString('The requester asked for a GitHub repository', $response['body']);
        $this->assertStringContainsString('Create repository now', $response['body']);
        $this->assertStringContainsString('promote_scaffold', $response['body']);
    }
}
