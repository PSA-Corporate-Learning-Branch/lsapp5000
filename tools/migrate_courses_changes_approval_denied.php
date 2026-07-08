<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: widen the courses_changes.approval_status CHECK constraint to
 * accept 'Denied'.
 *
 * The legacy app's change-request forms have always offered "Denied", and the
 * new app's own create/edit forms offer it too — but the CHECK added by
 * migrate_check_constraints.php only allowed ('Pending', 'Approved',
 * 'On Hold', 'Not Required', ''). The first legacy change request actually
 * denied made the nightly legacy import throw and roll back wholesale.
 *
 * SQLite cannot ALTER a CHECK constraint, so this rebuilds the table:
 * copy the live CREATE TABLE from sqlite_master with the CHECK widened,
 * INSERT-SELECT the rows across (canonicalizing any legacy variants:
 * 'Pending Approval' -> 'Pending', 'Rejected' -> 'Denied'), then swap the
 * tables and re-apply the table's indexes and audit triggers verbatim from
 * sqlite_master.
 *
 * foreign_keys is switched OFF for the swap (child tables reference
 * courses_changes(changeid) ON DELETE CASCADE) and restored afterwards with a
 * foreign_key_check.
 *
 * Idempotent: exits early when the CHECK already contains 'Denied'.
 * Run once: php tools/migrate_courses_changes_approval_denied.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

$tableSql = $db->query(
    "SELECT sql FROM sqlite_master WHERE type='table' AND name='courses_changes'"
)->fetchColumn();

if (!is_string($tableSql) || $tableSql === '') {
    fwrite(STDERR, "courses_changes table not found.\n");
    exit(1);
}

$newCheck = "approval_status TEXT CHECK(approval_status IN ('Pending', 'Approved', 'On Hold', 'Not Required', 'Denied', ''))";
$checkPattern = '/approval_status\s+TEXT\s+CHECK\s*\(\s*approval_status\s+IN\s*\([^()]*\)\s*\)/i';

if (!preg_match($checkPattern, $tableSql, $currentCheck)) {
    fwrite(STDERR, "Could not locate the approval_status CHECK constraint in the courses_changes DDL — schema drift?\n");
    fwrite(STDERR, "Current DDL:\n$tableSql\n");
    exit(1);
}

if (stripos($currentCheck[0], "'Denied'") !== false) {
    echo "approval_status CHECK already allows 'Denied'; migration appears complete.\n";
    exit(0);
}

// Capture the table's indexes and triggers before the swap so they can be
// re-applied verbatim (DROP TABLE removes them).
$indexSqls = $db->query(
    "SELECT sql FROM sqlite_master WHERE type='index' AND tbl_name='courses_changes' AND sql IS NOT NULL"
)->fetchAll(PDO::FETCH_COLUMN);
$triggerSqls = $db->query(
    "SELECT sql FROM sqlite_master WHERE type='trigger' AND tbl_name='courses_changes' AND sql IS NOT NULL"
)->fetchAll(PDO::FETCH_COLUMN);

$newTableSql = preg_replace($checkPattern, $newCheck, $tableSql, 1);
$newTableSql = preg_replace(
    '/^CREATE TABLE (IF NOT EXISTS\s+)?["`]?courses_changes["`]?/i',
    'CREATE TABLE _courses_changes_new',
    $newTableSql,
    1,
    $renamed
);
if ($renamed !== 1) {
    fwrite(STDERR, "Could not rename the CREATE TABLE statement — schema drift?\n");
    exit(1);
}

// Copy column-by-column, canonicalizing approval_status variants that predate
// (or evade) the CHECK so the copy cannot violate the new constraint.
$columns = array_column(
    $db->query("PRAGMA table_info(courses_changes)")->fetchAll(PDO::FETCH_ASSOC),
    'name'
);
$selectCols = array_map(function (string $col): string {
    if ($col === 'approval_status') {
        return "CASE approval_status"
            . " WHEN 'Pending Approval' THEN 'Pending'"
            . " WHEN 'Rejected' THEN 'Denied'"
            . " ELSE approval_status END";
    }
    return "\"$col\"";
}, $columns);
$insertCols = implode(', ', array_map(fn (string $c): string => "\"$c\"", $columns));

// Pre-existing FK violations (orphaned rows) are not this migration's fault —
// record them so the post-rebuild check only fails on NEW violations.
$violationsBefore = $db->query("PRAGMA foreign_key_check(courses_changes)")->fetchAll(PDO::FETCH_ASSOC);

// FK enforcement must be off while the parent table is dropped and renamed
// (child tables reference courses_changes ON DELETE CASCADE). The pragma is a
// no-op inside a transaction, so set it first.
$db->exec("PRAGMA foreign_keys = OFF");

$db->beginTransaction();
try {
    $before = (int)$db->query("SELECT COUNT(*) FROM courses_changes")->fetchColumn();

    $db->exec($newTableSql);
    $db->exec("INSERT INTO _courses_changes_new ($insertCols) SELECT " . implode(', ', $selectCols) . " FROM courses_changes");

    $after = (int)$db->query("SELECT COUNT(*) FROM _courses_changes_new")->fetchColumn();
    if ($after !== $before) {
        throw new RuntimeException("Row count mismatch after copy: $before before, $after after.");
    }

    $db->exec("DROP TABLE courses_changes");
    $db->exec("ALTER TABLE _courses_changes_new RENAME TO courses_changes");

    foreach ($indexSqls as $indexSql) {
        $db->exec($indexSql);
    }
    foreach ($triggerSqls as $triggerSql) {
        $db->exec($triggerSql);
    }

    $db->commit();
    echo "Rebuilt courses_changes ($before rows) with 'Denied' allowed in approval_status.\n";
    echo "Re-applied " . count($indexSqls) . " indexes and " . count($triggerSqls) . " triggers.\n";
} catch (Throwable $e) {
    $db->rollBack();
    $db->exec("PRAGMA foreign_keys = ON");
    fwrite(STDERR, "Migration FAILED, rolled back: " . $e->getMessage() . "\n");
    exit(1);
}

$db->exec("PRAGMA foreign_keys = ON");
$violationsAfter = $db->query("PRAGMA foreign_key_check(courses_changes)")->fetchAll(PDO::FETCH_ASSOC);
if (count($violationsAfter) > count($violationsBefore)) {
    fwrite(STDERR, "FAILURE: foreign key violations grew from " . count($violationsBefore)
        . " to " . count($violationsAfter) . " — the rebuild introduced orphans!\n");
    exit(1);
}
if (!empty($violationsAfter)) {
    echo "Note: " . count($violationsAfter) . " pre-existing foreign key violation(s) on courses_changes "
        . "(orphaned rows that predate this migration — unchanged by it).\n";
}

echo "Migration complete.\n";
