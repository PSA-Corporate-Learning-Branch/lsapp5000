<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class OnboardingHelperTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/demographic_client.php';
        require_once __DIR__ . '/../../includes/onboarding_helpers.php';
    }

    public function testBuildOnboardingProfileUsesServerApiRecordOnly(): void
    {
        $apiRecord = [
            'name' => 'Trusted,Person',
            'position_title' => 'Analyst',
            'Organization' => 'BC Public Service Agency',
            'level1_program' => 'Program',
            'level2_division' => 'Corporate Learning',
            'level3_branch' => 'Ops',
            'GUID' => 'GUID-1',
        ];

        $profile = buildOnboardingProfile('trusted1', $apiRecord);

        $this->assertSame('trusted1', $profile['idir']);
        $this->assertSame('Person Trusted', $profile['name']);
        $this->assertSame('Person.Trusted@gov.bc.ca', $profile['email']);
        $this->assertSame('Corporate Learning', $profile['division']);
        $this->assertSame('Ops', $profile['branch']);
    }

    public function testOnboardingProfileRequiresNameAndEmail(): void
    {
        $valid = ['name' => 'Valid User', 'email' => 'valid@example.com'];
        $missingEmail = ['name' => 'Valid User', 'email' => ''];
        $missingName = ['name' => '', 'email' => 'valid@example.com'];

        $this->assertTrue(onboardingProfileHasRequiredFields($valid));
        $this->assertFalse(onboardingProfileHasRequiredFields($missingEmail));
        $this->assertFalse(onboardingProfileHasRequiredFields($missingName));
    }

    public function testOnlyCorporateLearningProfilesAutoApprove(): void
    {
        $corporateLearning = ['division' => 'Corporate Learning'];
        $otherDivision = ['division' => 'Human Resources'];
        $tamperedClientValue = ['division' => 'Corporate Learning'];

        $this->assertTrue(shouldAutoApproveOnboarding($corporateLearning));
        $this->assertFalse(shouldAutoApproveOnboarding($otherDivision));
        $this->assertTrue(shouldAutoApproveOnboarding($tamperedClientValue));
    }
}
