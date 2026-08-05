<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * scheduling/add-class.php's facilitators control is now the people-multi-picker,
 * rendered inside the #course-defaults htmx fragment so changing the course
 * re-renders the suggested facilitators server-side (replacing the old badge
 * picker + hidden-field JS). (#108)
 */
class SchedulingAddClassRenderTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->loadFixture('scheduling_data.sql');
    }

    public function testAddClassRendersFacilitatorMultiPicker(): void
    {
        $response = $this->requestPage(
            'scheduling/add-class.php',
            ['term_id' => '2'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002']
        );
        $this->assertContains($response['status'], [200, 302, 303]);
        if ($response['status'] === 200) {
            $this->assertStringContainsString('<people-multi', $response['body']);
            $this->assertStringContainsString('name="facilitators[]"', $response['body']);
            // The old badge picker is gone.
            $this->assertStringNotContainsString('id="add-facilitator"', $response['body']);
            $this->assertStringNotContainsString('id="facilitators-hidden"', $response['body']);
        }
    }

    public function testCourseDefaultsFragmentCarriesFacilitatorPicker(): void
    {
        // The htmx swap of #course-defaults now re-renders the facilitators picker.
        $response = $this->requestPage(
            'scheduling/add-class.php',
            ['term_id' => '2', 'course' => 'COURSE001'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST002', 'HTTP_HX_REQUEST' => 'true']
        );
        $this->assertContains($response['status'], [200, 302, 303]);
        if ($response['status'] === 200) {
            $this->assertStringContainsString('course-defaults', $response['body']);
            $this->assertStringContainsString('<people-multi', $response['body']);
            $this->assertStringContainsString('name="facilitators[]"', $response['body']);
        }
    }
}
