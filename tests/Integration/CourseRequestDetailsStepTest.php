<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Step 3 (Details) render behaviour of the course request wizard:
 *   - the GitHub Repository URL field is always shown (leave it blank to have a
 *     repo auto-created on submit);
 *   - hosting platforms moved to the Classification step (2), so they no longer
 *     render here — only Course Technologies remain;
 *   - the legacy Content Folder field has been removed entirely.
 */
class CourseRequestDetailsStepTest extends TestCase
{
    /** Renders pages in a subprocess, which needs a file-backed database (#387). */
    protected bool $usesFileDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
    }

    /**
     * @param array<string,mixed> $draftOverrides
     * @return array<string,mixed>
     */
    private function renderStep3(array $draftOverrides = []): array
    {
        $draft = array_merge(['course_name' => 'X', 'course_short' => 'X'], $draftOverrides);
        return $this->requestPage(
            'course_request.php',
            ['step' => '3'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['course_request_draft' => $draft]
        );
    }

    public function testRepoUrlFieldAlwaysShown(): void
    {
        // The repo URL field is always present now; a blank value triggers the
        // auto-scaffold on submit.
        $response = $this->renderStep3();
        $this->assertPageRenders($response);
        $this->assertStringContainsString('name="repository_url"', $response['body']);
    }

    public function testHostingPlatformCheckboxesMovedToClassificationStep(): void
    {
        $response = $this->renderStep3();
        $this->assertPageRenders($response);
        // Hosting platforms moved to the Classification step (2); the Details step
        // no longer renders them, but keeps the Course Technologies group.
        $this->assertStringNotContainsString('name="hosting_platforms[]"', $response['body']);
        $this->assertStringContainsString('name="course_technologies[]"', $response['body']);
    }

    public function testContentFolderFieldRemoved(): void
    {
        $response = $this->renderStep3();
        $this->assertPageRenders($response);
        // Positive control: the Details form did render (so the absences below are
        // real, not a non-rendered page).
        $this->assertStringContainsString('name="keywords"', $response['body']);
        $this->assertStringNotContainsString('name="content_folder"', $response['body']);
        $this->assertStringNotContainsString('name="content_source"', $response['body']);
    }
}
