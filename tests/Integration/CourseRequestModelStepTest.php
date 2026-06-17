<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Smoke-renders the Model picker now folded into the Taxonomies step (2) and the
 * renumbered Review step (7) of the course request wizard.
 */
class CourseRequestModelStepTest extends TestCase
{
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
        // The model picker now lives under the Taxonomies step. Assert the body
        // legend specifically — a bare 'Completion Model' also matches the header's
        // 'Completion Models' nav link, which renders on every page.
        $this->assertStringContainsString('<legend class="form-label h6">Completion Model</legend>', $response['body']);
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
                ['url' => 'https://example.com/register', 'link_type_id' => 2],
                ['url' => 'https://example.com/plain', 'link_type_id' => null],
            ],
        ]];
        $response = $this->requestPage('course_request.php', ['step' => '7'], [], ['REMOTE_USER' => 'IDIR\\TEST002'], $session);
        $this->assertPageRenders($response);
        // No "Undefined array key" warning from the links loop.
        $this->assertNull($response['error'] ?? null);
        // The link type name is resolved from link_type_id and shown with its URL.
        $this->assertStringContainsString('Registration Link', $response['body']);
        $this->assertStringContainsString('https://example.com/register', $response['body']);
        // A typeless link still renders its URL.
        $this->assertStringContainsString('https://example.com/plain', $response['body']);
    }
}
