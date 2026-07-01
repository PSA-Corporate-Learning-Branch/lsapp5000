<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guards that the standalone content scanner
 * (tools/content-inventory-scanner-standalone.php) carries a byte-identical
 * inlined copy of the scan engine defined in includes/content_scan_service.php.
 *
 * The standalone is deployed outside the repo (no access to includes/), so the
 * engine is duplicated by hand. If you change the service engine, re-sync the
 * standalone (copy the `const CONTENT_SCAN_JUNK_NAMES ... contentScanBuildResult`
 * block over its engine section) so this test passes.
 */
class ContentScannerParityTest extends TestCase
{
    private const SERVICE = __DIR__ . '/../../includes/content_scan_service.php';
    private const STANDALONE = __DIR__ . '/../../tools/content-inventory-scanner-standalone.php';
    private const MARKER = 'const CONTENT_SCAN_JUNK_NAMES';

    public function testStandaloneEngineMatchesServiceVerbatim(): void
    {
        $service = file_get_contents(self::SERVICE);
        $standalone = file_get_contents(self::STANDALONE);
        $this->assertNotFalse($service);
        $this->assertNotFalse($standalone);

        // The service file is engine-only from the const block to EOF.
        $pos = strpos($service, self::MARKER);
        $this->assertNotFalse($pos, 'engine marker missing from the service');
        $serviceEngine = rtrim(substr($service, $pos));

        $this->assertNotFalse(
            strpos($standalone, $serviceEngine),
            'The standalone scanner engine has drifted from includes/content_scan_service.php. '
            . 'Re-sync the inlined engine block in tools/content-inventory-scanner-standalone.php.'
        );
    }

    public function testBothDefineTheFullEngineApi(): void
    {
        $functions = [
            'contentScanClassifyJunk', 'contentScanClassifyDeadTech', 'contentScanExtractRootFolder',
            'contentScanComputeDepth', 'contentScanEnsureSchema', 'contentScanNormalizeConfig',
            'contentScanFindActiveRun', 'contentScanFreshRunDue', 'contentScanRunIdleSeconds',
            'contentScanAbandonRun', 'contentScanStartRun', 'contentScanEnsureSeeded',
            'contentScanProcessDirectory', 'contentScanProcessBudget', 'contentScanFinalize',
            'contentScanRunOnce', 'contentScanBuildResult',
        ];
        foreach ([self::SERVICE, self::STANDALONE] as $file) {
            $src = file_get_contents($file);
            foreach ($functions as $fn) {
                $this->assertStringContainsString("function {$fn}(", $src, "$fn missing from " . basename($file));
            }
        }
    }
}
