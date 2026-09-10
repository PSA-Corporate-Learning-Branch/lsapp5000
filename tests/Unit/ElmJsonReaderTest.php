<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../sync/includes/elm_json_reader.php';

class ElmJsonReaderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/elm-json-' . bin2hex(random_bytes(6)) . '/';
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    private function catalogRow(): array
    {
        return ['A.LM_CRSE_CODE' => 'ITEM-1', 'A.LM_CS_LONG_NM' => 'Métis learning',
            'A.LM_CS_DESCR' => 'A, B "quoted"', 'F.LM_DM_LONG_NM' => 'Webinar',
            'C.LM_CS_LONG_NM' => 'All Employees', 'I.LM_LRNR_GRP_DESCR' => 'Ministries - All',
            'EXPR8_8' => 0, 'EXPR10_10' => 'https://example.test/course',
            'A.LM_ROW_MAINT_DTTM' => '2026-09-08T11:00:00-0700', 'EXPR14_14' => 'PSA',
            'A.LM_CI_ID' => 123, 'C.LM_CS_SHRT_NM' => 'Audience'];
    }

    private function export(string $query, array $rows, ?int $count = null): string
    {
        $path = $this->dir . $query . '-' . bin2hex(random_bytes(3)) . '.json';
        file_put_contents($path, json_encode(['status' => 'success', 'data' => ['query' => [
            'queryname=' => $query, 'numrows' => $count ?? count($rows), 'rows' => $rows,
        ]]], JSON_THROW_ON_ERROR));
        return $path;
    }

    public function testMapsLiteralDottedFieldsPreservingTextZerosAndIds(): void
    {
        $path = $this->export('GBC_LEARNINGHUB_SYNC2', [$this->catalogRow()]);
        file_put_contents($path, "\xEF\xBB\xBF" . file_get_contents($path));
        $row = readElmJsonExport($path, 'GBC_LEARNINGHUB_SYNC2')[0];
        $this->assertSame('Métis learning', $row['Course Name']);
        $this->assertSame('A, B "quoted"', $row['Course Description']);
        $this->assertSame('0', $row['Available Classes']);
        $this->assertSame('123', $row['Course ID']);
        $this->assertSame('2026-09-08T11:00:00-0700', $row['Course Last Modified']);
    }

    public function testRejectsWrongQuery(): void
    {
        $this->expectExceptionMessage('different query');
        readElmJsonExport($this->export('GBC_ATWORK_CATALOG_KEYWORDS', []), 'GBC_LEARNINGHUB_SYNC2');
    }

    public function testRejectsMissingFieldRatherThanSilentlyDroppingCourses(): void
    {
        $row = $this->catalogRow();
        unset($row['A.LM_CRSE_CODE']);
        $this->expectExceptionMessage('missing A.LM_CRSE_CODE');
        readElmJsonExport($this->export('GBC_LEARNINGHUB_SYNC2', [$row]), 'GBC_LEARNINGHUB_SYNC2');
    }

    public function testRejectsCountMismatch(): void
    {
        $this->expectExceptionMessage('row count');
        readElmJsonExport($this->export('GBC_LEARNINGHUB_SYNC2', [$this->catalogRow()], 5), 'GBC_LEARNINGHUB_SYNC2');
    }

    public function testRejectsTruncationAtTheRequestLimit(): void
    {
        $this->expectExceptionMessage('20,000-row limit');
        readElmJsonExport($this->export('GBC_LEARNINGHUB_SYNC2', array_fill(0, 20000, $this->catalogRow())), 'GBC_LEARNINGHUB_SYNC2');
    }

    public function testEmptyFeedRequiresExplicitConfirmation(): void
    {
        $path = $this->export('GBC_LEARNINGHUB_SYNC2', []);
        $this->assertSame([], readElmJsonExport($path, 'GBC_LEARNINGHUB_SYNC2', true));
        $this->expectExceptionMessage('empty export');
        readElmJsonExport($path, 'GBC_LEARNINGHUB_SYNC2');
    }

    public function testInvalidSecondUploadKeepsTheEntirePreviousBatch(): void
    {
        $catalog = $this->export('GBC_LEARNINGHUB_SYNC2', [$this->catalogRow()]);
        $keywords = $this->export('GBC_ATWORK_CATALOG_KEYWORDS', [
            ['A.LM_CRSE_CODE' => 'ITEM-1', 'N.LM_KWRD' => 'PSA', 'N.LM_KWRD_TYPE_ID' => 1039],
        ]);
        storeElmCatalogBatch($this->dir, $catalog, $keywords);
        $before = elmCatalogPaths($this->dir);
        try {
            storeElmCatalogBatch($this->dir, $catalog, $catalog);
            $this->fail('Wrong keywords file should fail.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('different query', $e->getMessage());
        }
        $this->assertSame($before, elmCatalogPaths($this->dir));
        $this->assertSame(file_get_contents($catalog), file_get_contents($before[0]));
        $this->assertSame(file_get_contents($keywords), file_get_contents($before[1]));
    }

    public function testIntermediateRoundTripPreservesTextWithoutCsvEscaping(): void
    {
        $row = array_fill_keys(elmIntermediateFields(), '');
        $row['Course Code'] = 'ITEM-1';
        $row['Course Name'] = '=Course, "Métis"';
        $path = $this->dir . 'intermediate.json';
        writeElmJsonFile($path, ['format' => 'lsapp-elm-courses-v1', 'numrows' => 1, 'rows' => [$row]]);
        $this->assertSame([$row], readElmIntermediate($path));
    }
}
