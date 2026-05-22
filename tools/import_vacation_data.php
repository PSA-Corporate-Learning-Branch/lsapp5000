<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Import future leave data from the Corporate Learning Branch staff vacation spreadsheet.
 *
 * Usage:
 *   php tools/import_vacation_data.php [path-to-xlsx]
 *
 * Options:
 *   --dry-run     Show what would be imported without writing to DB
 *   --from=YYYY-MM  Start importing from this month (default: current month)
 *   --seed-file   Also write a SQL seed file to database/vacation_seed.sql
 *
 * Skips WE (weekend) and STAT (holiday) codes — those are derived automatically.
 * Consolidates consecutive same-type leave days into date ranges.
 * Matches spreadsheet names to people.IDIR via exact/normalized name matching.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/vacation_service.php';

// ── CLI arguments ───────────────────────────────────────────────────────

$xlsxPath = null;
$dryRun = false;
$fromDate = date('Y-m') . '-01';
$writeSeedFile = false;

foreach ($argv as $i => $arg) {
    if ($i === 0) {
        continue;
    }
    if ($arg === '--dry-run') {
        $dryRun = true;
        continue;
    }
    if ($arg === '--seed-file') {
        $writeSeedFile = true;
        continue;
    }
    if (str_starts_with($arg, '--from=')) {
        $fromDate = substr($arg, 7) . '-01';
        continue;
    }
    if (!str_starts_with($arg, '--')) {
        $xlsxPath = $arg;
    }
}

if (!$xlsxPath) {
    $xlsxPath = __DIR__ . '/../../Corporate_Learning_Branch_staff vacation.xlsx';
}
if (!file_exists($xlsxPath)) {
    echo "File not found: $xlsxPath\n";
    exit(1);
}

// ── Connect to DB ───────────────────────────────────────────────────────

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->sqliteCreateFunction('audit_actor', fn () => 'import', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    if ($oldJson === null || $newJson === null) {
        return null;
    }
    $old = json_decode($oldJson, true) ?? [];
    $new = json_decode($newJson, true) ?? [];
    $diff = [];
    foreach ($old as $key => $val) {
        $newVal = $new[$key] ?? null;
        if ((string)($val ?? '') !== (string)($newVal ?? '')) {
            $diff[$key] = ['old' => $val, 'new' => $newVal];
        }
    }
    foreach ($new as $key => $val) {
        if (!array_key_exists($key, $old)) {
            $diff[$key] = ['old' => null, 'new' => $val];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

// ── Load leave types and people ─────────────────────────────────────────

$leaveTypeMap = [];
foreach ($db->query("SELECT id, code FROM leave_types")->fetchAll(PDO::FETCH_ASSOC) as $lt) {
    $leaveTypeMap[strtoupper($lt['code'])] = (int) $lt['id'];
}

// Build name → idir lookup from _people table
$peopleByName = [];
$stmt = $db->query("SELECT idir, name, preferred_name, last_name FROM _people WHERE status = 'Active'");
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
    $name = trim($p['name']);
    $peopleByName[normalizeName($name)] = $p['idir'];

    // Also index by preferred + last
    if (!empty($p['preferred_name']) && !empty($p['last_name'])) {
        $altName = trim($p['preferred_name']) . ' ' . trim($p['last_name']);
        $peopleByName[normalizeName($altName)] = $p['idir'];
    }
}

// ── Code mapping ────────────────────────────────────────────────────────

// Map spreadsheet codes to our leave_type codes
$codeMap = [
    'VAC' => 'VAC',
    'OTH' => 'OTH',
    'SUP' => 'SUP',
    'BILL66' => 'BILL66',
    'M/P/A' => 'PAR',
    'MPA' => 'PAR',
    'LWOP' => 'LWOP',
];

// Codes to skip (derived by the app, not stored as leave)
// EDO is auto-derived from flex_schedule on the person profile
$skipCodes = ['WE', 'STAT', '', 'EDO'];

// ── Parse XLSX ──────────────────────────────────────────────────────────

echo "Reading $xlsxPath...\n";

$zip = new ZipArchive();
if ($zip->open($xlsxPath) !== true) {
    echo "Could not open xlsx file.\n";
    exit(1);
}

// Shared strings
$ssXml = simplexml_load_string($zip->getFromName('xl/sharedStrings.xml'));
$strings = [];
foreach ($ssXml->si as $si) {
    $texts = [];
    if (isset($si->t)) {
        $texts[] = (string) $si->t;
    }
    if (isset($si->r)) {
        foreach ($si->r as $r) {
            $texts[] = (string) $r->t;
        }
    }
    $strings[] = implode('', $texts);
}

// Calendar sheet (sheet4)
$sheetXml = simplexml_load_string($zip->getFromName('xl/worksheets/sheet4.xml'));
$zip->close();

// Parse all rows into arrays
$allRows = [];
foreach ($sheetXml->sheetData->row as $row) {
    $rowNum = (int) $row['r'];
    $cells = [];
    foreach ($row->c as $c) {
        $ref = (string) $c['r'];
        $type = (string) $c['t'];
        $val = (string) $c->v;
        if ($type === 's') {
            $val = $strings[(int) $val] ?? $val;
        }
        // Extract column letter and row from ref (e.g., "E3207")
        preg_match('/^([A-Z]+)(\d+)$/', $ref, $m);
        $col = $m[1];
        $cells[$col] = $val;
    }
    $allRows[$rowNum] = $cells;
}

// ── Identify month blocks and extract leave data ────────────────────────

$monthBlocks = [];
$rowNums = array_keys($allRows);
sort($rowNums);

$currentMonth = null;
$dayNumbers = [];

foreach ($rowNums as $rowNum) {
    $cells = $allRows[$rowNum];
    $bVal = trim($cells['B'] ?? '');
    $dVal = trim($cells['D'] ?? '');

    // Month header row: B=DATE, D=MONTH_NAME YEAR
    if ($bVal === 'DATE' && preg_match('/^([A-Z]+)\s+(\d{4})$/i', $dVal, $m)) {
        $monthName = $m[1];
        $year = (int) $m[2];
        $monthNum = monthNameToNumber($monthName);
        if ($monthNum === null) {
            continue;
        }

        $monthKey = sprintf('%04d-%02d', $year, $monthNum);
        $currentMonth = $monthKey;

        // Day numbers are in columns E, F, G, ... starting from day 1
        $dayNumbers = [];
        foreach ($cells as $col => $val) {
            if ($col <= 'D') {
                continue;
            }
            $dayNum = (int) $val;
            if ($dayNum >= 1 && $dayNum <= 31) {
                $dayNumbers[$col] = $dayNum;
            }
        }
        $monthBlocks[$currentMonth] = [
            'row' => $rowNum,
            'dayColumns' => $dayNumbers,
            'people' => [],
        ];
        continue;
    }

    // Day-of-week row: B=DAY — skip
    if ($bVal === 'DAY') {
        continue;
    }

    // Person row: D has a name, and we have a current month
    if ($currentMonth === null || $dVal === '' || $dVal === '(Vacant)') {
        continue;
    }

    // Skip if this looks like a header/divider rather than a person
    if (preg_match('/^MONTH\s+HEADINGS/i', $dVal)) {
        continue;
    }

    // Clean the name: remove parenthetical notes like "(TA till Mar 31/20)"
    $cleanName = preg_replace('/\s*\(.*$/', '', $dVal);
    $cleanName = trim($cleanName);
    if ($cleanName === '' || $cleanName === '(Vacant)') {
        continue;
    }

    // Extract leave codes for each day
    $dayCodes = [];
    foreach ($monthBlocks[$currentMonth]['dayColumns'] as $col => $dayNum) {
        $code = trim($cells[$col] ?? '');
        if ($code !== '') {
            $dayCodes[$dayNum] = $code;
        }
    }

    $monthBlocks[$currentMonth]['people'][] = [
        'name' => $cleanName,
        'originalName' => $dVal,
        'dayCodes' => $dayCodes,
    ];
}

// ── Filter to future months and process ─────────────────────────────────

$fromMonth = substr($fromDate, 0, 7);
echo "Importing from $fromMonth onwards...\n";

$allLeaveRecords = []; // Final consolidated records
$unmatchedNames = [];
$unmatchedCodes = [];
$stats = ['matched' => 0, 'unmatched' => 0, 'entries' => 0, 'skipped_codes' => 0];

foreach ($monthBlocks as $monthKey => $block) {
    if ($monthKey < $fromMonth) {
        continue;
    }

    $year = (int) substr($monthKey, 0, 4);
    $month = (int) substr($monthKey, 5, 2);
    $daysInMonth = (int) date('t', mktime(0, 0, 0, $month, 1, $year));

    foreach ($block['people'] as $person) {
        $normalized = normalizeName($person['name']);
        $idir = $peopleByName[$normalized] ?? null;

        if (!$idir) {
            $unmatchedNames[$person['name']] = ($unmatchedNames[$person['name']] ?? 0) + 1;
            $stats['unmatched']++;
            continue;
        }
        $stats['matched']++;

        // Process each day's code
        $dayLeave = []; // dayNum => ['code' => canonical, 'portion' => full|am|pm]
        foreach ($person['dayCodes'] as $dayNum => $rawCode) {
            if ($dayNum < 1 || $dayNum > $daysInMonth) {
                continue;
            }

            $parsed = parseLeaveCode($rawCode, $codeMap, $skipCodes);
            if ($parsed === null) {
                continue;
            }
            if ($parsed === false) {
                $unmatchedCodes[$rawCode] = ($unmatchedCodes[$rawCode] ?? 0) + 1;
                $stats['skipped_codes']++;
                continue;
            }

            $dayLeave[$dayNum] = $parsed;
        }

        // Consolidate consecutive same-type days into ranges
        $ranges = consolidateRanges($dayLeave, $year, $month);
        foreach ($ranges as $range) {
            $typeId = $leaveTypeMap[$range['code']] ?? null;
            if (!$typeId) {
                continue;
            }

            $allLeaveRecords[] = [
                'person_idir' => $idir,
                'leave_type_id' => $typeId,
                'leave_code' => $range['code'],
                'start_date' => $range['start_date'],
                'end_date' => $range['end_date'],
                'start_portion' => $range['start_portion'],
                'end_portion' => $range['end_portion'],
            ];
            $stats['entries']++;
        }
    }
}

// ── Report ──────────────────────────────────────────────────────────────

echo "\n=== Import Summary ===\n";
echo "Person-months matched: {$stats['matched']}\n";
echo "Person-months unmatched: {$stats['unmatched']}\n";
echo "Leave entries to import: {$stats['entries']}\n";
echo "Unrecognized codes skipped: {$stats['skipped_codes']}\n";

if ($unmatchedNames) {
    echo "\nUnmatched names (need manual mapping):\n";
    arsort($unmatchedNames);
    foreach ($unmatchedNames as $name => $count) {
        echo "  $name ($count months)\n";
    }
}

if ($unmatchedCodes) {
    echo "\nUnrecognized leave codes:\n";
    arsort($unmatchedCodes);
    foreach ($unmatchedCodes as $code => $count) {
        echo "  \"$code\" ($count occurrences)\n";
    }
}

// ── Write to database ───────────────────────────────────────────────────

if ($dryRun) {
    echo "\n[DRY RUN] No changes written.\n";
    // Show first 20 entries as sample
    echo "\nSample entries:\n";
    foreach (array_slice($allLeaveRecords, 0, 20) as $r) {
        echo "  {$r['person_idir']}: {$r['leave_code']} {$r['start_date']} to {$r['end_date']}";
        if ($r['start_portion'] !== 'full') {
            echo " (start: {$r['start_portion']})";
        }
        if ($r['end_portion'] !== 'full') {
            echo " (end: {$r['end_portion']})";
        }
        echo "\n";
    }
} else {
    echo "\nWriting to database...\n";

    // Clear existing imported entries in the date range
    $minDate = $allLeaveRecords ? min(array_column($allLeaveRecords, 'start_date')) : null;
    if ($minDate) {
        $deleted = $db->prepare("DELETE FROM leave_entries WHERE source = 'import' AND start_date >= ?");
        $deleted->execute([$minDate]);
        $deletedCount = $deleted->rowCount();
        if ($deletedCount > 0) {
            echo "Cleared $deletedCount existing imported entries from $minDate onwards.\n";
        }
    }

    // Phase 4: person_id is NOT NULL FK; created_by_id stays nullable for imports.
    $personIdLookup = $db->prepare("SELECT id FROM _people WHERE idir = :idir COLLATE NOCASE");

    $insert = $db->prepare(
        "INSERT INTO leave_entries (person_id, leave_type_id, start_date, end_date,"
        . " start_portion, end_portion, notes, source, created_by_id)"
        . " VALUES (?, ?, ?, ?, ?, ?, 'Imported from vacation spreadsheet', 'import', NULL)"
    );

    $imported = 0;
    foreach ($allLeaveRecords as $r) {
        $personIdLookup->execute([':idir' => $r['person_idir']]);
        $personPk = $personIdLookup->fetchColumn();
        if ($personPk === false) {
            echo "  Warning: skipping {$r['person_idir']} {$r['start_date']}: no people row\n";
            continue;
        }
        try {
            $insert->execute([
                (int)$personPk,
                $r['leave_type_id'],
                $r['start_date'],
                $r['end_date'],
                $r['start_portion'],
                $r['end_portion'],
            ]);
            $imported++;
        } catch (PDOException $e) {
            echo "  Warning: Failed to insert {$r['person_idir']} {$r['start_date']}: {$e->getMessage()}\n";
        }
    }
    echo "Imported $imported leave entries.\n";
}

// ── Write seed file ─────────────────────────────────────────────────────

if ($writeSeedFile) {
    $seedPath = __DIR__ . '/../import-data/vacation_seed.sql';
    $lines = ["-- Vacation leave data imported from spreadsheet on " . date('Y-m-d H:i:s')];
    $lines[] = "-- Source: Corporate_Learning_Branch_staff vacation.xlsx";
    $lines[] = "-- From: $fromMonth onwards";
    $lines[] = "-- Entries: {$stats['entries']}";
    $lines[] = "";
    $lines[] = "DELETE FROM leave_entries WHERE source = 'import';";
    $lines[] = "";

    foreach ($allLeaveRecords as $r) {
        $idir = str_replace("'", "''", $r['person_idir']);
        // Resolve person_id at write time so the seed file is valid against the
        // current _people table. Skip rows whose idir doesn't resolve.
        $lines[] = "INSERT INTO leave_entries (person_id, leave_type_id, start_date, end_date, start_portion, end_portion, notes, source, created_by_id)"
            . " SELECT id, {$r['leave_type_id']}, '{$r['start_date']}', '{$r['end_date']}', '{$r['start_portion']}', '{$r['end_portion']}',"
            . " 'Imported from vacation spreadsheet', 'import', NULL"
            . " FROM _people WHERE idir = '$idir' COLLATE NOCASE;";
    }

    file_put_contents($seedPath, implode("\n", $lines) . "\n");
    echo "\nSeed file written to $seedPath\n";
}

echo "\nDone.\n";

// ── Helper functions ────────────────────────────────────────────────────

function normalizeName(string $name): string
{
    $name = mb_strtolower(trim($name));
    $name = preg_replace('/\s+/', ' ', $name);
    // Remove accents
    $name = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
    return $name;
}

function monthNameToNumber(string $name): ?int
{
    $map = [
        'JANUARY' => 1, 'FEBRUARY' => 2, 'MARCH' => 3, 'APRIL' => 4,
        'MAY' => 5, 'JUNE' => 6, 'JULY' => 7, 'AUGUST' => 8,
        'SEPTEMBER' => 9, 'OCTOBER' => 10, 'NOVEMBER' => 11, 'DECEMBER' => 12,
    ];
    return $map[strtoupper($name)] ?? null;
}

/**
 * Parse a raw leave code from the spreadsheet.
 * Returns: ['code' => canonical, 'portion' => 'full'|'am'|'pm'] or null (skip) or false (unknown).
 */
function parseLeaveCode(string $raw, array $codeMap, array $skipCodes): array|null|false
{
    $raw = trim($raw);
    $upper = strtoupper($raw);

    // Skip weekends, stats, empty
    if (in_array($upper, $skipCodes, true)) {
        return null;
    }

    // Half-day patterns: "1/2 VAC", ".5 VAC", "1/2VAC", "VAC (AM only)", etc.
    $isHalf = false;
    $cleaned = $raw;

    if (preg_match('/^(?:1\/2\s*|\.5\s*|half\s+(?:day\s+)?)/i', $cleaned, $m)) {
        $isHalf = true;
        $cleaned = substr($cleaned, strlen($m[0]));
    }

    // Check for "(AM only)" or "(PM only)" or trailing AM/PM
    $portion = 'full';
    if ($isHalf) {
        $portion = 'am'; // default half-day to AM
    }
    if (preg_match('/\(?\s*(AM|PM)\s*(?:only)?\s*\)?$/i', $cleaned, $m)) {
        $portion = strtolower($m[1]);
        $cleaned = preg_replace('/\s*\(?\s*(AM|PM)\s*(?:only)?\s*\)?\s*$/i', '', $cleaned);
    }

    // Also handle ", 1/2 day" suffix
    if (preg_match('/[,\s]+1\/2\s*day$/i', $cleaned)) {
        $isHalf = true;
        $portion = $portion === 'full' ? 'am' : $portion;
        $cleaned = preg_replace('/[,\s]+1\/2\s*day$/i', '', $cleaned);
    }

    $cleanedUpper = strtoupper(trim($cleaned));

    // Direct code match
    if (isset($codeMap[$cleanedUpper])) {
        return ['code' => $codeMap[$cleanedUpper], 'portion' => $portion];
    }

    // Try the original uppercase (for codes like M/P/A)
    if (isset($codeMap[$upper])) {
        return ['code' => $codeMap[$upper], 'portion' => $portion];
    }

    // Strip trailing ? (tentative)
    $noQuestion = rtrim($cleanedUpper, '?');
    if ($noQuestion !== $cleanedUpper && isset($codeMap[$noQuestion])) {
        return ['code' => $codeMap[$noQuestion], 'portion' => $portion];
    }

    // Unknown code
    return false;
}

/**
 * Consolidate day-level leave into date ranges.
 * Consecutive days with the same code get merged.
 * Half-day portions only apply to first/last day of a range.
 */
function consolidateRanges(array $dayLeave, int $year, int $month): array
{
    if (empty($dayLeave)) {
        return [];
    }

    ksort($dayLeave);
    $ranges = [];
    $currentRange = null;

    foreach ($dayLeave as $dayNum => $info) {
        $dateStr = sprintf('%04d-%02d-%02d', $year, $month, $dayNum);

        // Skip weekends — they shouldn't create leave entries
        $dow = (int) (new DateTime($dateStr))->format('N');
        if ($dow >= 6) {
            continue;
        }

        if ($currentRange === null) {
            $currentRange = [
                'code' => $info['code'],
                'start_date' => $dateStr,
                'end_date' => $dateStr,
                'start_portion' => $info['portion'],
                'end_portion' => $info['portion'],
                'last_day' => $dayNum,
            ];
            continue;
        }

        // Check if this day continues the current range
        // Must be same code and adjacent working day (allow weekend gaps)
        $dayGap = $dayNum - $currentRange['last_day'];
        $sameCode = $info['code'] === $currentRange['code'];

        if ($sameCode && $dayGap <= 3) { // allow up to 3-day gap (weekend + friday→monday)
            $currentRange['end_date'] = $dateStr;
            $currentRange['end_portion'] = $info['portion'];
            $currentRange['last_day'] = $dayNum;
        } else {
            // Close current range and start new one
            unset($currentRange['last_day']);
            $ranges[] = $currentRange;
            $currentRange = [
                'code' => $info['code'],
                'start_date' => $dateStr,
                'end_date' => $dateStr,
                'start_portion' => $info['portion'],
                'end_portion' => $info['portion'],
                'last_day' => $dayNum,
            ];
        }
    }

    if ($currentRange !== null) {
        unset($currentRange['last_day']);
        $ranges[] = $currentRange;
    }

    return $ranges;
}
