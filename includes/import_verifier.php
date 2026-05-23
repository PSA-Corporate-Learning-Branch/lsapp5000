<?php

/**
 * Import Verification Library
 *
 * Shared logic for verifying that CSV/JSON source data was correctly
 * imported into the SQLite database. Used by both the CLI tool
 * (tools/verify-import.php) and the web dashboard (verify-import.php).
 */

require_once __DIR__ . '/config.php';

/**
 * CSV/JSON import mapping definitions.
 *
 * Each entry describes a source file, its target table, primary key(s),
 * column alias overrides, and which columns are treated as numeric
 * (empty string -> NULL conversion during import).
 */
function getImportMappings(): array
{
    return [
        [
            'source'         => 'people.csv',
            'type'           => 'csv',
            'table'          => 'people',
            'pk'             => ['IDIR'],
            'aliases'        => [],
            'numericCols'    => [],
            // people.audit overwrites these with PSA demographic API values
            // mid-window. They differ from the legacy CSV by design.
            'driftColumns'   => ['Name', 'Email', 'Title', 'Phone', 'Director'],
        ],
        [
            'source'       => 'venues.csv',
            'type'         => 'csv',
            'table'        => 'venues',
            'pk'           => ['venue_id'],
            'aliases'      => ['Union' => 'union_status'],
            'numericCols'  => ['venue_id', 'votes'],
        ],
        [
            'source'         => 'courses.csv',
            'type'           => 'csv',
            'table'          => 'courses',
            'pk'             => ['CourseID'],
            'aliases'        => [],
            'numericCols'    => ['MinEnroll', 'MaxEnroll', 'LearningHubPartner'],
            // ELM SYNCBOT and in-app edits update these post-import.
            'driftColumns'   => ['Modified', 'modified_by_person_id', 'ELMCourseID', 'Levels',
                                 'hub_published', 'HubIncludeSync', 'Keywords'],
        ],
        [
            'source'         => 'classes.csv',
            'type'           => 'csv',
            'table'          => 'classes',
            'pk'             => ['ClassID'],
            'aliases'        => [],
            'numericCols'    => ['MinEnroll', 'MaxEnroll', 'Enrolled', 'ReservedSeats',
                                 'PendingApproval', 'Waitlisted', 'Dropped', 'Boxes', 'Weight'],
            // In-app edits during the testing window touch these.
            'driftColumns'   => ['Modified', 'modified_by_person_id'],
        ],
        [
            'source'       => 'changes-class.csv',
            'type'         => 'csv',
            'table'        => 'classes_changes',
            'pk'           => ['id'],
            'aliases'      => [
                'creqID' => 'id',
                'ClassID' => 'class_id',
                'CourseName' => 'course_name',
                'StartDate' => 'start_date',
                'DateRequested' => 'date_requested',
                'CompletedDate' => 'completed_date',
                'RequestType' => 'request_type',
                'RequestedBy' => 'requested_by_person_id',
                'CompletedBy' => 'completed_by_person_id',
            ],
            'numericCols'  => [],
        ],
        [
            'source'       => 'notes.csv',
            'type'         => 'csv',
            'table'        => 'classes_notes',
            'pk'           => ['id'],
            'aliases'      => [
                'creqID' => 'id',
                'ClassID' => 'class_id',
                'NotedBy' => 'noted_by_person_id',
            ],
            'numericCols'  => [],
        ],
        [
            'source'       => 'course-people.csv',
            'type'         => 'csv',
            'table'        => 'courses_people',
            'pk'           => ['CourseID', 'IDIR', 'Role', 'Date'],
            'aliases'      => [],
            'numericCols'  => [],
        ],
        [
            'source'       => 'development-partners.csv',
            'type'         => 'csv',
            'table'        => 'development_partners',
            'pk'           => ['id'],
            'aliases'      => [],
            'numericCols'  => [],
        ],
        [
            'source'       => 'courses-devpartners.csv',
            'type'         => 'csv',
            'table'        => 'courses_development_partners',
            'pk'           => ['id'],
            'aliases'      => [],
            'numericCols'  => [],
        ],
        [
            'source'       => 'partners.json',
            'type'         => 'json',
            'table'        => 'partners',
            'pk'           => ['id'],
            'aliases'      => [],
            'numericCols'  => [],
            'jsonColumns'  => ['id', 'name', 'slug', 'description', 'link', 'employee_facing_contact', 'status'],
            'relatedTable' => 'partner_contacts',
            'relatedKey'   => 'contacts',
            'relatedCols'  => ['partner_id', 'idir', 'email', 'name', 'title', 'role', 'added_at'],
        ],
        [
            'source'       => 'platforms.json',
            'type'         => 'json',
            'table'        => 'platforms',
            'pk'           => ['id'],
            'aliases'      => [],
            'numericCols'  => [],
            'jsonColumns'  => ['id', 'name', 'description', 'link'],
        ],
    ];
}

/**
 * Columns where the import converts empty string to NULL.
 * This matches the logic in import_csv_data.php.
 */
function getEmptyToNullColumns(): array
{
    return [
        'course_id', 'class_id', 'venue_id',
        'min_enroll', 'max_enroll', 'enrolled',
        'reserved_seats', 'pending_approval', 'waitlisted',
        'dropped', 'boxes', 'weight', 'Votes',
        'learninghub_partner_id',
    ];
}

/**
 * Read a CSV file, returning [headers, rows].
 * Handles BOM removal and trimming, same as the import script.
 *
 * @param string $filePath Absolute path to CSV
 * @return array{headers: string[], rows: array[]}
 */
function readCsvFile(string $filePath): array
{
    $handle = fopen($filePath, 'r');
    if (!$handle) {
        throw new RuntimeException("Cannot open file: $filePath");
    }

    $headers = fgetcsv($handle, 0, ',', '"', '\\');
    if (!$headers) {
        fclose($handle);
        throw new RuntimeException("Cannot read headers from: $filePath");
    }

    // Clean BOM from first header
    $headers[0] = str_replace("\xEF\xBB\xBF", '', $headers[0]);
    $headers = array_map('trim', $headers);

    $rows = [];
    while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
        $rows[] = $row;
    }

    fclose($handle);
    return ['headers' => $headers, 'rows' => $rows];
}

/**
 * Get the DB column list for a table.
 *
 * @param PDO $db
 * @param string $tableName
 * @return string[]
 */
function getTableColumns(PDO $db, string $tableName): array
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $tableName)) {
        throw new InvalidArgumentException('Invalid table name.');
    }

    $result = $db->query('PRAGMA table_info("' . $tableName . '")');
    $cols = [];
    while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
        $cols[] = $row['name'];
    }
    return $cols;
}

/**
 * Get column-name => type-string map for a table.
 *
 * @param PDO $db
 * @param string $tableName
 * @return array<string,string>
 */
function getTableColumnTypes(PDO $db, string $tableName): array
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $tableName)) {
        throw new InvalidArgumentException('Invalid table name.');
    }

    $result = $db->query('PRAGMA table_info("' . $tableName . '")');
    $types = [];
    while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
        $types[$row['name']] = $row['type'];
    }
    return $types;
}

/**
 * Datetime columns the import script reformats via normalizeDatetime().
 * Must stay in sync with import_csv_data.php (search "datetime columns").
 */
function getDatetimeColumns(): array
{
    return [
        'Requested', 'Modified', 'DateRequested', 'CompletedDate', 'Date',
        'EffectiveDate', 'hub_expires_at', 'StartDate', 'EndDate',
        'ShipDate', 'WebinarDate', 'VenueNotified', 'AttendanceReturned',
        'EvaluationsReturned',
    ];
}

/**
 * Mirror of cleanString() in tools/import_csv_data.php.
 * Must stay in sync with that function — every text value the import
 * inserts has been through this.
 */
function importerCleanString(?string $str): ?string
{
    if ($str === null || $str === '') {
        return $str;
    }

    $str = str_replace("\xEF\xBB\xBF", '', $str);

    $replacements = [
        "\xe2\x80\x98" => "'",
        "\xe2\x80\x99" => "'",
        "\xe2\x80\x9c" => '"',
        "\xe2\x80\x9d" => '"',
        "\xe2\x80\x93" => '-',
        "\xe2\x80\x94" => '--',
        "\xe2\x80\xa6" => '...',
        "\xe2\x80\xa2" => '*',
        "\xc2\xa0" => ' ',
        "\r\n" => "\n",
        "\r" => "\n",
    ];
    $str = str_replace(array_keys($replacements), array_values($replacements), $str);

    $str = html_entity_decode($str, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $str = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $str);

    return trim($str);
}

/**
 * Mirror of normalizeDatetime() in tools/import_csv_data.php.
 * Must stay in sync with that function.
 */
function importerNormalizeDatetime(?string $dateStr): ?string
{
    if ($dateStr === null || $dateStr === '') {
        return null;
    }

    $dateStr = trim($dateStr);

    if (preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2})?$/', $dateStr)) {
        return $dateStr;
    }

    if (preg_match('/^\d{14}$/', $dateStr)) {
        $year = substr($dateStr, 0, 4);
        $month = substr($dateStr, 4, 2);
        $day = substr($dateStr, 6, 2);
        $hour = substr($dateStr, 8, 2);
        $minute = substr($dateStr, 10, 2);
        $second = substr($dateStr, 12, 2);
        if (checkdate((int)$month, (int)$day, (int)$year)) {
            return "$year-$month-{$day}T$hour:$minute:$second";
        }
    }

    if (preg_match('/^\d{4}-\d{2}-\d{2}-\d{2}:\d{2}$/', $dateStr)) {
        $parts = explode('-', $dateStr);
        if (count($parts) === 4) {
            [$year, $month, $day, $timePart] = $parts;
            if (checkdate((int)$month, (int)$day, (int)$year)) {
                return "$year-$month-{$day}T$timePart:00";
            }
        }
    }

    if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})(\d{2}):?(\d{2}):?(\d{2})$/', $dateStr, $m)) {
        if (checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return "{$m[1]}-{$m[2]}-{$m[3]}T{$m[4]}:{$m[5]}:{$m[6]}";
        }
    }

    if (preg_match('/^\d{8}$/', $dateStr)) {
        $year = substr($dateStr, 0, 4);
        $month = substr($dateStr, 4, 2);
        $day = substr($dateStr, 6, 2);
        if (checkdate((int)$month, (int)$day, (int)$year)) {
            return "$year-$month-$day";
        }
    }

    $dateFormats = [
        'Y-m-d H:i:s', 'Y/m/d H:i:s', 'Y/m/d',
        'm/d/Y H:i:s', 'm/d/Y', 'd/m/Y H:i:s', 'd/m/Y',
        'Y-m-d H:i', 'Y/m/d H:i', 'm/d/Y H:i', 'd/m/Y H:i',
    ];
    foreach ($dateFormats as $format) {
        $date = DateTime::createFromFormat($format, $dateStr);
        if ($date !== false) {
            return strpos($format, 'H:i') !== false
                ? $date->format('Y-m-d\TH:i:s')
                : $date->format('Y-m-d');
        }
    }

    return $dateStr;
}

/**
 * Build the CSV-header-index => DB-column-name mapping,
 * replicating the import script's alias + case-insensitive logic.
 *
 * @param string[] $csvHeaders
 * @param string[] $tableColumns
 * @param array    $aliases  CSV-name => DB-name overrides
 * @return array{mapped: array<int,string>, unmapped: string[]}
 */
function buildColumnMap(array $csvHeaders, array $tableColumns, array $aliases): array
{
    $mapped = [];
    $unmapped = [];

    foreach ($csvHeaders as $index => $header) {
        $mappedHeader = $aliases[$header] ?? $header;

        if (in_array($mappedHeader, $tableColumns, true)) {
            $mapped[$index] = $mappedHeader;
        } else {
            // Case-insensitive fallback
            $found = false;
            foreach ($tableColumns as $col) {
                if (strcasecmp($mappedHeader, $col) === 0) {
                    $mapped[$index] = $col;
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $unmapped[] = $header;
            }
        }
    }

    return ['mapped' => $mapped, 'unmapped' => $unmapped];
}

/**
 * Apply the same value transformations the import script uses.
 *
 * Mirrors three things the import does that the verifier previously
 * skipped: cleanString() text normalization, normalizeDatetime() for
 * datetime columns, and INTEGER non-numeric -> NULL coercion.
 *
 * @param string      $dbColumn  The target DB column name
 * @param string|null $value     Raw CSV value
 * @param string      $dbType    The DB column type (from PRAGMA table_info)
 * @return string|null  Transformed value
 */
function transformImportValue(string $dbColumn, ?string $value, string $dbType = ''): ?string
{
    if ($value === null) {
        return null;
    }

    // Step 1: text cleanup (same as cleanString in import script)
    $value = importerCleanString($value);

    // Step 2: empty/null handling. The import treats empty string as NULL
    // for ALL columns at insert time (line 550 in import_csv_data.php).
    if ($value === '' || $value === null) {
        return null;
    }

    $isInteger = stripos($dbType, 'INTEGER') !== false;
    $isReal = stripos($dbType, 'REAL') !== false;

    // Step 3: integer-typed columns
    if ($isInteger) {
        if ($dbColumn === 'LearningHubPartner') {
            return is_numeric($value) ? (string)intval($value) : null;
        }
        // CourseID/ClassID can hold non-numeric text (timestamp-style ids)
        if (in_array($dbColumn, ['CourseID', 'ClassID'], true)) {
            return $value;
        }
        return is_numeric($value) ? (string)intval($value) : null;
    }

    // Step 4: real-typed columns
    if ($isReal) {
        return is_numeric($value) ? (string)(float)$value : null;
    }

    // Step 5: datetime columns get reformatted to ISO 8601
    if (in_array($dbColumn, getDatetimeColumns(), true)) {
        return importerNormalizeDatetime($value);
    }

    return $value;
}

/**
 * Deduplicate CSV rows by composite PK, keeping the LAST occurrence
 * (matching INSERT OR REPLACE behavior).
 *
 * @param array    $rows       Array of CSV row arrays
 * @param string[] $headers    CSV header names
 * @param string[] $pkColumns  Primary key column names
 * @param array    $columnMap  CSV-index => DB-column mapping
 * @param array    $aliases    Column aliases
 * @return array{unique: array, duplicates: array}
 */
function deduplicateRows(array $rows, array $headers, array $pkColumns, array $columnMap, array $aliases): array
{
    // Build a reverse lookup: DB-column-name => CSV-index
    $colToIndex = array_flip($columnMap);

    // Find CSV indexes for PK columns
    $pkIndexes = [];
    foreach ($pkColumns as $pkCol) {
        if (isset($colToIndex[$pkCol])) {
            $pkIndexes[] = $colToIndex[$pkCol];
        }
    }

    if (count($pkIndexes) !== count($pkColumns)) {
        // PK column not found in CSV mapping — cannot deduplicate
        return ['unique' => $rows, 'duplicates' => []];
    }

    $seen = [];
    $duplicates = [];

    foreach ($rows as $i => $row) {
        $pkParts = [];
        foreach ($pkIndexes as $idx) {
            $pkParts[] = isset($row[$idx]) ? trim($row[$idx]) : '';
        }
        $pkKey = implode('||', $pkParts);

        if (isset($seen[$pkKey])) {
            $duplicates[] = [
                'pk'         => $pkKey,
                'firstRow'   => $seen[$pkKey]['rowNum'],
                'dupRow'     => $i + 2, // +2 for 1-based + header
                'pkValues'   => array_combine($pkColumns, $pkParts),
            ];
        }

        $seen[$pkKey] = ['rowNum' => $i + 2, 'rowIndex' => $i];
    }

    // Build unique set: only keep the last occurrence (the "winner")
    $unique = [];
    foreach ($seen as $entry) {
        $unique[] = $rows[$entry['rowIndex']];
    }

    return ['unique' => $unique, 'duplicates' => $duplicates];
}

/**
 * Verify a single CSV import mapping.
 *
 * @param PDO   $db       Database connection
 * @param array $mapping  Mapping definition from getImportMappings()
 * @param bool  $verbose  Whether to include detailed mismatch info
 * @return array Verification result
 */
function verifyCsvImport(PDO $db, array $mapping, bool $verbose = false): array
{
    $dataDir = IMPORT_DATA_DIR;
    $filePath = $dataDir . $mapping['source'];
    $table = $mapping['table'];
    $pkColumns = $mapping['pk'];
    $numericColumns = $mapping['numericCols'] ?? [];

    $result = [
        'source'         => $mapping['source'],
        'table'          => $table,
        'type'           => 'csv',
        'fileExists'     => false,
        'sourceRows'     => 0,
        'uniquePKs'      => 0,
        'dbRows'         => 0,
        'rowCountMatch'  => false,
        'columnsMapped'  => 0,
        'columnsTotal'   => 0,
        'columnsDropped' => [],
        'fieldChecks'    => 0,
        'fieldVerified'  => 0,
        'mismatches'     => [],
        'duplicates'     => [],
        'fkIssues'       => [],
        'status'         => 'SKIP',
        'statusIcon'     => '-',
        'error'          => null,
    ];

    // 1. File existence
    if (!file_exists($filePath)) {
        $result['error'] = "Source file not found: $filePath";
        $result['status'] = 'MISSING';
        $result['statusIcon'] = '!';
        return $result;
    }
    $result['fileExists'] = true;

    try {
        // 2. Read CSV
        $csv = readCsvFile($filePath);
        $headers = $csv['headers'];
        $rows = $csv['rows'];
        $result['sourceRows'] = count($rows);

        // 3. Get table columns and build column map
        $columnTypes = getTableColumnTypes($db, $table);
        $tableColumns = array_keys($columnTypes);
        $colMap = buildColumnMap($headers, $tableColumns, $mapping['aliases']);
        $columnMap = $colMap['mapped'];
        $unmapped = $colMap['unmapped'];

        $result['columnsMapped'] = count($columnMap);
        $result['columnsTotal'] = count($headers);
        $result['columnsDropped'] = $unmapped;

        // 4. Deduplicate
        $dedup = deduplicateRows($rows, $headers, $pkColumns, $columnMap, $mapping['aliases']);
        $uniqueRows = $dedup['unique'];
        $result['duplicates'] = $dedup['duplicates'];
        $result['uniquePKs'] = count($uniqueRows);

        // 5. DB row count
        $dbCount = (int)$db->query("SELECT COUNT(*) FROM " . $table)->fetchColumn();
        $result['dbRows'] = $dbCount;
        $result['rowCountMatch'] = ($result['uniquePKs'] === $dbCount);

        // 6. Field-by-field comparison
        // Build reverse lookup for column map
        $colToIndex = array_flip($columnMap);
        $driftColumns = $mapping['driftColumns'] ?? [];

        // Find PK CSV indexes
        $pkIndexes = [];
        foreach ($pkColumns as $pkCol) {
            if (isset($colToIndex[$pkCol])) {
                $pkIndexes[$pkCol] = $colToIndex[$pkCol];
            }
        }

        // For each unique CSV row, look it up in DB and compare fields
        $verifiedCount = 0;
        $mismatchCount = 0;

        foreach ($uniqueRows as $row) {
            // Build PK where clause. Empty CSV values become NULL during
            // import; lookup must use IS NULL, not '= NULL'.
            // Track non-numeric values on INTEGER PKs so a "PK not found"
            // result can be tagged as expected (SQLite auto-assigns rowid).
            $whereParts = [];
            $whereParams = [];
            $pkDisplayParts = [];
            $hasCoercedIntegerPk = false;
            foreach ($pkColumns as $pkCol) {
                if (!isset($pkIndexes[$pkCol])) {
                    continue;
                }
                $rawPk = isset($row[$pkIndexes[$pkCol]]) ? trim($row[$pkIndexes[$pkCol]]) : '';
                $pkType = $columnTypes[$pkCol] ?? '';

                // Normalize role names for courses_people (migration renames these)
                if ($table === 'courses_people' && $pkCol === 'Role') {
                    $rawPk = match (strtolower($rawPk)) {
                        'dev' => 'Developer',
                        'steward' => 'Course Steward',
                        'sme' => 'Subject Matter Expert',
                        'facilitator' => 'Facilitator',
                        'instructor' => 'Instructor',
                        'program lead' => 'Program Lead',
                        default => $rawPk,
                    };
                }

                $isInteger = stripos($pkType, 'INTEGER') !== false;
                if ($isInteger && $rawPk !== '' && !is_numeric($rawPk)
                    && !in_array($pkCol, ['CourseID', 'ClassID'], true)) {
                    $hasCoercedIntegerPk = true;
                }

                if ($rawPk === '') {
                    $whereParts[] = "$pkCol IS NULL";
                    $pkDisplayParts[] = "$pkCol=NULL";
                } else {
                    $whereParts[] = "$pkCol = :pk_$pkCol";
                    $whereParams[":pk_$pkCol"] = $rawPk;
                    $pkDisplayParts[] = "$pkCol=$rawPk";
                }
            }

            if (empty($whereParts)) {
                continue;
            }

            $sql = "SELECT * FROM $table WHERE " . implode(' AND ', $whereParts);
            $stmt = $db->prepare($sql);
            $stmt->execute($whereParams);
            $dbRow = $stmt->fetch(PDO::FETCH_ASSOC);

            $result['fieldChecks']++;
            $pkDisplay = implode(', ', $pkDisplayParts);

            if (!$dbRow) {
                $note = 'PK not found in database';
                $expected = false;
                if ($hasCoercedIntegerPk) {
                    $note = 'expected: non-numeric value on INTEGER PK -> SQLite auto-assigned rowid';
                    $expected = true;
                }
                $result['mismatches'][] = [
                    'pk'       => $pkDisplay,
                    'column'   => '(row)',
                    'csv'      => '(exists)',
                    'db'       => '(missing)',
                    'note'     => $note,
                    'expected' => $expected,
                ];
                $mismatchCount++;
                continue;
            }

            // Compare each mapped column
            $rowOk = true;
            foreach ($columnMap as $csvIndex => $dbColumn) {
                $csvRaw = isset($row[$csvIndex]) ? $row[$csvIndex] : null;
                $dbType = $columnTypes[$dbColumn] ?? '';
                $csvTransformed = transformImportValue($dbColumn, $csvRaw, $dbType);
                $dbVal = $dbRow[$dbColumn] ?? null;

                // Normalize for comparison: both to string, treating NULL as empty
                $csvNorm = $csvTransformed === null ? null : (string)$csvTransformed;
                $dbNorm = $dbVal === null ? null : (string)$dbVal;

                // Consider NULL and empty string equivalent for text fields
                if ($csvNorm === '' && $dbNorm === null) {
                    continue;
                }
                if ($csvNorm === null && $dbNorm === '') {
                    continue;
                }

                if ($csvNorm === $dbNorm) {
                    continue;
                }

                // Normalize whitespace (CSV often has leading/trailing spaces)
                if (is_string($csvNorm) && is_string($dbNorm) && trim($csvNorm) === trim($dbNorm)) {
                    continue;
                }

                // Normalize role names for courses_people (migration renames these)
                if ($table === 'courses_people' && $dbColumn === 'Role') {
                    $normalizedCsvRole = match (strtolower(trim($csvNorm ?? ''))) {
                        'dev' => 'Developer',
                        'steward' => 'Course Steward',
                        'sme' => 'Subject Matter Expert',
                        default => $csvNorm,
                    };
                    if ($normalizedCsvRole === $dbNorm) {
                        continue;
                    }
                }

                // Normalize leading zeros on numeric columns (e.g., "08" vs "8")
                if (in_array($dbColumn, $numericColumns) && is_numeric($csvNorm) && is_numeric($dbNorm)
                    && (int)$csvNorm === (int)$dbNorm) {
                    continue;
                }

                $rowOk = false;
                $note = '';
                $expected = false;

                if ($dbColumn === 'LearningHubPartner' && !is_numeric(trim($csvRaw ?? ''))) {
                    $note = 'expected: non-numeric -> NULL';
                    $expected = true;
                } elseif (in_array($dbColumn, $driftColumns, true)) {
                    $note = 'expected: post-import drift';
                    $expected = true;
                }

                $result['mismatches'][] = [
                    'pk'       => $pkDisplay,
                    'column'   => $dbColumn,
                    'csv'      => $csvRaw,
                    'db'       => $dbVal,
                    'note'     => $note,
                    'expected' => $expected,
                ];
                $mismatchCount++;
            }

            if ($rowOk) {
                $verifiedCount++;
            }
        }

        $result['fieldVerified'] = $verifiedCount;

        // 7. Foreign key spot checks
        $result['fkIssues'] = runForeignKeyChecks($db, $table);

        // 8. Determine status — use explicit expected flag, not "note non-empty"
        $expectedTransforms = 0;
        $unexpectedMismatches = 0;
        foreach ($result['mismatches'] as $m) {
            if (!empty($m['expected'])) {
                $expectedTransforms++;
            } else {
                $unexpectedMismatches++;
            }
        }

        if ($unexpectedMismatches > 0) {
            $result['status'] = 'FAIL';
            $result['statusIcon'] = 'X';
        } elseif ($expectedTransforms > 0 || !$result['rowCountMatch']) {
            $result['status'] = 'WARN';
            $result['statusIcon'] = '~';
        } else {
            $result['status'] = 'PASS';
            $result['statusIcon'] = 'OK';
        }

        // Trim verbose data if not needed
        if (!$verbose && count($result['mismatches']) > 10) {
            $total = count($result['mismatches']);
            $result['mismatches'] = array_slice($result['mismatches'], 0, 10);
            $result['mismatchesTruncated'] = $total;
        }
        if (!$verbose && count($result['duplicates']) > 10) {
            $total = count($result['duplicates']);
            $result['duplicates'] = array_slice($result['duplicates'], 0, 10);
            $result['duplicatesTruncated'] = $total;
        }
    } catch (Exception $e) {
        $result['error'] = $e->getMessage();
        $result['status'] = 'ERROR';
        $result['statusIcon'] = 'X';
    }

    return $result;
}

/**
 * Verify a JSON import mapping.
 *
 * @param PDO   $db
 * @param array $mapping
 * @param bool  $verbose
 * @return array
 */
function verifyJsonImport(PDO $db, array $mapping, bool $verbose = false): array
{
    $dataDir = IMPORT_DATA_DIR;
    $filePath = $dataDir . $mapping['source'];
    $table = $mapping['table'];
    $pkColumns = $mapping['pk'];

    $result = [
        'source'         => $mapping['source'],
        'table'          => $table,
        'type'           => 'json',
        'fileExists'     => false,
        'sourceRows'     => 0,
        'uniquePKs'      => 0,
        'dbRows'         => 0,
        'rowCountMatch'  => false,
        'columnsMapped'  => 0,
        'columnsTotal'   => 0,
        'columnsDropped' => [],
        'fieldChecks'    => 0,
        'fieldVerified'  => 0,
        'mismatches'     => [],
        'duplicates'     => [],
        'fkIssues'       => [],
        'status'         => 'SKIP',
        'statusIcon'     => '-',
        'error'          => null,
        'relatedTable'   => null,
    ];

    if (!file_exists($filePath)) {
        $result['error'] = "Source file not found: $filePath";
        $result['status'] = 'MISSING';
        $result['statusIcon'] = '!';
        return $result;
    }
    $result['fileExists'] = true;

    try {
        $jsonContent = file_get_contents($filePath);
        $data = json_decode($jsonContent, true);

        if ($data === null) {
            throw new RuntimeException("Failed to decode JSON: $filePath");
        }

        $result['sourceRows'] = count($data);
        $result['uniquePKs'] = count($data); // JSON arrays typically have unique entries

        // Determine which columns the import uses
        $jsonColumns = $mapping['jsonColumns'] ?? [];
        $tableColumns = getTableColumns($db, $table);
        $result['columnsMapped'] = count($jsonColumns);
        $result['columnsTotal'] = count($jsonColumns);

        // DB row count
        $dbCount = (int)$db->query("SELECT COUNT(*) FROM $table")->fetchColumn();
        $result['dbRows'] = $dbCount;
        $result['rowCountMatch'] = ($result['uniquePKs'] === $dbCount);

        // Field-by-field comparison
        $verifiedCount = 0;
        foreach ($data as $item) {
            $pkCol = $pkColumns[0];
            $pkVal = $item[$pkCol] ?? null;

            $stmt = $db->prepare("SELECT * FROM $table WHERE $pkCol = :pk");
            $stmt->execute([':pk' => $pkVal]);
            $dbRow = $stmt->fetch(PDO::FETCH_ASSOC);

            $result['fieldChecks']++;

            if (!$dbRow) {
                $result['mismatches'][] = [
                    'pk'       => "$pkCol=$pkVal",
                    'column'   => '(row)',
                    'csv'      => '(exists)',
                    'db'       => '(missing)',
                    'note'     => 'PK not found in database',
                    'expected' => false,
                ];
                continue;
            }

            $rowOk = true;
            foreach ($jsonColumns as $col) {
                if ($col === $pkCol) {
                    continue; // Already matched by PK
                }

                $jsonVal = $item[$col] ?? null;
                $dbVal = $dbRow[$col] ?? null;

                // Handle status default
                if ($col === 'status' && $jsonVal === null) {
                    $jsonVal = 'active';
                }

                // Mirror cleanString() — the import normalizes every text
                // value passed to it (smart quotes, em dashes, NBSP, line
                // endings, HTML entities) before insert.
                if (is_string($jsonVal)) {
                    $jsonVal = importerCleanString($jsonVal);
                }

                $jsonNorm = $jsonVal === null ? null : (string)$jsonVal;
                $dbNorm = $dbVal === null ? null : (string)$dbVal;

                if ($jsonNorm === '' && $dbNorm === null) {
                    continue;
                }
                if ($jsonNorm === null && $dbNorm === '') {
                    continue;
                }

                if ($jsonNorm !== $dbNorm) {
                    $rowOk = false;
                    $result['mismatches'][] = [
                        'pk'       => "$pkCol=$pkVal",
                        'column'   => $col,
                        'csv'      => $jsonVal,
                        'db'       => $dbVal,
                        'note'     => '',
                        'expected' => false,
                    ];
                }
            }

            if ($rowOk) {
                $verifiedCount++;
            }
        }

        $result['fieldVerified'] = $verifiedCount;

        // Verify related table (partner_contacts)
        if (isset($mapping['relatedTable'])) {
            $relatedTable = $mapping['relatedTable'];
            $relatedKey = $mapping['relatedKey'];
            $relatedCols = $mapping['relatedCols'];

            $result['relatedTable'] = $relatedTable;

            // Count expected contacts
            $expectedContacts = 0;
            foreach ($data as $item) {
                if (isset($item[$relatedKey]) && is_array($item[$relatedKey])) {
                    $expectedContacts += count($item[$relatedKey]);
                }
            }

            $dbContactCount = (int)$db->query("SELECT COUNT(*) FROM $relatedTable")->fetchColumn();
            $result['relatedSourceRows'] = $expectedContacts;
            $result['relatedDbRows'] = $dbContactCount;
            $result['relatedMatch'] = ($expectedContacts === $dbContactCount);
        }

        // Determine status — use explicit expected flag, not "note non-empty"
        $expectedTransforms = 0;
        $unexpectedMismatches = 0;
        foreach ($result['mismatches'] as $m) {
            if (!empty($m['expected'])) {
                $expectedTransforms++;
            } else {
                $unexpectedMismatches++;
            }
        }

        if ($unexpectedMismatches > 0) {
            $result['status'] = 'FAIL';
            $result['statusIcon'] = 'X';
        } elseif ($expectedTransforms > 0 || !$result['rowCountMatch']) {
            $result['status'] = 'WARN';
            $result['statusIcon'] = '~';
        } else {
            $result['status'] = 'PASS';
            $result['statusIcon'] = 'OK';
        }

        if (!$verbose && count($result['mismatches']) > 10) {
            $total = count($result['mismatches']);
            $result['mismatches'] = array_slice($result['mismatches'], 0, 10);
            $result['mismatchesTruncated'] = $total;
        }
    } catch (Exception $e) {
        $result['error'] = $e->getMessage();
        $result['status'] = 'ERROR';
        $result['statusIcon'] = 'X';
    }

    return $result;
}

/**
 * Run foreign key spot checks for a given table.
 *
 * @param PDO    $db
 * @param string $table
 * @return array  List of FK issues found
 */
function runForeignKeyChecks(PDO $db, string $table): array
{
    $issues = [];

    // refColumn names must match the current canonical schema. courses
    // was renamed in Phase E.1 (CourseID -> course_id), venues in Phase E.2
    // (VenueID -> venue_id), and the classes table itself + its
    // junction/audit tables (classes_changes/_notes/people) in Phase E.3
    // (ClassID -> class_id). When other tables get renamed in later
    // phases, update the refColumn entries here too.
    $checks = [
        'classes' => [
            ['column' => 'course_id', 'refTable' => 'courses', 'refColumn' => 'course_id'],
            ['column' => 'venue_id',  'refTable' => 'venues',  'refColumn' => 'venue_id'],
        ],
        'classes_changes' => [
            ['column' => 'class_id', 'refTable' => 'classes', 'refColumn' => 'class_id'],
        ],
        'classes_notes' => [
            ['column' => 'class_id', 'refTable' => 'classes', 'refColumn' => 'class_id'],
        ],
        'courses_people' => [
            ['column' => 'CourseID', 'refTable' => 'courses', 'refColumn' => 'course_id'],
            ['column' => 'IDIR',     'refTable' => 'people',  'refColumn' => 'IDIR'],
        ],
        'courses_development_partners' => [
            ['column' => 'course_id',              'refTable' => 'courses',              'refColumn' => 'course_id'],
            ['column' => 'development_partner_id', 'refTable' => 'development_partners', 'refColumn' => 'id'],
        ],
    ];

    if (!isset($checks[$table])) {
        return $issues;
    }

    foreach ($checks[$table] as $fk) {
        $col = $fk['column'];
        $refTable = $fk['refTable'];
        $refCol = $fk['refColumn'];

        $sql = "SELECT COUNT(*) FROM $table t
                WHERE t.$col IS NOT NULL
                  AND t.$col != ''
                  AND t.$col NOT IN (SELECT $refCol FROM $refTable)";

        try {
            $orphanCount = (int)$db->query($sql)->fetchColumn();
            if ($orphanCount > 0) {
                $issues[] = [
                    'column'   => $col,
                    'refTable' => $refTable,
                    'refCol'   => $refCol,
                    'count'    => $orphanCount,
                ];
            }
        } catch (PDOException $e) {
            // Surface the failure so a misconfigured refColumn doesn't
            // silently mask FK-orphan detection (which is what masked the
            // CourseID -> course_id drift after Phase E.1 closeout).
            $issues[] = [
                'column'   => $col,
                'refTable' => $refTable,
                'refCol'   => $refCol,
                'count'    => 0,
                'error'    => $e->getMessage(),
            ];
        }
    }

    return $issues;
}

/**
 * Run all import verifications.
 *
 * @param PDO         $db
 * @param string|null $singleTable  If set, only verify this table
 * @param bool        $verbose
 * @return array  Array of verification results
 */
function runAllVerifications(PDO $db, ?string $singleTable = null, bool $verbose = false): array
{
    $mappings = getImportMappings();
    $results = [];

    foreach ($mappings as $mapping) {
        if ($singleTable !== null && $mapping['table'] !== $singleTable) {
            continue;
        }

        if ($mapping['type'] === 'csv') {
            $results[] = verifyCsvImport($db, $mapping, $verbose);
        } elseif ($mapping['type'] === 'json') {
            $results[] = verifyJsonImport($db, $mapping, $verbose);
        }
    }

    return $results;
}

/**
 * Compare courses and classes between legacy app CSV files and lsapp5000 database.
 *
 * @param PDO    $db          Database connection
 * @param string $legacyDir   Path to legacy app data directory (e.g., '../lsapp/data/')
 * @return array  Comparison results with classes and courses sections
 */
function runCrossSystemComparison(PDO $db, string $legacyDir): array
{
    $results = ['available' => false, 'classes' => null, 'courses' => null];

    $classesFile = $legacyDir . 'classes.csv';
    $coursesFile = $legacyDir . 'courses.csv';

    if (!file_exists($classesFile) || !file_exists($coursesFile)) {
        return $results;
    }
    $results['available'] = true;

    // --- Classes comparison ---
    $legacy = [];
    $fh = fopen($classesFile, 'r');
    $headers = fgetcsv($fh, 0, ',', '"', '');
    $hCount = count($headers);
    foreach ($headers as &$h) {
        $h = trim($h);
    }
    unset($h);

    $itemIdx = array_search('ItemCode', $headers);
    $fields = ['Enrolled', 'ReservedSeats', 'PendingApproval', 'Waitlisted', 'Dropped', 'Status'];
    $fieldIdx = [];
    foreach ($fields as $f) {
        $fieldIdx[$f] = array_search($f, $headers);
    }

    while ($row = fgetcsv($fh, 0, ',', '"', '')) {
        if (count($row) < $hCount) {
            continue;
        }
        $code = trim($row[$itemIdx] ?? '');
        if (!$code) {
            continue;
        }
        $entry = [];
        foreach ($fields as $f) {
            $entry[$f] = $f === 'Status' ? trim($row[$fieldIdx[$f]] ?? '') : (int)($row[$fieldIdx[$f]] ?? 0);
        }
        $legacy[$code] = $entry;
    }
    fclose($fh);

    $db5k = [];
    // Aliased back to PascalCase keys to match the legacy CSV field names this
    // verifier compares against (Enrolled / ReservedSeats / PendingApproval /
    // Waitlisted / Dropped). The CSV header — not the storage table — drives
    // those names.
    foreach ($db->query('SELECT item_code AS ItemCode, enrolled AS Enrolled, reserved_seats AS ReservedSeats, pending_approval AS PendingApproval, waitlisted AS Waitlisted, dropped AS Dropped, status AS Status FROM classes WHERE item_code IS NOT NULL AND item_code != ""') as $r) {
        $db5k[$r['ItemCode']] = $r;
    }

    $cMatch = 0;
    $cMismatch = 0;
    $cLegacyOnly = 0;
    $cDbOnly = 0;
    $cDiffs = [];
    $allCodes = array_unique(array_merge(array_keys($legacy), array_keys($db5k)));
    foreach ($allCodes as $code) {
        $inL = isset($legacy[$code]);
        $inD = isset($db5k[$code]);
        if ($inL && !$inD) {
            $cLegacyOnly++;
            continue;
        }
        if (!$inL && $inD) {
            $cDbOnly++;
            continue;
        }
        $diffs = [];
        foreach (['Enrolled', 'ReservedSeats', 'PendingApproval', 'Waitlisted', 'Dropped'] as $f) {
            if ((int)$legacy[$code][$f] !== (int)$db5k[$code][$f]) {
                $diffs[] = ['field' => $f, 'legacy' => $legacy[$code][$f], 'db' => $db5k[$code][$f]];
            }
        }
        if (trim($legacy[$code]['Status']) !== trim($db5k[$code]['Status'])) {
            $diffs[] = ['field' => 'Status', 'legacy' => $legacy[$code]['Status'], 'db' => $db5k[$code]['Status']];
        }
        if (empty($diffs)) {
            $cMatch++;
        } else {
            $cMismatch++;
            if (count($cDiffs) < 20) {
                $cDiffs[] = ['code' => $code, 'diffs' => $diffs];
            }
        }
    }
    $results['classes'] = [
        'total' => $cMatch + $cMismatch,
        'match' => $cMatch,
        'mismatch' => $cMismatch,
        'legacyOnly' => $cLegacyOnly,
        'dbOnly' => $cDbOnly,
        'diffs' => $cDiffs,
    ];

    // --- Courses comparison ---
    $legacyC = [];
    $fh = fopen($coursesFile, 'r');
    $headers = fgetcsv($fh, 0, ',', '"', '');
    $hCount = count($headers);
    foreach ($headers as &$h) {
        $h = trim($h);
    }
    unset($h);

    while ($row = fgetcsv($fh, 0, ',', '"', '')) {
        if (count($row) < $hCount) {
            continue;
        }
        $r = array_combine($headers, array_slice($row, 0, $hCount));
        $id = trim($r['CourseID'] ?? '');
        if ($id) {
            $legacyC[$id] = $r;
        }
    }
    fclose($fh);

    // Read from courses with explicit PascalCase aliases so the result row
    // keys line up with the CSV-header keys used by the comparison below.
    $dbCourses = [];
    $query = "SELECT
            course_id           AS CourseID,
            course_name         AS CourseName,
            status              AS Status,
            course_description  AS CourseDescription,
            course_abstract     AS CourseAbstract,
            keywords            AS Keywords,
            item_code           AS ItemCode,
            platform            AS Platform,
            learninghub_partner_id AS LearningHubPartner,
            elm_course_id       AS ELMCourseID,
            min_enroll          AS MinEnroll,
            max_enroll          AS MaxEnroll
        FROM courses";
    foreach ($db->query($query) as $r) {
        $dbCourses[$r['CourseID']] = $r;
    }

    // Method, Topics, and Audience text columns were dropped in favour of
    // delivery_method_id/topic_id/audience_id FKs; HUBInclude was renamed to
    // hub_published INTEGER. Skip drift-checking those — drift is expected
    // and structural, not data corruption.
    $courseFields = ['CourseName', 'Status', 'CourseDescription', 'CourseAbstract', 'Keywords', 'ItemCode', 'Platform', 'LearningHubPartner', 'ELMCourseID', 'MinEnroll', 'MaxEnroll'];
    $crMatch = 0;
    $crMismatch = 0;
    $crLOnly = 0;
    $crDOnly = 0;
    $fieldCounts = [];
    $crDiffs = [];
    $allIds = array_unique(array_merge(array_keys($legacyC), array_keys($dbCourses)));
    foreach ($allIds as $id) {
        $inL = isset($legacyC[$id]);
        $inD = isset($dbCourses[$id]);
        if ($inL && !$inD) {
            $crLOnly++;
            continue;
        }
        if (!$inL && $inD) {
            $crDOnly++;
            continue;
        }
        $diffs = [];
        foreach ($courseFields as $f) {
            $lv = trim($legacyC[$id][$f] ?? '');
            $dv = trim($dbCourses[$id][$f] ?? '');
            if ($lv !== $dv) {
                $diffs[] = ['field' => $f, 'legacy' => mb_substr($lv, 0, 80), 'db' => mb_substr($dv, 0, 80)];
                $fieldCounts[$f] = ($fieldCounts[$f] ?? 0) + 1;
            }
        }
        if (empty($diffs)) {
            $crMatch++;
        } else {
            $crMismatch++;
            if (count($crDiffs) < 20) {
                $crDiffs[] = ['id' => $id, 'name' => mb_substr(trim($legacyC[$id]['CourseName']), 0, 50), 'diffs' => $diffs];
            }
        }
    }
    arsort($fieldCounts);
    $results['courses'] = [
        'total' => $crMatch + $crMismatch,
        'match' => $crMatch,
        'mismatch' => $crMismatch,
        'legacyOnly' => $crLOnly,
        'dbOnly' => $crDOnly,
        'fieldCounts' => $fieldCounts,
        'diffs' => $crDiffs,
    ];

    return $results;
}

/**
 * Compute overall summary from individual results.
 *
 * @param array $results
 * @return array
 */
function computeSummary(array $results): array
{
    $total = count($results);
    $passed = 0;
    $warned = 0;
    $failed = 0;
    $skipped = 0;

    foreach ($results as $r) {
        switch ($r['status']) {
            case 'PASS':
                $passed++;
                break;
            case 'WARN':
                $warned++;
                break;
            case 'FAIL':
            case 'ERROR':
                $failed++;
                break;
            default:
                $skipped++;
                break;
        }
    }

    if ($failed > 0) {
        $overall = 'FAIL';
    } elseif ($warned > 0) {
        $overall = 'WARN';
    } elseif ($passed === $total) {
        $overall = 'PASS';
    } else {
        $overall = 'INCOMPLETE';
    }

    return [
        'total'   => $total,
        'passed'  => $passed,
        'warned'  => $warned,
        'failed'  => $failed,
        'skipped' => $skipped,
        'overall' => $overall,
    ];
}
