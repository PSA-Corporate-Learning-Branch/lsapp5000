<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Drop unused Attendance and Survey columns from classes.
 *
 * These columns were added to schema by an earlier migration but no source
 * data ever populated them. Replaced everywhere by AttendanceReturned and
 * EvaluationsReturned, which are populated from the legacy CSV import and
 * written by class_edit.php.
 *
 * The audit triggers don't reference Attendance or Survey, so triggers do
 * not need rebuilding.
 *
 * Safe to re-run.
 *
 * Usage: php tools/migrate_drop_unused_class_columns.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

echo "=== Drop unused classes.Attendance and classes.Survey columns ===\n\n";

$columns = $db->query("PRAGMA table_info(classes)")->fetchAll(PDO::FETCH_ASSOC);
$existing = array_column($columns, 'name');

$dropped = 0;
if (in_array('Attendance', $existing, true)) {
    $db->exec("ALTER TABLE classes DROP COLUMN Attendance");
    echo "Dropped Attendance column.\n";
    $dropped++;
} else {
    echo "Attendance column already absent.\n";
}

if (in_array('Survey', $existing, true)) {
    $db->exec("ALTER TABLE classes DROP COLUMN Survey");
    echo "Dropped Survey column.\n";
    $dropped++;
} else {
    echo "Survey column already absent.\n";
}

echo "\nMigration complete. Dropped {$dropped} column(s).\n";
