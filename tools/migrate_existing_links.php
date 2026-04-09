<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Copy existing hardcoded course link columns into courses_links table.
 *
 * Run once:  php tools/migrate_existing_links.php
 *
 * Migrates: RegistrationLink, EvaluationsLink, ELM, elearning,
 * PathLAN, PathStaging, PathLive, PathNIK, repository_url
 *
 * Skips non-URL values (flags like "Yes"/"No"/"0", test placeholders).
 * Safe to re-run — checks for existing links before inserting.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/course_link_migration.php';

echo "Migrating existing course links into courses_links table\n";
echo str_repeat('-', 50) . "\n";

[$fieldMap, $stats] = [getLegacyCourseLinkFieldMap(), migrateLegacyCourseLinks($db)];
foreach ($fieldMap as $column => $title) {
    $count = $stats['per_field'][$column] ?? 0;
    $sourceCount = (int)$db->query("
        SELECT COUNT(*)
        FROM courses
        WHERE $column IS NOT NULL AND TRIM($column) <> ''
    ")->fetchColumn();
    echo "  $column ($title): $count link(s) migrated from $sourceCount non-empty rows\n";
}

echo "\nSummary:\n";
echo "  Migrated:        {$stats['migrated']}\n";
echo "  Skipped (flags): {$stats['skipped_flag']}\n";
echo "  Skipped (dupes): {$stats['skipped_exists']}\n";
echo "\nMigration complete.\n";
