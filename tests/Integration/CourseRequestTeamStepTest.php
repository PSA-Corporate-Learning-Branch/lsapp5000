<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Step 5 (Team) of the course-request wizard: the person dropdowns are now the
 * unified people-picker (one per row, embedded so the wizard's own Next button
 * submits), each row paired with a role select. The picker submits a people.id,
 * which the wizard carries in the draft and the review step maps back to a name. (#108)
 */
class CourseRequestTeamStepTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testTeamStepRendersEmbeddedPickerRows(): void
    {
        $response = $this->requestPage('course_request.php', ['step' => '5'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertPageRenders($response);
        $body = $response['body'];

        // Per-row people-picker, embedded (no auto-submit; the wizard owns the submit).
        $this->assertStringContainsString('<people-picker', $body);
        $this->assertStringContainsString('name="team_members[]"', $body);
        $this->assertStringContainsString('data-autosubmit="off"', $body);
        // Option values are people.id, not idir.
        $this->assertStringContainsString('<option value="2">Test User 2', $body);
        $this->assertStringNotContainsString('value="TEST002"', $body);
        // Role select + the two recommended default roles.
        $this->assertStringContainsString('name="team_roles[]"', $body);
        $this->assertStringContainsString('Course Steward', $body);
        $this->assertStringContainsString('Developer', $body);
        // The "Add another" template clones a pristine row.
        $this->assertStringContainsString('id="team-member-row-template"', $body);
    }

    public function testTeamStepStoresPeopleIdTokensInDraft(): void
    {
        $response = $this->requestPage(
            'course_request.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'current_step' => '5',
                'team_members' => ['2', '3'],
                'team_roles' => ['Course Steward', 'Developer'],
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf', 'course_request_draft' => ['course_name' => 'X', 'course_short' => 'X']]
        );

        $draft = $response['session']['course_request_draft'] ?? [];
        $this->assertSame(['2', '3'], $draft['team_members'] ?? null);
        $this->assertSame(['Course Steward', 'Developer'], $draft['team_roles'] ?? null);
    }

    public function testReviewStepMapsPeopleIdTokensToNames(): void
    {
        $session = ['course_request_draft' => [
            'course_name' => 'Sample Course',
            'course_short' => 'SC',
            'course_description' => 'Desc',
            'completion_model' => 'cohort',
            'team_members' => ['2'],
            'team_roles' => ['Course Steward'],
        ]];
        $response = $this->requestPage('course_request.php', ['step' => '7'], [], ['REMOTE_USER' => 'IDIR\\TEST002'], $session);
        $this->assertPageRenders($response);

        // The review shows the assignee's display name (mapped from people.id 2),
        // not the raw token, alongside the role.
        $this->assertStringContainsString('Test User 2', $response['body']);
        $this->assertStringContainsString('Course Steward', $response['body']);
    }
}
