<?php

/**
 * Minimal XLSX writer — generates Excel files from PHP arrays.
 *
 * An XLSX file is a ZIP archive of XML files. This writer produces the
 * minimum viable structure: one or more worksheets with string, numeric,
 * and date cells, optional bold headers, and column width hints.
 *
 * No external dependencies — uses PHP's built-in ZipArchive.
 *
 * Usage:
 *   require_once 'includes/XlsxWriter.php';
 *   $xlsx = new XlsxWriter();
 *   $sheet = $xlsx->addSheet('Report');
 *   $sheet->setHeaders(['Name', 'Status', 'Count']);
 *   $sheet->addRow(['Widget A', 'Active', 42]);
 *   $sheet->addRow(['Widget B', 'Inactive', 0]);
 *   $xlsx->saveTo('/tmp/report.xlsx');
 *
 *   // Or stream directly to the browser:
 *   $xlsx->downloadAs('report.xlsx');
 */

require_once __DIR__ . '/XlsxSheet.php';

class XlsxWriter
{
    /** @var XlsxSheet[] */
    private array $sheets = [];

    /** @var array<string,int> Shared string table (string => index) */
    private array $sharedStrings = [];

    private int $sharedStringCount = 0;

    /**
     * Add a worksheet.
     */
    public function addSheet(string $name = 'Sheet1'): XlsxSheet
    {
        $sheet = new XlsxSheet($name, $this);
        $this->sheets[] = $sheet;
        return $sheet;
    }

    /**
     * Register a string in the shared string table and return its index.
     */
    public function shareString(string $value): int
    {
        if (!isset($this->sharedStrings[$value])) {
            $this->sharedStrings[$value] = $this->sharedStringCount++;
        }
        return $this->sharedStrings[$value];
    }

    /**
     * Save the workbook to a file path.
     */
    public function saveTo(string $path): void
    {
        if (empty($this->sheets)) {
            $this->addSheet();
        }

        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException("Cannot create XLSX file: {$path}");
        }

        $zip->addFromString('[Content_Types].xml', $this->buildContentTypes());
        $zip->addFromString('_rels/.rels', $this->buildRootRels());
        $zip->addFromString('xl/workbook.xml', $this->buildWorkbook());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->buildWorkbookRels());
        $zip->addFromString('xl/styles.xml', $this->buildStyles());

        foreach ($this->sheets as $i => $sheet) {
            $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', $sheet->toXml());
        }

        $zip->addFromString('xl/sharedStrings.xml', $this->buildSharedStrings());

        $zip->close();
    }

    /**
     * Stream the workbook as a download to the browser, then exit.
     */
    public function downloadAs(string $filename): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx_');
        try {
            $this->saveTo($tmp);

            $safeFilename = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);

            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
            header('Content-Length: ' . filesize($tmp));
            header('Cache-Control: max-age=0');
            readfile($tmp);
        } finally {
            @unlink($tmp);
        }
        exit;
    }

    private function buildContentTypes(): string
    {
        $sheets = '';
        foreach ($this->sheets as $i => $sheet) {
            $n = $i + 1;
            $sheets .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml"'
                . ' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml"'
            . ' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml"'
            . ' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/xl/sharedStrings.xml"'
            . ' ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
            . $sheets
            . '</Types>';
    }

    private function buildRootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument"'
            . ' Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function buildWorkbook(): string
    {
        $sheets = '';
        foreach ($this->sheets as $i => $sheet) {
            $n = $i + 1;
            $sheets .= '<sheet name="' . $this->xmlEncode($sheet->getName()) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheets . '</sheets>'
            . '</workbook>';
    }

    private function buildWorkbookRels(): string
    {
        $rels = '';
        foreach ($this->sheets as $i => $sheet) {
            $n = $i + 1;
            $rels .= '<Relationship Id="rId' . $n . '"'
                . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet"'
                . ' Target="worksheets/sheet' . $n . '.xml"/>';
        }

        $styleId = count($this->sheets) + 1;
        $ssId = count($this->sheets) + 2;

        $rels .= '<Relationship Id="rId' . $styleId . '"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles"'
            . ' Target="styles.xml"/>';
        $rels .= '<Relationship Id="rId' . $ssId . '"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings"'
            . ' Target="sharedStrings.xml"/>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';
    }

    private function buildStyles(): string
    {
        // Style 0 = normal, Style 1 = bold (for headers), Style 2 = date format
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1">'
            . '<numFmt numFmtId="164" formatCode="yyyy-mm-dd"/>'
            . '</numFmts>'
            . '<fonts count="2">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="2">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '</fills>'
            . '<borders count="1"><border/></borders>'
            . '<cellStyleXfs count="1"><xf/></cellStyleXfs>'
            . '<cellXfs count="3">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>'        // style 0: normal
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0"/>'        // style 1: bold
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" applyNumberFormat="1"/>' // style 2: date
            . '</cellXfs>'
            . '</styleSheet>';
    }

    private function buildSharedStrings(): string
    {
        $count = $this->sharedStringCount;
        $unique = count($this->sharedStrings);

        $items = '';
        // Sort by index to ensure correct ordering
        $sorted = $this->sharedStrings;
        asort($sorted);
        foreach ($sorted as $str => $idx) {
            $items .= '<si><t>' . $this->xmlEncode((string)$str) . '</t></si>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' count="' . $count . '" uniqueCount="' . $unique . '">'
            . $items
            . '</sst>';
    }

    private function xmlEncode(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
