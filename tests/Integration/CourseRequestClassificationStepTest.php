<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

/**
 * Step 2 (Classification) render + htmx behaviour of the course request wizard:
 *   - hosting platforms are collected here (moved up from the Details step);
 *   - the Registration Link field is hidden for PSA Learning System (which enrols
 *     via ELM) — both on first render from the persisted draft and via the live
 *     `pf=reglink` htmx fragment when the platform select changes;
 *   - the `pf=platform` htmx fragment offers the built-in "No registration"
 *     option only for the Resource / Public completion model.
 */
class CourseRequestClassificationStepTest extends TestCase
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
    private function renderStep2(array $draftOverrides = []): array
    {
        $draft = array_merge(['course_name' => 'X', 'course_short' => 'X'], $draftOverrides);
        return $this->requestPage(
            'course_request.php',
            ['step' => '2'],
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['course_request_draft' => $draft]
        );
    }

    /**
     * Issue a GET as an htmx request, so the page short-circuits to just the
     * requested fragment (the `pf=...` handlers echo and exit before the layout).
     *
     * @param array<string,string> $get
     * @return array<string,mixed>
     */
    private function htmxFragment(array $get): array
    {
        return $this->requestPage(
            'course_request.php',
            $get,
            [],
            ['REMOTE_USER' => 'IDIR\\TEST001', 'HTTP_HX_REQUEST' => 'true']
        );
    }

    public function testHostingPlatformsRenderOnClassificationStep(): void
    {
        $response = $this->renderStep2();
        $this->assertPageRenders($response);
        // Hosting platforms moved up from the Details step; each posts as
        // hosting_platforms[] and the seeded Moodle option is present.
        $this->assertStringContainsString('name="hosting_platforms[]"', $response['body']);
        $this->assertStringContainsString('>Moodle<', $response['body']);
        $this->assertStringContainsString('Where this course is hosted', $response['body']);
    }

    public function testRegistrationLinkShownForNonPsalsPlatform(): void
    {
        $response = $this->renderStep2(['platform_id' => 'no-registration']);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('name="registration_link"', $response['body']);
    }

    public function testRegistrationLinkHiddenForPsalsPlatform(): void
    {
        $response = $this->renderStep2(['platform_id' => 'psa-learning-system']);
        $this->assertPageRenders($response);
        // The external link field is hidden — PSA Learning System enrols via ELM.
        $this->assertStringNotContainsString('name="registration_link"', $response['body']);
        $this->assertStringContainsString('enrol through ELM', $response['body']);
    }

    public function testReglinkFragmentHidesLinkForPsals(): void
    {
        $response = $this->htmxFragment([
            'step' => '2',
            'pf' => 'reglink',
            'platform_id' => 'psa-learning-system',
        ]);
        $this->assertPageRenders($response);
        $this->assertStringNotContainsString('name="registration_link"', $response['body']);
        $this->assertStringContainsString('enrol through ELM', $response['body']);
        // It is just the fragment, not the whole page.
        $this->assertStringNotContainsString('<form', $response['body']);
    }

    public function testReglinkFragmentShowsLinkForOtherPlatform(): void
    {
        $response = $this->htmxFragment([
            'step' => '2',
            'pf' => 'reglink',
            'platform_id' => 'no-registration',
            'registration_link' => 'https://example.test/enrol',
        ]);
        $this->assertPageRenders($response);
        $this->assertStringContainsString('name="registration_link"', $response['body']);
        // The in-progress value is carried through the re-render (via hx-include).
        $this->assertStringContainsString('https://example.test/enrol', $response['body']);
    }

    public function testPlatformFragmentOffersNoRegistrationForResourceModel(): void
    {
        $resource = $this->htmxFragment([
            'step' => '2',
            'pf' => 'platform',
            'completion_model' => 'resource',
        ]);
        $this->assertPageRenders($resource);
        $this->assertStringContainsString('>No registration</option>', $resource['body']);

        $simple = $this->htmxFragment([
            'step' => '2',
            'pf' => 'platform',
            'completion_model' => 'simple',
        ]);
        $this->assertPageRenders($simple);
        $this->assertStringNotContainsString('>No registration</option>', $simple['body']);
    }

    /** With no partner in the draft, the field defaults to PSA Corporate Learning Branch. */
    public function testClassificationStepDefaultsPartnerToClb(): void
    {
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (59, 'PSA Corporate Learning Branch', 'psa-corporate-learning-branch', 'active')");
        $response = $this->renderStep2();
        $this->assertPageRenders($response);
        $this->assertMatchesRegularExpression(
            '/<option value="59"[^>]*\bselected\b[^>]*>\s*PSA Corporate Learning Branch/',
            $response['body']
        );
        // The field is required.
        $this->assertMatchesRegularExpression('/<select[^>]*id="partner_id"[^>]*\brequired\b/', $response['body']);
    }

    /** A partner already chosen in the draft wins over the CLB default. */
    public function testClassificationStepKeepsChosenPartnerOverDefault(): void
    {
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (59, 'PSA Corporate Learning Branch', 'psa-corporate-learning-branch', 'active')");
        $this->db->exec("INSERT INTO partners (id, name, slug, status) VALUES (6, 'Workplace Health and Safety', 'workplace-health-and-safety', 'active')");
        $response = $this->renderStep2(['partner_id' => '6']);
        $this->assertPageRenders($response);
        $this->assertMatchesRegularExpression('/<option value="6"[^>]*\bselected\b/', $response['body']);
        $this->assertDoesNotMatchRegularExpression('/<option value="59"[^>]*\bselected\b/', $response['body']);
    }
}
