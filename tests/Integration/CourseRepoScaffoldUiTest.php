<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * UI wiring for Phase B repo scaffolding:
 *   - course_request.php Classification step (2) records the completion model and
 *     hosting platforms; on submit (step 7) the wizard auto-enqueues a `pending`
 *     scaffold job unless the requester supplied an existing repository URL.
 *   - course_edit.php admin controls enqueue a pending job, promote a deferred
 *     one, and surface the awaiting-approval prompt.
 *
 * The service layer itself is unit-tested in CourseRepoScaffoldServiceTest; these
 * assert the pages reach those services and persist the expected job rows.
 */
class CourseRepoScaffoldUiTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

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

    public function testStep2NoLongerRendersRepoOptInCheckbox(): void
    {
        $response = $this->requestPage('course_request.php', ['step' => '2'], [], ['REMOTE_USER' => 'IDIR\\TEST001']);
        $this->assertPageRenders($response);
        // Positive control: the Classification step rendered its completion-model radios.
        $this->assertStringContainsString('name="completion_model"', $response['body']);
        // The repo opt-in checkbox is gone — a repo is auto-scaffolded on submit instead.
        $this->assertStringNotContainsString('name="repo_requested"', $response['body']);
    }

    public function testStep2StoresCompletionModelAndHostingInDraft(): void
    {
        // The Classification step carries the completion model and hosting platforms
        // alongside the required topic/audience/delivery selects, so post valid ones
        // too or the step-2 validation redirects before the draft is persisted.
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
                'hosting_platforms' => ['1'],
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf', 'course_request_draft' => ['course_name' => 'X', 'course_short' => 'X']]
        );
        $this->assertNull($response['error'] ?? null);
        $this->assertSame('simple', $response['session']['course_request_draft']['completion_model'] ?? null);
        $this->assertSame(['1'], $response['session']['course_request_draft']['hosting_platforms'] ?? null);
    }

    public function testStep2PreservesModelOnValidationFailure(): void
    {
        // Missing required taxonomy re-renders step 2 with an error, but the model
        // pick must survive the redirect — the draft is persisted before the
        // early-exit guard, just like every other field repopulates.
        $response = $this->requestPage(
            'course_request.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'current_step' => '2',
                // topic_id / audience_id / delivery_method_id deliberately omitted
                'completion_model' => 'cohort',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf', 'course_request_draft' => ['course_name' => 'X', 'course_short' => 'X']]
        );
        $this->assertNull($response['error'] ?? null);
        // Validation fired ...
        $this->assertStringContainsString('required', (string)($response['session']['error'] ?? ''));
        // ... yet the just-made model choice was preserved, not reverted.
        $this->assertSame('cohort', $response['session']['course_request_draft']['completion_model'] ?? null);
    }

    public function testSubmitEnqueuesPendingScaffoldWhenNoRepoUrl(): void
    {
        // No repository URL supplied → the wizard auto-scaffolds a repo on submit,
        // queued as a `pending` job that runs without an admin-approval gate.
        $session = [
            'csrf_token' => 'valid-csrf',
            'course_request_draft' => $this->draft([
                'course_name' => 'Brand New Course',
                'course_short' => 'BNC',
                'course_description' => 'Desc',
                'completion_model' => 'simple',
                // repository_url is blank (draft() default) → auto-scaffold.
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
        $this->assertNotFalse($job, 'a scaffold job should be auto-enqueued on submit');
        $this->assertSame('pending', $job['status']);
        $this->assertSame('Brand New Course', $job['course_name']);
        $this->assertSame('TEST001', $job['requested_by']);
    }

    public function testSubmitDoesNotEnqueueWhenRepoUrlProvided(): void
    {
        // An existing repository URL means there is nothing to scaffold.
        $session = [
            'csrf_token' => 'valid-csrf',
            'course_request_draft' => $this->draft([
                'course_name' => 'Has Repo Course',
                'course_short' => 'HRC',
                'completion_model' => 'simple',
                'repository_url' => 'https://github.com/org/existing-repo',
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
