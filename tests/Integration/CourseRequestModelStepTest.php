<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Smoke-renders the new Model step (7) and the renumbered Review step (8) of the
 * course request wizard.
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
        $response = $this->requestPage('course_request.php', ['step' => '7'], [], ['REMOTE_USER' => 'IDIR\\TEST002']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('name="course_model"', $response['body']);
        $this->assertStringContainsString('Cohort / Facilitated', $response['body']);
        $this->assertStringContainsString('Resource / Public', $response['body']);
        // The stepper should now show 8 steps including Model.
        $this->assertStringContainsString('Model', $response['body']);
    }

    public function testReviewStepShowsChosenModel(): void
    {
        $session = ['course_request_draft' => [
            'course_name' => 'Sample Course',
            'course_short' => 'SC',
            'course_description' => 'Desc',
            'course_model' => 'cohort',
        ]];
        $response = $this->requestPage('course_request.php', ['step' => '8'], [], ['REMOTE_USER' => 'IDIR\\TEST002'], $session);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('Course Model', $response['body']);
        $this->assertStringContainsString('Cohort / Facilitated', $response['body']);
    }
}
