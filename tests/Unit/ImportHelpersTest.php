<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Characterization + contract tests for includes/import_helpers.php — the pure
 * helpers extracted from tools/import_csv_data.php.
 *
 * Pins the importer's exact behaviour (so the typing/strict_types pass is
 * provably behaviour-preserving) AND covers the deliberate datetime fix:
 * out-of-range time components no longer produce a fabricated invalid datetime.
 */
class ImportHelpersTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../includes/import_helpers.php';
    }

    public function testCleanImportStringPassesThroughNullAndEmpty(): void
    {
        $this->assertNull(cleanImportString(null));
        $this->assertSame('', cleanImportString(''));
    }

    public function testCleanImportStringNormalizesArtifacts(): void
    {
        // Smart quotes, NBSP, em dash, BOM, CRLF.
        $this->assertSame("'quote'", cleanImportString("\xe2\x80\x98quote\xe2\x80\x99"));
        $this->assertSame('a b', cleanImportString("a\xc2\xa0b"));
        $this->assertSame('a--b', cleanImportString("a\xe2\x80\x94b"));
        $this->assertSame('hi', cleanImportString("\xEF\xBB\xBFhi"));
        $this->assertSame("a\nb", cleanImportString("a\r\nb"));
        // HTML entities decoded; surrounding whitespace trimmed.
        $this->assertSame('Tom & Jerry', cleanImportString('  Tom &amp; Jerry  '));
    }

    public function testNormalizeImportDatetimeEmptyAndCanonical(): void
    {
        $this->assertNull(normalizeImportDatetime(null));
        $this->assertNull(normalizeImportDatetime(''));
        $this->assertNull(normalizeImportDatetime('0')); // empty() quirk — '0' is empty
        $this->assertSame('2026-06-07', normalizeImportDatetime('2026-06-07'));
        $this->assertSame('2026-06-07 09:30:00', normalizeImportDatetime('2026-06-07 09:30:00'));
        $this->assertSame('2026-06-07 09:30:00', normalizeImportDatetime('2026-06-07T09:30:00'));
    }

    public function testNormalizeImportDatetimeCompactFormats(): void
    {
        $this->assertSame('2021-08-23 13:54:27', normalizeImportDatetime('20210823135427'));
        $this->assertSame('2021-08-23', normalizeImportDatetime('20210823'));
        $this->assertSame('2026-06-07 14:00:00', normalizeImportDatetime('2026-06-07-14:00'));
    }

    public function testNormalizeImportDatetimeRejectsInvalidDate(): void
    {
        // Month 99 fails checkdate → falls through → unparseable → returned as-is.
        $this->assertSame('20219901120000', normalizeImportDatetime('20219901120000'));
    }

    public function testNormalizeImportDatetimeDropsOutOfRangeTime(): void
    {
        // THE FIX: valid date, invalid time (25:61:99) → date-only, not a
        // fabricated "2021-01-01 25:61:99".
        $this->assertSame('2021-01-01', normalizeImportDatetime('20210101256199'));
        // Hour 24 is out of range (0-23) → date-only.
        $this->assertSame('2021-01-01', normalizeImportDatetime('20210101240000'));
        // YYYY-MM-DD-HH:MM with bad minute → date-only.
        $this->assertSame('2021-01-01', normalizeImportDatetime('2021-01-01-10:75'));
    }

    public function testReadImportCsvFilePadsShortRows(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'imp_test_');
        file_put_contents($tmp, "A,B,C\n1,2,3\n4,5\n"); // second data row is short
        try {
            $rows = readImportCsvFile($tmp);
            $this->assertCount(2, $rows);
            $this->assertSame(['A' => '1', 'B' => '2', 'C' => '3'], $rows[0]);
            // Short row padded with '' rather than throwing on array_combine.
            $this->assertSame(['A' => '4', 'B' => '5', 'C' => ''], $rows[1]);
        } finally {
            unlink($tmp);
        }
    }
}
