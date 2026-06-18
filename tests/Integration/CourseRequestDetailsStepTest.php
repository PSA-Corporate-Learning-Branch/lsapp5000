<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Step 3 (Details) render behaviour of the course request wizard:
 *   - the GitHub Repository URL field is hidden when the requester already opted
 *     in to having a repo created on the Taxonomies step (repo_requested);
 *   - the legacy Content Folder field has been removed entirely.
 */
class CourseRequestDetailsStepTest extends TestCase
{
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

    public function testRepoUrlFieldShownWhenRepoNotRequested(): void
    {
        $response = $this->renderStep3(); // repo_requested absent
        $this->assertPageRenders($response);
        $this->assertStringContainsString('name="repository_url"', $response['body']);
    }

    public function testRepoUrlFieldHiddenWhenRepoRequested(): void
    {
        $response = $this->renderStep3(['repo_requested' => 1]);
        $this->assertPageRenders($response);
        // The field is simply hidden — no replacement note (the opt-in was already
        // made on step 2 and the Review step summarises it).
        $this->assertStringNotContainsString('name="repository_url"', $response['body']);
    }

    public function testHostingPlatformCheckboxesCarryExplanatoryNote(): void
    {
        $response = $this->renderStep3();
        $this->assertPageRenders($response);
        // The is_moodle checkbox is now a MULTI-select checkbox group populated
        // from the hosting_platforms taxonomy (Moodle, website, …) — mirroring
        // Course Technologies. Each option posts as hosting_platforms[].
        $this->assertStringContainsString('name="hosting_platforms[]"', $response['body']);
        $this->assertStringContainsString('>Moodle<', $response['body']);
        // A short explanatory note accompanies the checkbox group.
        $this->assertStringContainsString('Where this course is hosted', $response['body']);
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
