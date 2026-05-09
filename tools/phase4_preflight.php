<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase 4 pre-flight audit (issue #78).
 *
 * Counts rows where the new person_id / created_by_id is NULL but the
 * legacy IDIR/text column is populated. Any non-zero result must be
 * resolved before Phase 4 makes the new id columns NOT NULL.
 *
 * Run:  php tools/phase4_preflight.php [--backfill]
 *
 * Without --backfill the tool only reports. With --backfill it attempts
 * a NOCASE IDIR → people.id lookup for any unfilled row, then re-counts.
 */

require_once __DIR__ . '/../includes/config.php';

$backfill = in_array('--backfill', $argv, true);

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$checks = [
    ['table' => 'api_tokens',                'idCol' => 'person_id',     'legacyCol' => 'idir'],
    ['table' => 'notification_digest_items', 'idCol' => 'person_id',     'legacyCol' => 'person_idir'],
    ['table' => 'courses_notes',             'idCol' => 'created_by_id', 'legacyCol' => 'created_by'],
    ['table' => 'course_scheduling_notes',   'idCol' => 'created_by_id', 'legacyCol' => 'created_by'],
    ['table' => 'scheduling_terms',          'idCol' => 'created_by_id', 'legacyCol' => 'created_by'],
    ['table' => 'leave_entries',             'idCol' => 'person_id',     'legacyCol' => 'person_idir'],
    ['table' => 'leave_entries',             'idCol' => 'created_by_id', 'legacyCol' => 'created_by'],
    ['table' => 'scheduling_assignments',    'idCol' => 'person_id',     'legacyCol' => 'IDIR'],
    ['table' => 'functions_people',          'idCol' => 'person_id',     'legacyCol' => 'person_idir'],
    ['table' => 'courses_people',            'idCol' => 'person_id',     'legacyCol' => 'IDIR'],
];

echo "=== Phase 4 pre-flight ===\n";
echo "Database: $dbFile\n";
echo "Mode:     " . ($backfill ? 'BACKFILL' : 'report only') . "\n\n";

$totalOrphans = 0;

foreach ($checks as $c) {
    $table = $c['table'];
    $idCol = $c['idCol'];
    $legacy = $c['legacyCol'];

    $tableCols = array_column(
        $db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
    if (!in_array($idCol, $tableCols, true) || !in_array($legacy, $tableCols, true)) {
        echo "  $table.$idCol vs $legacy: SKIP (column missing — earlier phase didn't run?)\n";
        continue;
    }

    $unfilled = (int)$db->query(
        "SELECT COUNT(*) FROM $table WHERE $idCol IS NULL AND $legacy IS NOT NULL AND $legacy != ''"
    )->fetchColumn();

    if ($backfill && $unfilled > 0) {
        $db->exec(
            "UPDATE $table SET $idCol = (SELECT p.id FROM people p WHERE LOWER(p.IDIR) = LOWER($table.$legacy))
             WHERE $idCol IS NULL AND $legacy IS NOT NULL"
        );
        $unfilled = (int)$db->query(
            "SELECT COUNT(*) FROM $table WHERE $idCol IS NULL AND $legacy IS NOT NULL AND $legacy != ''"
        )->fetchColumn();
    }

    $label = str_pad("$table.$idCol", 42);
    if ($unfilled === 0) {
        echo "  $label OK\n";
    } else {
        echo "  $label ORPHANS: $unfilled (legacy IDIR has no matching people row)\n";
        $totalOrphans += $unfilled;

        $sample = $db->query(
            "SELECT DISTINCT $legacy FROM $table WHERE $idCol IS NULL AND $legacy IS NOT NULL AND $legacy != ''
             ORDER BY $legacy LIMIT 10"
        )->fetchAll(PDO::FETCH_COLUMN);
        echo "    sample IDIRs: " . implode(', ', $sample) . "\n";
    }
}

echo "\n";
if ($totalOrphans === 0) {
    echo "Pre-flight clean. Safe to proceed with Phase 4 rebuilds.\n";
    exit(0);
}

echo "WARNING: $totalOrphans orphan row(s) across all tables.\n";
echo "These references point at IDIRs not in the people table.\n";
echo "Resolve before Phase 4 (delete orphans, add the missing people, or fix the IDIRs).\n";
exit(1);
