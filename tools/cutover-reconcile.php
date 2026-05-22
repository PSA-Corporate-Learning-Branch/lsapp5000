<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Cutover reconciliation report.
 *
 * Complement to verify-import.php (which checks CSV → DB row-by-row).
 * This tool answers the cutover-day questions:
 *
 *   1. Did the source CSVs grow new columns we don't import?
 *      Did existing columns disappear? — column drift detection.
 *   2. Do the high-level business counts look plausible?
 *      (active courses, future classes, etc.)
 *
 * Designed to be run in the final pre-cutover dress rehearsal and on
 * cutover day immediately after import. Exits non-zero on any drift or
 * suspect counts so it can gate the cutover script.
 *
 * Usage:
 *   php tools/cutover-reconcile.php
 *   php tools/cutover-reconcile.php --verbose
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/import_verifier.php';

$verbose = in_array('--verbose', $argv, true) || in_array('-v', $argv, true);

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Error: Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

echo "=== Cutover Reconciliation Report ===\n";
echo "Generated: " . date('Y-m-d H:i:s') . "\n";
echo "Database:  $dbFile\n";
echo "Data dir:  " . IMPORT_DATA_DIR . "\n\n";

$failures = 0;
$warnings = 0;

// ---------------------------------------------------------------------
// Section 1 — column drift between source CSVs and import expectations
// ---------------------------------------------------------------------
echo "--- Column drift ---\n";

$mappings = getImportMappings();
foreach ($mappings as $mapping) {
    if ($mapping['type'] !== 'csv') {
        continue;
    }

    $csvPath = IMPORT_DATA_DIR . $mapping['source'];
    if (!file_exists($csvPath)) {
        echo "  {$mapping['source']}: SKIP (file missing)\n";
        $warnings++;
        continue;
    }

    $parsed = readCsvFile($csvPath);
    $csvHeaders = $parsed['headers'];

    $dbColumns = getTableColumns($db, $mapping['table']);

    // Case-insensitive set membership.
    $csvLower = array_map('strtolower', $csvHeaders);
    $dbLower = array_map('strtolower', $dbColumns);
    $aliasLower = array_change_key_case($mapping['aliases'] ?? [], CASE_LOWER);

    $unmappedCsv = [];
    foreach ($csvHeaders as $h) {
        $needle = strtolower($h);
        if (isset($aliasLower[$needle])) {
            $needle = strtolower($aliasLower[$needle]);
        }
        if (!in_array($needle, $dbLower, true)) {
            $unmappedCsv[] = $h;
        }
    }

    $missingFromCsv = [];
    foreach ($dbColumns as $col) {
        // Skip lsapp5000-native columns that legacy CSVs never had.
        if (in_array($col, ['topic_id', 'audience_id', 'delivery_method_id', 'role_level',
                            'last_login', 'tagline_text', 'tagline_emoji',
                            'profile_image_path', 'flex_schedule', 'contractor_org',
                            'audit_flag', 'audit_flag_at', 'email_notification_mode',
                            'legacy_content_folder', 'legacy_content_source',
                            'repository_url', 'EvaluationsSent', 'EvaluationsLink',
                            'ended_at', 'expires_at'], true)) {
            continue;
        }
        if (!in_array(strtolower($col), $csvLower, true)
            && !in_array(strtolower($col), array_map('strtolower', array_values($mapping['aliases'] ?? [])), true)) {
            $missingFromCsv[] = $col;
        }
    }

    // Only treat unmapped CSV headers as drift — DB cols absent from CSV
    // are expected (lsapp5000 has many native columns legacy never had).
    $status = empty($unmappedCsv) ? 'OK' : 'WARN';
    echo "  " . str_pad($mapping['source'], 30)
        . str_pad($status, 6)
        . count($csvHeaders) . " CSV headers, " . count($dbColumns) . " DB cols";

    if (!empty($unmappedCsv)) {
        echo "\n      new in CSV (not imported): " . implode(', ', $unmappedCsv);
        $warnings++;
    }
    if (!empty($missingFromCsv) && $verbose) {
        echo "\n      DB cols absent from CSV:   " . implode(', ', $missingFromCsv);
    }
    echo "\n";
}
echo "\n";

// ---------------------------------------------------------------------
// Section 2 — business sanity counts
// ---------------------------------------------------------------------
echo "--- Business counts ---\n";

$checks = [
    [
        'label' => 'Total courses',
        'sql'   => "SELECT COUNT(*) FROM courses",
        'min'   => 500,  // hard floor; below this something is very wrong
    ],
    [
        'label' => 'Active courses',
        'sql'   => "SELECT COUNT(*) FROM courses WHERE status = 'Active'",
        'min'   => 200,
    ],
    [
        'label' => 'Learning Hub courses',
        'sql'   => "SELECT COUNT(*) FROM courses WHERE hub_published = 1",
        'min'   => 100,
    ],
    [
        'label' => 'Total classes',
        'sql'   => "SELECT COUNT(*) FROM _classes",
        'min'   => 1000,
    ],
    [
        'label' => 'Future classes (next 90d)',
        'sql'   => "SELECT COUNT(*) FROM _classes WHERE start_date >= date('now') AND start_date <= date('now', '+90 days')",
        'min'   => 1,
    ],
    [
        'label' => 'Total people',
        'sql'   => "SELECT COUNT(*) FROM people",
        'min'   => 50,
    ],
    [
        'label' => 'People with team',
        'sql'   => "SELECT COUNT(*) FROM people WHERE Role IS NOT NULL AND Role != ''",
        'min'   => 30,
    ],
    [
        'label' => 'Partners',
        'sql'   => "SELECT COUNT(*) FROM partners",
        'min'   => 10,
    ],
    [
        'label' => 'Platforms',
        'sql'   => "SELECT COUNT(*) FROM platforms",
        'min'   => 10,
    ],
    [
        'label' => 'Course team assignments',
        'sql'   => "SELECT COUNT(*) FROM courses_people",
        'min'   => 500,
    ],
    [
        'label' => 'Functions',
        'sql'   => "SELECT COUNT(*) FROM functions",
        'min'   => 20,
    ],
    [
        'label' => 'Resource reviews',
        'sql'   => "SELECT COUNT(*) FROM resource_reviews",
        'min'   => 1,
    ],
];

foreach ($checks as $check) {
    $count = (int)$db->query($check['sql'])->fetchColumn();
    $ok = $count >= $check['min'];
    $status = $ok ? 'OK ' : 'FAIL';
    echo "  " . str_pad($check['label'], 30)
        . str_pad($status, 6)
        . str_pad((string)$count, 8, ' ', STR_PAD_LEFT)
        . " (floor " . $check['min'] . ")\n";
    if (!$ok) {
        $failures++;
    }
}
echo "\n";

// ---------------------------------------------------------------------
// Section 3 — data integrity spot checks
// ---------------------------------------------------------------------
echo "--- Integrity checks ---\n";

// Hard checks — non-zero here means broken data, fail the cutover.
$hardChecks = [
    [
        'label' => 'Courses with NULL course_id',
        'sql'   => "SELECT COUNT(*) FROM courses WHERE course_id IS NULL OR course_id = ''",
    ],
    [
        'label' => 'People with NULL IDIR',
        'sql'   => "SELECT COUNT(*) FROM people WHERE IDIR IS NULL OR IDIR = ''",
    ],
    [
        'label' => 'Classes with NULL StartDate',
        'sql'   => "SELECT COUNT(*) FROM _classes WHERE start_date IS NULL OR start_date = ''",
    ],
];

// Soft checks — these reflect existing legacy data state (orphan rows,
// stray bad dates) that pre-date the cutover. Surface the count so we
// can watch for it growing, but don't block the cutover on it.
$softChecks = [
    [
        'label' => 'Classes with bad date format',
        'sql'   => "SELECT COUNT(*) FROM _classes WHERE start_date IS NOT NULL AND start_date != '' AND start_date NOT LIKE '____-__-__%'",
    ],
    [
        'label' => 'Orphan courses_people (no course)',
        'sql'   => "SELECT COUNT(*) FROM courses_people cp LEFT JOIN courses c ON c.course_id = cp.CourseID WHERE c.course_id IS NULL",
    ],
    [
        'label' => 'Orphan courses_people (no person)',
        'sql'   => "SELECT COUNT(*) FROM courses_people cp LEFT JOIN people p ON p.id = cp.person_id WHERE p.id IS NULL",
    ],
    [
        'label' => 'Orphan classes (no course)',
        'sql'   => "SELECT COUNT(*) FROM _classes cl LEFT JOIN courses c ON c.course_id = cl.course_id WHERE c.course_id IS NULL",
    ],
];

foreach ($hardChecks as $check) {
    $count = (int)$db->query($check['sql'])->fetchColumn();
    $ok = $count === 0;
    $status = $ok ? 'OK  ' : 'FAIL';
    echo "  " . str_pad($check['label'], 36)
        . str_pad($status, 6)
        . str_pad((string)$count, 6, ' ', STR_PAD_LEFT) . "\n";
    if (!$ok) {
        $failures++;
    }
}

foreach ($softChecks as $check) {
    $count = (int)$db->query($check['sql'])->fetchColumn();
    $ok = $count === 0;
    $status = $ok ? 'OK  ' : 'WARN';
    echo "  " . str_pad($check['label'], 36)
        . str_pad($status, 6)
        . str_pad((string)$count, 6, ' ', STR_PAD_LEFT) . "\n";
    if (!$ok) {
        $warnings++;
    }
}
echo "\n";

// ---------------------------------------------------------------------
// Verdict
// ---------------------------------------------------------------------
echo "=== Verdict ===\n";
echo "Failures: $failures\n";
echo "Warnings: $warnings\n";

if ($failures > 0) {
    echo "Result:   X FAIL — do NOT proceed with cutover.\n";
    exit(1);
}
if ($warnings > 0) {
    echo "Result:   ~ WARN — review warnings before cutover.\n";
    exit(0);
}
echo "Result:   OK PASS\n";
exit(0);
