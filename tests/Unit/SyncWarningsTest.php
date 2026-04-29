<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class SyncWarningsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../sync/includes/sync_warnings.php';
        syncWarningsReset();
    }

    public function testRecordsAndDeduplicatesByKey(): void
    {
        recordSyncWarning('audience_value_dropped', 'Project Managers', 'course ABC');
        recordSyncWarning('audience_value_dropped', 'Project Managers', 'course DEF');
        recordSyncWarning('audience_value_dropped', 'Senior Managers', 'course GHI');

        $w = getSyncWarnings();
        $this->assertSame(2, count($w['audience_value_dropped']));
        $this->assertSame(2, $w['audience_value_dropped']['Project Managers']['count']);
        $this->assertSame(1, $w['audience_value_dropped']['Senior Managers']['count']);
    }

    public function testDetailFirstNonNullWins(): void
    {
        recordSyncWarning('cat', 'key', null);
        recordSyncWarning('cat', 'key', 'first non-null');
        recordSyncWarning('cat', 'key', 'second non-null');

        $w = getSyncWarnings();
        $this->assertSame('first non-null', $w['cat']['key']['detail']);
    }

    public function testRoundTripsThroughFile(): void
    {
        recordSyncWarning('partner_alias_not_found', 'XYZ');
        recordSyncWarning('partner_alias_not_found', 'XYZ');
        recordSyncWarning('audience_value_dropped', 'Bad Audience', 'course X');

        $tmp = sys_get_temp_dir() . '/sync-warnings-' . bin2hex(random_bytes(4)) . '.json';
        $this->assertTrue(writeSyncWarningsFile($tmp));

        $loaded = readSyncWarningsFile($tmp);
        $this->assertSame(2, $loaded['partner_alias_not_found']['XYZ']['count']);
        $this->assertSame('course X', $loaded['audience_value_dropped']['Bad Audience']['detail']);

        unlink($tmp);
    }

    public function testReadMissingFileReturnsEmpty(): void
    {
        $this->assertSame([], readSyncWarningsFile('/no/such/file.json'));
    }

    public function testFormatProducesReadableSummary(): void
    {
        recordSyncWarning('partner_alias_not_found', 'MYSTERYORG');
        recordSyncWarning('partner_alias_not_found', 'MYSTERYORG');
        $out = formatSyncWarningsSummary(getSyncWarnings());
        $this->assertStringContainsString('partner_alias_not_found', $out);
        $this->assertStringContainsString('MYSTERYORG', $out);
        $this->assertStringContainsString('×2', $out);
    }

    public function testFormatHandlesEmpty(): void
    {
        $this->assertStringContainsString('No warnings', formatSyncWarningsSummary([]));
    }

    public function testResetClearsStore(): void
    {
        recordSyncWarning('cat', 'key');
        $this->assertNotEmpty(getSyncWarnings());
        syncWarningsReset();
        $this->assertEmpty(getSyncWarnings());
    }
}
