<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class AnalyticsBeaconConfigurationTest extends TestCase
{
    public function testConfiguredPublicPathFeedsSnippetsAndIngestion(): void
    {
        putenv('LSAPP_A11Y_TEST_MODE=1');
        putenv('ANALYTICS_BEACON_PUBLIC_URL=https://public.example/tracking/courses');
        define('APP_PUBLIC_URL', 'https://private.example');
        define('APP_BASE_PATH', '/private-app');
        require __DIR__ . '/../../includes/analytics_service.php';

        $snippet = analyticsBeaconSnippet('COURSE-1');
        $this->assertNotNull($snippet);
        $this->assertSame('https://public.example/tracking/courses/a.js', $snippet['script_url']);
        $this->assertSame('https://public.example/tracking/courses/collect.php', $snippet['collect_url']);
        $this->assertStringNotContainsString('private.example', $snippet['script'] . $snippet['noscript']);

        $row = [
            'date' => '2026-09-17', 'time' => '18:00:00', 'cs-method' => 'GET',
            'cs-uri-stem' => '/tracking/courses/collect.php',
            'cs-uri-query' => 's=COURSE-1&rh=learning.gov.bc.ca',
            'cs-host' => 'public.example', 'sc-status' => '200',
            'cs-username' => null, 'cs(User-Agent)' => 'Mozilla/5.0',
        ];
        $source = ['host' => 'public.example', 'authenticated' => false];
        $result = analyticsBuildHit($row, 'public', $source, analyticsDefaultOptions(), 'test-pepper');
        $this->assertSame('beacon', $result['hit']['via']);
        $this->assertSame('COURSE-1', $result['hit']['site_key']);
        $this->assertNull($result['hit']['visitor_key']);
    }

    public function testMissingPublicConfigurationDoesNotGeneratePrivateSnippet(): void
    {
        putenv('LSAPP_A11Y_TEST_MODE=1');
        putenv('ANALYTICS_BEACON_PUBLIC_URL=');
        define('APP_PUBLIC_URL', 'https://private.example');
        require __DIR__ . '/../../includes/analytics_service.php';

        $this->assertNull(analyticsBeaconUrls());
        $this->assertNull(analyticsBeaconSnippet('COURSE-1'));
    }
}
