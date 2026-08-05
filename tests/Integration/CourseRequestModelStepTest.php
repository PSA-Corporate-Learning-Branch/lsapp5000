<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Smoke-renders the Model picker at the top of the Classification step (2) and the
 * Review step (7) of the course request wizard.
 */
class CourseRequestModelStepTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    public function testModelStepRendersOptions(): void
    {
        $response = $this->requestPage('course_request.php', ['step' => '2'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('name="completion_model"', $response['body']);
        $this->assertStringContainsString('Cohort / Facilitated', $response['body']);
        $this->assertStringContainsString('Resource / Public', $response['body']);
        // The model picker now lives at the top of the Classification step. Assert the
        // body legend specifically — a bare 'Completion Model' also matches the
        // header's 'Completion Models' nav link, which renders on every page.
        $this->assertStringContainsString('<legend class="form-label h6">Completion Model', $response['body']);
        // 'undefined' is not an offered choice in the wizard.
        $this->assertStringNotContainsString('value="undefined"', $response['body']);
    }

    public function testReviewStepShowsChosenModel(): void
    {
        $session = ['course_request_draft' => [
            'course_name' => 'Sample Course',
            'course_short' => 'SC',
            'course_description' => 'Desc',
            'completion_model' => 'cohort',
        ]];
        $response = $this->requestPage('course_request.php', ['step' => '7'], [], ['REMOTE_USER' => 'IDIR\\TEST002'], $session);
        $this->assertPageRenders($response);
        // Assert the review row's body markup, not a bare 'Completion Model' substring
        // (which the header's 'Completion Models' nav link satisfies on every page).
        $this->assertStringContainsString('<dt class="col-sm-4">Completion Model</dt>', $response['body']);
        $this->assertStringContainsString('Cohort / Facilitated', $response['body']);
    }

    public function testReviewStepRendersLinksWithTypeNames(): void
    {
        $session = ['course_request_draft' => [
            'course_name' => 'Sample Course',
            'course_short' => 'SC',
            'course_description' => 'Desc',
            'links' => [
                ['url' => 'https://example.com/eval', 'link_type_id' => 3],
                ['url' => 'https://example.com/plain', 'link_type_id' => null],
            ],
        ]];
        $response = $this->requestPage('course_request.php', ['step' => '7'], [], ['REMOTE_USER' => 'IDIR\\TEST002'], $session);
        $this->assertPageRenders($response);
        // No "Undefined array key" warning from the links loop.
        $this->assertNull($response['error'] ?? null);
        // The link type name is resolved from link_type_id and shown with its URL.
        $this->assertStringContainsString('Evaluations Link', $response['body']);
        $this->assertStringContainsString('https://example.com/eval', $response['body']);
        // A typeless link still renders its URL.
        $this->assertStringContainsString('https://example.com/plain', $response['body']);
    }

    /** A completion model is now required up front — 'undefined' is not accepted. */
    public function testStep2RequiresCompletionModel(): void
    {
        $response = $this->requestPage(
            'course_request.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'current_step' => '2',
                'topic_id' => '1',
                'audience_id' => '1',
                'delivery_method_id' => '1',
                // completion_model deliberately omitted
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf', 'course_request_draft' => ['course_name' => 'X', 'course_short' => 'X']]
        );
        $this->assertStringContainsStringIgnoringCase('completion model', (string)($response['session']['error'] ?? ''));
    }

    /** Explicitly submitting 'undefined' is rejected too. */
    public function testStep2RejectsUndefinedModel(): void
    {
        $response = $this->requestPage(
            'course_request.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'current_step' => '2',
                'topic_id' => '1',
                'audience_id' => '1',
                'delivery_method_id' => '1',
                'completion_model' => 'undefined',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf', 'course_request_draft' => ['course_name' => 'X', 'course_short' => 'X']]
        );
        $this->assertStringContainsStringIgnoringCase('completion model', (string)($response['session']['error'] ?? ''));
    }

    /** The Learning Partner is required on the Classification step. */
    public function testStep2RequiresLearningPartner(): void
    {
        $response = $this->requestPage(
            'course_request.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'current_step' => '2',
                'topic_id' => '1',
                'audience_id' => '1',
                'delivery_method_id' => '1',
                'completion_model' => 'cohort',
                // partner_id deliberately omitted
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf', 'course_request_draft' => ['course_name' => 'X', 'course_short' => 'X']]
        );
        $this->assertStringContainsStringIgnoringCase('learning partner', (string)($response['session']['error'] ?? ''));
    }

    /** "No registration" is rejected for any model other than Resource / Public. */
    public function testNoRegistrationRejectedForNonResourceModel(): void
    {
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
                'platform_id' => 'no-registration',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf', 'course_request_draft' => ['course_name' => 'X', 'course_short' => 'X']]
        );
        $this->assertStringContainsStringIgnoringCase('no registration', (string)($response['session']['error'] ?? ''));
    }

    /** "No registration" is accepted for the Resource / Public model and stored. */
    public function testNoRegistrationAcceptedForResourceModel(): void
    {
        $response = $this->requestPage(
            'course_request.php',
            [],
            [
                'csrf_token' => 'valid-csrf',
                'current_step' => '2',
                'topic_id' => '1',
                'audience_id' => '1',
                'delivery_method_id' => '1',
                'completion_model' => 'resource',
                'platform_id' => 'no-registration',
                'registration_link' => 'https://example.com/enrol',
                // Learning Partner is now required on the Classification step.
                'partner_id' => '59',
            ],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf', 'course_request_draft' => ['course_name' => 'X', 'course_short' => 'X']]
        );
        $this->assertNull($response['session']['error'] ?? null);
        $draft = $response['session']['course_request_draft'] ?? [];
        $this->assertSame('no-registration', $draft['platform_id'] ?? null);
        $this->assertSame('resource', $draft['completion_model'] ?? null);
        // Registration link is captured as a first-class field, not a course link.
        $this->assertSame('https://example.com/enrol', $draft['registration_link'] ?? null);
    }
}
