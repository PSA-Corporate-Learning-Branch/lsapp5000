<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * One-time migration: decode HTML entities in course text fields.
 *
 * The original CSV import stored literal HTML entities (&apos; &amp; &quot; etc.)
 * in CourseName, CourseAbstract, and CourseDescription. This script decodes them
 * to plain characters.
 *
 * Safe to run multiple times — html_entity_decode() on already-decoded text is a no-op.
 *
 * Usage: php tools/migrate_decode_html_entities.php [--dry-run]
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

$dryRun = in_array('--dry-run', $argv);

// Fields to decode: table => [columns]
$targets = [
    'courses' => ['CourseName', 'CourseAbstract', 'CourseDescription'],
];

$entityPattern = '/&(?:amp|apos|quot|lt|gt|#\d+|#x[0-9a-fA-F]+);/';

$totalUpdated = 0;

foreach ($targets as $table => $columns) {
    // Build WHERE clause: any column contains an HTML entity
    $conditions = array_map(fn($col) => "$col LIKE '%&%'", $columns);
    $where = implode(' OR ', $conditions);

    $pkCol = $table === 'courses' ? 'CourseID' : 'id';
    $rows = $db->query("SELECT $pkCol, " . implode(', ', $columns) . " FROM $table WHERE $where")->fetchAll(PDO::FETCH_ASSOC);

    if (empty($rows)) {
        echo "$table: no rows with HTML entities\n";
        continue;
    }

    echo "$table: found " . count($rows) . " rows with potential entities\n";

    foreach ($rows as $row) {
        $updates = [];
        $params = [':pk' => $row[$pkCol]];

        foreach ($columns as $col) {
            $original = $row[$col];
            if ($original === null) {
                continue;
            }

            // Only process if it actually contains an HTML entity
            if (!preg_match($entityPattern, $original)) {
                continue;
            }

            $decoded = html_entity_decode($original, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded !== $original) {
                $updates[] = "$col = :$col";
                $params[":$col"] = $decoded;
            }
        }

        if (empty($updates)) {
            continue;
        }

        if ($dryRun) {
            echo "  [dry-run] $pkCol={$row[$pkCol]}: would update " . implode(', ', array_keys(array_diff_key($params, [':pk' => 1]))) . "\n";
        } else {
            $sql = "UPDATE $table SET " . implode(', ', $updates) . " WHERE $pkCol = :pk";
            $db->prepare($sql)->execute($params);
        }
        $totalUpdated++;
    }
}

$mode = $dryRun ? ' (dry-run)' : '';
echo "\nDone$mode. Updated $totalUpdated rows.\n";
