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

echo "Migrating existing course links into courses_links table\n";
echo str_repeat('-', 50) . "\n";

$fieldMap = [
    'RegistrationLink' => 'Registration Link',
    'EvaluationsLink'  => 'Evaluations Link',
    'ELM'              => 'ELM Direct Link',
    'elearning'        => 'eLearning / Webinar Link',
    'PathLAN'          => 'LAN Path',
    'PathStaging'      => 'Staging Path',
    'PathLive'         => 'Production Path',
    'PathNIK'          => 'Kepler (NIK) Path',
    'repository_url'   => 'Repository',
];

// Values that are flags, not links — skip these
$skipValues = ['yes', 'no', '0', '1', 'testing', 'test', 'n/a', 'na', 'none', 'tbd'];

$insertStmt = $db->prepare("
    INSERT INTO courses_links (CourseID, url, title, description, created_by, sort_order)
    VALUES (:course, :url, :title, :desc, 'migration', :sort)
");

$checkStmt = $db->prepare("
    SELECT COUNT(*) FROM courses_links WHERE CourseID = ? AND url = ?
");

$stats = ['migrated' => 0, 'skipped_flag' => 0, 'skipped_exists' => 0];
$sortOrder = 0;

foreach ($fieldMap as $column => $title) {
    $sortOrder += 10;
    $rows = $db->query("
        SELECT CourseID, $column AS link_value
        FROM courses
        WHERE $column IS NOT NULL AND $column <> ''
    ")->fetchAll();

    $count = 0;
    foreach ($rows as $row) {
        $value = trim($row['link_value']);

        // Skip flag values
        if (in_array(strtolower($value), $skipValues, true)) {
            $stats['skipped_flag']++;
            continue;
        }

        // Check if already migrated
        $checkStmt->execute([$row['CourseID'], $value]);
        if ((int)$checkStmt->fetchColumn() > 0) {
            $stats['skipped_exists']++;
            continue;
        }

        $insertStmt->execute([
            ':course' => $row['CourseID'],
            ':url' => $value,
            ':title' => $title,
            ':desc' => "Migrated from $column field",
            ':sort' => $sortOrder,
        ]);
        $count++;
        $stats['migrated']++;
    }

    echo "  $column ($title): $count link(s) migrated from " . count($rows) . " non-empty rows\n";
}

echo "\nSummary:\n";
echo "  Migrated:        {$stats['migrated']}\n";
echo "  Skipped (flags): {$stats['skipped_flag']}\n";
echo "  Skipped (dupes): {$stats['skipped_exists']}\n";
echo "\nMigration complete.\n";
