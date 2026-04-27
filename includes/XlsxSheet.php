<?php

/**
 * A single worksheet within an XLSX workbook.
 *
 * @see XlsxWriter
 */
class XlsxSheet
{
    private string $name;
    private XlsxWriter $writer;

    /** @var list<array{cells: list<array{value: mixed, type: string}>, style: int}> */
    private array $rows = [];

    /** @var list<float> Column width tracking (max character count per column) */
    private array $colWidths = [];

    private bool $autoFilter = false;

    /** @var array<int,true> Column indexes (0-based) that must be written as text, no numeric coercion. */
    private array $forcedTextCols = [];

    public function __construct(string $name, XlsxWriter $writer)
    {
        // Sheet names: max 31 chars, no []:*?/\
        $this->name = substr(preg_replace('/[\[\]:*?\/\\\\]/', '', $name), 0, 31);
        $this->writer = $writer;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Enable auto-filter (sortable dropdown headers) on the header row.
     */
    public function enableAutoFilter(): self
    {
        $this->autoFilter = true;
        return $this;
    }

    /**
     * Force the given 0-based column indexes to be written as text, bypassing numeric coercion.
     * Use for identifier-like columns (CourseID, ItemCode, ELMCourseID, IDIR) that Excel would
     * otherwise display in scientific notation.
     *
     * @param list<int> $indexes
     */
    public function setTextColumns(array $indexes): self
    {
        foreach ($indexes as $i) {
            $this->forcedTextCols[$i] = true;
        }
        return $this;
    }

    /**
     * Inspect a header row and force any identifier-shaped columns (CourseID, ItemCode,
     * ELMCourseID, IDIR, ClassID, VenueID, changeid) to text. Match is case-insensitive
     * and ignores underscores/spaces. Use with dynamic-column exports (saved queries,
     * newsletter attachments) where the column list isn't known at write time.
     *
     * @param list<string> $headers
     */
    public function forceIdentifierColumns(array $headers): self
    {
        $known = ['courseid', 'itemcode', 'elmcourseid', 'idir', 'classid', 'venueid', 'changeid'];
        foreach ($headers as $i => $name) {
            $norm = strtolower(preg_replace('/[\s_]+/', '', (string)$name));
            if (in_array($norm, $known, true)) {
                $this->forcedTextCols[$i] = true;
            }
        }
        return $this;
    }

    /**
     * Set the header row (first row, bold).
     *
     * @param list<string> $headers
     */
    public function setHeaders(array $headers): self
    {
        $cells = [];
        foreach ($headers as $i => $header) {
            $cells[] = ['value' => $header, 'type' => 'string'];
            $this->trackWidth($i, $header);
        }
        // Insert at position 0
        array_unshift($this->rows, ['cells' => $cells, 'style' => 1]);
        return $this;
    }

    /**
     * Add a data row.
     *
     * @param list<mixed> $values  Strings, numbers, nulls, or DateTimeInterface objects
     */
    public function addRow(array $values): self
    {
        $cells = [];
        foreach ($values as $i => $value) {
            if (isset($this->forcedTextCols[$i])) {
                $cells[] = ($value === null || $value === '')
                    ? ['value' => '', 'type' => 'empty']
                    : ['value' => (string)$value, 'type' => 'string'];
            } else {
                $cells[] = $this->classifyCell($value);
            }
            $this->trackWidth($i, $value);
        }
        $this->rows[] = ['cells' => $cells, 'style' => 0];
        return $this;
    }

    /**
     * Add multiple rows at once.
     *
     * @param list<list<mixed>> $rows
     */
    public function addRows(array $rows): self
    {
        foreach ($rows as $row) {
            $this->addRow($row);
        }
        return $this;
    }

    /**
     * Generate the sheet XML.
     */
    public function toXml(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';

        // Column widths
        if (!empty($this->colWidths)) {
            $xml .= '<cols>';
            foreach ($this->colWidths as $i => $width) {
                $col = $i + 1;
                // Add padding, minimum width 8, max 60
                $excelWidth = min(60, max(8, $width + 3));
                $xml .= '<col min="' . $col . '" max="' . $col . '" width="' . $excelWidth . '" customWidth="1"/>';
            }
            $xml .= '</cols>';
        }

        $xml .= '<sheetData>';

        foreach ($this->rows as $rowIdx => $row) {
            $rowNum = $rowIdx + 1;
            $xml .= '<row r="' . $rowNum . '">';

            foreach ($row['cells'] as $colIdx => $cell) {
                $ref = self::columnLetter($colIdx) . $rowNum;
                $xml .= $this->cellXml($ref, $cell, $row['style']);
            }

            $xml .= '</row>';
        }

        $xml .= '</sheetData>';

        // Auto-filter: adds sortable dropdown headers in Excel
        if ($this->autoFilter && !empty($this->rows) && !empty($this->rows[0]['cells'])) {
            $lastCol = self::columnLetter(count($this->rows[0]['cells']) - 1);
            $lastRow = count($this->rows);
            $xml .= '<autoFilter ref="A1:' . $lastCol . $lastRow . '"/>';
        }

        $xml .= '</worksheet>';

        return $xml;
    }

    /**
     * Classify a PHP value into a cell type.
     *
     * @return array{value: mixed, type: string}
     */
    private function classifyCell(mixed $value): array
    {
        if ($value === null || $value === '') {
            return ['value' => '', 'type' => 'empty'];
        }

        if ($value instanceof \DateTimeInterface) {
            return ['value' => $value, 'type' => 'date'];
        }

        if (is_int($value) || is_float($value)) {
            return ['value' => $value, 'type' => 'number'];
        }

        // Numeric strings that look like numbers (but not phone numbers, IDs with leading zeros, etc.)
        if (is_string($value) && is_numeric($value) && $value[0] !== '0' && strlen($value) < 15) {
            return ['value' => $value + 0, 'type' => 'number'];
        }

        return ['value' => (string)$value, 'type' => 'string'];
    }

    /**
     * Build XML for a single cell.
     */
    private function cellXml(string $ref, array $cell, int $rowStyle): string
    {
        if ($cell['type'] === 'empty') {
            return '<c r="' . $ref . '"/>';
        }

        if ($cell['type'] === 'number') {
            $style = $rowStyle ? ' s="' . $rowStyle . '"' : '';
            return '<c r="' . $ref . '"' . $style . '><v>' . $cell['value'] . '</v></c>';
        }

        if ($cell['type'] === 'date') {
            /** @var \DateTimeInterface $dt */
            $dt = $cell['value'];
            // Excel serial date: days since 1899-12-30 (with the Lotus 1-2-3 leap year bug)
            $epoch = new \DateTime('1899-12-30');
            $days = (int)$epoch->diff(new \DateTime($dt->format('Y-m-d')))->days;
            return '<c r="' . $ref . '" s="2"><v>' . $days . '</v></c>';
        }

        // String: use shared strings table
        $idx = $this->writer->shareString($cell['value']);
        $style = $rowStyle ? ' s="' . $rowStyle . '"' : '';
        return '<c r="' . $ref . '"' . $style . ' t="s"><v>' . $idx . '</v></c>';
    }

    /**
     * Track the maximum width for a column.
     */
    private function trackWidth(int $colIndex, mixed $value): void
    {
        if ($value instanceof \DateTimeInterface) {
            $len = 10; // yyyy-mm-dd
        } else {
            $len = mb_strlen((string)($value ?? ''));
        }
        if (!isset($this->colWidths[$colIndex]) || $len > $this->colWidths[$colIndex]) {
            $this->colWidths[$colIndex] = $len;
        }
    }

    /**
     * Convert a 0-based column index to Excel column letters (A, B, ..., Z, AA, AB, ...).
     */
    private static function columnLetter(int $index): string
    {
        $letter = '';
        $index++;
        while ($index > 0) {
            $index--;
            $letter = chr(65 + ($index % 26)) . $letter;
            $index = intdiv($index, 26);
        }
        return $letter;
    }
}
