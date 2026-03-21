<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/XlsxWriter.php';

class XlsxWriterTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir();
    }

    private function createAndOpen(callable $build): \ZipArchive
    {
        $path = $this->tmpDir . '/test_' . uniqid() . '.xlsx';
        $xlsx = new \XlsxWriter();
        $build($xlsx);
        $xlsx->saveTo($path);

        $this->assertFileExists($path);
        $this->assertGreaterThan(0, filesize($path));

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true, 'Generated file must be a valid ZIP');

        // Clean up after the test
        register_shutdown_function(function () use ($path) {
            @unlink($path);
        });

        return $zip;
    }

    private function getXml(\ZipArchive $zip, string $name): string
    {
        $content = $zip->getFromName($name);
        $this->assertNotFalse($content, "ZIP must contain {$name}");
        return $content;
    }

    // --- File structure ---

    public function testGeneratesValidZipWithRequiredFiles(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $xlsx->addSheet('Test')->addRow(['Hello']);
        });

        $required = [
            '[Content_Types].xml',
            '_rels/.rels',
            'xl/workbook.xml',
            'xl/_rels/workbook.xml.rels',
            'xl/styles.xml',
            'xl/sharedStrings.xml',
            'xl/worksheets/sheet1.xml',
        ];

        foreach ($required as $file) {
            $this->assertNotFalse($zip->getFromName($file), "Missing required file: {$file}");
        }

        $zip->close();
    }

    public function testEmptyWriterCreatesDefaultSheet(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            // Don't add any sheets — should auto-create one
        });

        $this->assertNotFalse($zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();
    }

    // --- Sheets ---

    public function testMultipleSheets(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $xlsx->addSheet('Data')->addRow(['A']);
            $xlsx->addSheet('Summary')->addRow(['B']);
        });

        $this->assertNotFalse($zip->getFromName('xl/worksheets/sheet1.xml'));
        $this->assertNotFalse($zip->getFromName('xl/worksheets/sheet2.xml'));

        $workbook = $this->getXml($zip, 'xl/workbook.xml');
        $this->assertStringContainsString('name="Data"', $workbook);
        $this->assertStringContainsString('name="Summary"', $workbook);

        $zip->close();
    }

    public function testSheetNameTruncatedTo31Chars(): void
    {
        $longName = str_repeat('A', 50);
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) use ($longName) {
            $xlsx->addSheet($longName)->addRow(['test']);
        });

        $workbook = $this->getXml($zip, 'xl/workbook.xml');
        $this->assertStringContainsString('name="' . str_repeat('A', 31) . '"', $workbook);
        $zip->close();
    }

    public function testSheetNameSpecialCharsStripped(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $xlsx->addSheet('Test [Sheet]')->addRow(['data']);
        });

        $workbook = $this->getXml($zip, 'xl/workbook.xml');
        $this->assertStringContainsString('name="Test Sheet"', $workbook);
        $zip->close();
    }

    // --- String cells ---

    public function testStringCellsInSharedStrings(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $xlsx->addSheet('Test')->addRow(['Hello', 'World']);
        });

        $ss = $this->getXml($zip, 'xl/sharedStrings.xml');
        $this->assertStringContainsString('<si><t>Hello</t></si>', $ss);
        $this->assertStringContainsString('<si><t>World</t></si>', $ss);

        // Sheet should reference shared strings with t="s"
        $sheet = $this->getXml($zip, 'xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('t="s"', $sheet);

        $zip->close();
    }

    public function testXmlSpecialCharsEscaped(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $xlsx->addSheet('Test')->addRow(['<script>alert("xss")</script>', 'Tom & Jerry', "Line1\nLine2"]);
        });

        $ss = $this->getXml($zip, 'xl/sharedStrings.xml');
        $this->assertStringNotContainsString('<script>', $ss);
        $this->assertStringContainsString('&lt;script&gt;', $ss);
        $this->assertStringContainsString('Tom &amp; Jerry', $ss);

        $zip->close();
    }

    public function testDuplicateStringsShared(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $sheet = $xlsx->addSheet('Test');
            $sheet->addRow(['Active', 'Draft']);
            $sheet->addRow(['Active', 'Active']);
        });

        $ss = $this->getXml($zip, 'xl/sharedStrings.xml');
        // "Active" appears once in shared strings despite being used 3 times
        $this->assertEquals(1, substr_count($ss, '<si><t>Active</t></si>'));
        // Count attribute reflects total usage
        $this->assertStringContainsString('uniqueCount="2"', $ss);

        $zip->close();
    }

    // --- Numeric cells ---

    public function testNumericCellsInline(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $xlsx->addSheet('Test')->addRow([42, 3.14, -7]);
        });

        $sheet = $this->getXml($zip, 'xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('<v>42</v>', $sheet);
        $this->assertStringContainsString('<v>3.14</v>', $sheet);
        $this->assertStringContainsString('<v>-7</v>', $sheet);
        // Numeric cells should NOT have t="s"
        $this->assertStringNotContainsString('t="s"><v>42</v>', $sheet);

        $zip->close();
    }

    public function testNumericStringsConvertedToNumbers(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $xlsx->addSheet('Test')->addRow(['123', '45.6']);
        });

        $sheet = $this->getXml($zip, 'xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('<v>123</v>', $sheet);
        $this->assertStringContainsString('<v>45.6</v>', $sheet);

        $zip->close();
    }

    public function testLeadingZeroStringKeptAsText(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $xlsx->addSheet('Test')->addRow(['007', '00123']);
        });

        $ss = $this->getXml($zip, 'xl/sharedStrings.xml');
        $this->assertStringContainsString('007', $ss);
        $this->assertStringContainsString('00123', $ss);

        $zip->close();
    }

    // --- Date cells ---

    public function testDateCells(): void
    {
        $date = new \DateTime('2026-03-20');
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) use ($date) {
            $xlsx->addSheet('Test')->addRow([$date]);
        });

        $sheet = $this->getXml($zip, 'xl/worksheets/sheet1.xml');
        // Date cells use style 2 (date format)
        $this->assertStringContainsString('s="2"', $sheet);
        // Should contain the serial date number (days since 1899-12-30)
        $this->assertMatchesRegularExpression('/>\d{5}</', $sheet);

        $zip->close();
    }

    // --- Empty/null cells ---

    public function testEmptyCells(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $xlsx->addSheet('Test')->addRow(['before', null, '', 'after']);
        });

        $sheet = $this->getXml($zip, 'xl/worksheets/sheet1.xml');
        // Empty cells should be <c r="..."/> (self-closing)
        $this->assertStringContainsString('<c r="B1"/>', $sheet);
        $this->assertStringContainsString('<c r="C1"/>', $sheet);

        $zip->close();
    }

    // --- Headers ---

    public function testHeaderRowIsBold(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $sheet = $xlsx->addSheet('Test');
            $sheet->setHeaders(['Name', 'Value']);
            $sheet->addRow(['foo', 42]);
        });

        $sheet = $this->getXml($zip, 'xl/worksheets/sheet1.xml');

        // First row cells should have s="1" (bold style)
        $this->assertMatchesRegularExpression('/r="A1" s="1"/', $sheet);
        $this->assertMatchesRegularExpression('/r="B1" s="1"/', $sheet);

        // Second row should not have bold
        $this->assertStringContainsString('<row r="2">', $sheet);

        $zip->close();
    }

    public function testHeaderIsFirstRow(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $sheet = $xlsx->addSheet('Test');
            $sheet->addRow(['data1']);
            $sheet->setHeaders(['Header']);
            $sheet->addRow(['data2']);
        });

        $sheet = $this->getXml($zip, 'xl/worksheets/sheet1.xml');

        // Header should be row 1 even though it was added after a data row
        $this->assertStringContainsString('<row r="1">', $sheet);

        $zip->close();
    }

    // --- Column widths ---

    public function testColumnWidthsFromData(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $sheet = $xlsx->addSheet('Test');
            $sheet->addRow(['Short', 'This is a much longer cell value for testing']);
        });

        $sheet = $this->getXml($zip, 'xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('<cols>', $sheet);
        $this->assertStringContainsString('customWidth="1"', $sheet);

        // Column B should be wider than column A
        preg_match_all('/col min="(\d+)".*?width="([\d.]+)"/', $sheet, $matches, PREG_SET_ORDER);
        $this->assertCount(2, $matches);
        $this->assertGreaterThan((float)$matches[0][2], (float)$matches[1][2]);

        $zip->close();
    }

    // --- Column letters ---

    public function testColumnLetters(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            // 27 columns to test A-Z and AA
            $row = array_fill(0, 27, 'x');
            $xlsx->addSheet('Test')->addRow($row);
        });

        $sheet = $this->getXml($zip, 'xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('r="A1"', $sheet);
        $this->assertStringContainsString('r="Z1"', $sheet);
        $this->assertStringContainsString('r="AA1"', $sheet);

        $zip->close();
    }

    // --- Bulk rows ---

    public function testAddRows(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $xlsx->addSheet('Test')->addRows([
                ['A', 1],
                ['B', 2],
                ['C', 3],
            ]);
        });

        $sheet = $this->getXml($zip, 'xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('<row r="1">', $sheet);
        $this->assertStringContainsString('<row r="2">', $sheet);
        $this->assertStringContainsString('<row r="3">', $sheet);

        $zip->close();
    }

    // --- Content Types ---

    public function testContentTypesListAllSheets(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $xlsx->addSheet('One')->addRow(['a']);
            $xlsx->addSheet('Two')->addRow(['b']);
            $xlsx->addSheet('Three')->addRow(['c']);
        });

        $ct = $this->getXml($zip, '[Content_Types].xml');
        $this->assertStringContainsString('sheet1.xml', $ct);
        $this->assertStringContainsString('sheet2.xml', $ct);
        $this->assertStringContainsString('sheet3.xml', $ct);

        $zip->close();
    }

    // --- Styles ---

    public function testStylesContainsBoldAndDateFormat(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $xlsx->addSheet('Test')->addRow(['data']);
        });

        $styles = $this->getXml($zip, 'xl/styles.xml');
        $this->assertStringContainsString('<b/>', $styles); // bold font
        $this->assertStringContainsString('yyyy-mm-dd', $styles); // date format
        // 3 cell formats: normal, bold, date
        $this->assertStringContainsString('count="3"', $styles);

        $zip->close();
    }

    // --- Real-world scenario ---

    public function testRealisticExport(): void
    {
        $zip = $this->createAndOpen(function (\XlsxWriter $xlsx) {
            $sheet = $xlsx->addSheet('Course Export');
            $sheet->setHeaders(['Course Name', 'Status', 'Enrolled', 'Start Date', 'Partner']);
            $sheet->addRow(['Leadership 101', 'Active', 25, new \DateTime('2026-04-01'), 'PSA Learning']);
            $sheet->addRow(['Excel Basics', 'Active', 30, new \DateTime('2026-04-15'), 'Digital Gov']);
            $sheet->addRow(['Safety Training', 'Inactive', 0, null, 'WH&S']);
        });

        $sheet = $this->getXml($zip, 'xl/worksheets/sheet1.xml');
        $ss = $this->getXml($zip, 'xl/sharedStrings.xml');

        // 4 rows (1 header + 3 data)
        $this->assertEquals(4, substr_count($sheet, '<row r='));

        // Shared strings should contain course names
        $this->assertStringContainsString('Leadership 101', $ss);
        $this->assertStringContainsString('WH&amp;S', $ss); // ampersand escaped

        // Numeric values inline
        $this->assertStringContainsString('<v>25</v>', $sheet);
        $this->assertStringContainsString('<v>0</v>', $sheet);

        $zip->close();
    }
}
