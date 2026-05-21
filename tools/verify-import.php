<?php

/**
 * Import Verification CLI Tool
 *
 * Verifies that CSV/JSON source data was correctly imported into the SQLite database.
 *
 * Usage:
 *   php tools/verify-import.php                  # Verify all tables
 *   php tools/verify-import.php --verbose         # Detailed output
 *   php tools/verify-import.php --table=people    # Verify single table
 *   php tools/verify-import.php --table=courses --verbose
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/import_verifier.php';

// Parse CLI arguments
$verbose = false;
$singleTable = null;

foreach ($argv as $arg) {
    if ($arg === '--verbose' || $arg === '-v') {
        $verbose = true;
    }
    if (strpos($arg, '--table=') === 0) {
        $singleTable = substr($arg, 8);
    }
}

// Connect to database
$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Error: Database not found at $dbFile\n";
    echo "Run ./scripts/setup.sh first to create the database.\n";
    exit(1);
}

try {
    $db = new PDO("sqlite:$dbFile");
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    echo "Error: Cannot connect to database: " . $e->getMessage() . "\n";
    exit(1);
}

// Header
$now = date('Y-m-d H:i:s');
echo "=== Import Verification Report ===\n";
echo "Generated: $now\n";
echo "Database:  $dbFile\n";
echo "Data dir:  " . IMPORT_DATA_DIR . "\n";
if ($singleTable) {
    echo "Table:     $singleTable\n";
}
if ($verbose) {
    echo "Mode:      verbose\n";
}
echo "\n";

// Run verifications
$results = runAllVerifications($db, $singleTable, $verbose);

if (empty($results)) {
    if ($singleTable) {
        echo "Error: No mapping found for table '$singleTable'.\n";
        echo "Available tables: ";
        $mappings = getImportMappings();
        echo implode(', ', array_map(fn($m) => $m['table'], $mappings)) . "\n";
    } else {
        echo "Error: No import mappings configured.\n";
    }
    exit(1);
}

// Print detailed results
foreach ($results as $r) {
    $sourceLabel = $r['source'] . ' -> ' . $r['table'];
    echo "--- {$r['table']} ({$r['source']} -> {$r['table']}) ---\n";

    if ($r['error'] && $r['status'] === 'MISSING') {
        echo "  File:            MISSING ({$r['source']})\n";
        echo "  Status:          ! MISSING\n\n";
        continue;
    }

    if ($r['error'] && $r['status'] === 'ERROR') {
        echo "  Error:           {$r['error']}\n";
        echo "  Status:          X ERROR\n\n";
        continue;
    }

    echo "  Source rows:     {$r['sourceRows']}\n";

    if (count($r['duplicates']) > 0) {
        $dupCount = count($r['duplicates']);
        $totalDups = $r['duplicatesTruncated'] ?? $dupCount;
        $dupPKs = array_map(fn($d) => $d['pk'], array_slice($r['duplicates'], 0, 5));
        echo "  Unique PKs:     {$r['uniquePKs']} ($totalDups duplicate" . ($totalDups > 1 ? 's' : '') . ": " . implode(', ', $dupPKs) . ($totalDups > 5 ? ', ...' : '') . ")\n";
    } else {
        echo "  Unique PKs:     {$r['uniquePKs']}\n";
    }

    echo "  DB rows:         {$r['dbRows']}\n";

    $matchIcon = $r['rowCountMatch'] ? 'OK' : 'X ';
    echo "  Row count:       $matchIcon " . ($r['rowCountMatch'] ? 'MATCH' : 'MISMATCH (expected ' . $r['uniquePKs'] . ', got ' . $r['dbRows'] . ')') . "\n";

    echo "  Columns mapped:  {$r['columnsMapped']}/{$r['columnsTotal']}\n";

    if (!empty($r['columnsDropped'])) {
        echo "  Columns dropped: " . count($r['columnsDropped']) . " (" . implode(', ', $r['columnsDropped']) . ")\n";
    } else {
        echo "  Columns dropped: 0\n";
    }

    echo "  Field checks:    {$r['fieldVerified']}/{$r['fieldChecks']} rows verified\n";

    $mismatchTotal = $r['mismatchesTruncated'] ?? count($r['mismatches']);
    echo "  Mismatches:      $mismatchTotal\n";

    if (!empty($r['mismatches'])) {
        foreach ($r['mismatches'] as $m) {
            $csvDisplay = $m['csv'] === null ? 'NULL' : '"' . mb_substr((string)$m['csv'], 0, 40) . '"';
            $dbDisplay = $m['db'] === null ? 'NULL' : '"' . mb_substr((string)$m['db'], 0, 40) . '"';
            $note = $m['note'] ? " ({$m['note']})" : '';
            echo "    {$m['pk']}: {$m['column']} CSV=$csvDisplay DB=$dbDisplay$note\n";
        }
        if (isset($r['mismatchesTruncated']) && $r['mismatchesTruncated'] > count($r['mismatches'])) {
            echo "    ... and " . ($r['mismatchesTruncated'] - count($r['mismatches'])) . " more (use --verbose to see all)\n";
        }
    }

    // FK issues
    if (!empty($r['fkIssues'])) {
        echo "  FK issues:\n";
        foreach ($r['fkIssues'] as $fk) {
            $detail = !empty($fk['error'])
                ? "check failed ({$fk['error']})"
                : "{$fk['count']} orphaned rows";
            echo "    {$fk['column']} -> {$fk['refTable']}.{$fk['refCol']}: $detail\n";
        }
    }

    // Related table (partner_contacts)
    if (isset($r['relatedTable']) && $r['relatedTable']) {
        echo "  Related:         {$r['relatedTable']} — source: {$r['relatedSourceRows']}, DB: {$r['relatedDbRows']}";
        echo ($r['relatedMatch'] ? ' OK MATCH' : ' X MISMATCH') . "\n";
    }

    // Determine status display
    $statusLine = "  Status:          ";
    switch ($r['status']) {
        case 'PASS':
            $statusLine .= "OK PASS";
            break;
        case 'WARN':
            $expectedCount = 0;
            foreach ($r['mismatches'] as $m) {
                if (!empty($m['expected'])) {
                    $expectedCount++;
                }
            }
            $warnReason = [];
            if ($expectedCount > 0) {
                $warnReason[] = "$expectedCount expected transforms";
            }
            if (!$r['rowCountMatch']) {
                $warnReason[] = "row count mismatch";
            }
            $statusLine .= "~  WARN (" . implode(', ', $warnReason) . ")";
            break;
        case 'FAIL':
            $unexpectedCount = 0;
            foreach ($r['mismatches'] as $m) {
                if (empty($m['expected'])) {
                    $unexpectedCount++;
                }
            }
            $statusLine .= "X  FAIL ($unexpectedCount unexpected mismatches)";
            break;
        default:
            $statusLine .= "{$r['statusIcon']}  {$r['status']}";
    }
    echo "$statusLine\n\n";
}

// Summary table
$summary = computeSummary($results);

echo "=== SUMMARY ===\n";
echo str_pad('Table', 35) . str_pad('Source', 8) . str_pad('DB', 8) . str_pad('Match', 8) . "Status\n";
echo str_repeat('-', 75) . "\n";

foreach ($results as $r) {
    $statusDisplay = match ($r['status']) {
        'PASS'    => 'OK PASS',
        'WARN'    => '~  WARN',
        'FAIL'    => 'X  FAIL',
        'MISSING' => '!  MISSING',
        'ERROR'   => 'X  ERROR',
        default   => '-  SKIP',
    };

    echo str_pad($r['table'], 35)
        . str_pad((string)$r['uniquePKs'], 8)
        . str_pad((string)$r['dbRows'], 8)
        . str_pad((string)$r['fieldVerified'], 8)
        . $statusDisplay . "\n";
}

echo str_repeat('-', 75) . "\n";
echo "Overall: {$summary['passed']} passed, {$summary['warned']} warnings, {$summary['failed']} failed, {$summary['skipped']} skipped\n";

$overallIcon = match ($summary['overall']) {
    'PASS' => 'OK',
    'WARN' => '~ ',
    'FAIL' => 'X ',
    default => '- ',
};
echo "Result:  $overallIcon {$summary['overall']}\n";

exit($summary['failed'] > 0 ? 1 : 0);
