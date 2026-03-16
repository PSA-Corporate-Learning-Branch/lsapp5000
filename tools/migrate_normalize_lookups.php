<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Backfill topic_id, audience_id, delivery_method_id from legacy text columns.
 *
 * The CSV import populated Topics, Audience, and Method text columns but not the
 * normalized FK columns. This script matches text values to lookup tables and sets
 * the FK columns for all courses that don't already have them.
 *
 * Safe to run multiple times — only updates rows where the FK column is NULL.
 *
 * Usage:
 *   php tools/migrate_normalize_lookups.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

echo "Normalize Lookup Columns Migration\n";
echo str_repeat('-', 40) . "\n";

try {
    // Backfill topic_id from Topics text column (case-insensitive match)
    $result = $db->exec("
        UPDATE courses SET topic_id = (
            SELECT id FROM topics WHERE name = courses.Topics COLLATE NOCASE
        )
        WHERE topic_id IS NULL
          AND Topics IS NOT NULL AND Topics != ''
          AND EXISTS (SELECT 1 FROM topics WHERE name = courses.Topics COLLATE NOCASE)
    ");
    echo "topic_id backfilled: $result rows\n";

    // Backfill audience_id from Audience text column (case-insensitive match)
    $result = $db->exec("
        UPDATE courses SET audience_id = (
            SELECT id FROM audiences WHERE name = courses.Audience COLLATE NOCASE
        )
        WHERE audience_id IS NULL
          AND Audience IS NOT NULL AND Audience != ''
          AND EXISTS (SELECT 1 FROM audiences WHERE name = courses.Audience COLLATE NOCASE)
    ");
    echo "audience_id backfilled: $result rows\n";

    // Backfill delivery_method_id from Method text column (case-insensitive match)
    // Also handles "Blended Format" → "Blended" mapping
    $result = $db->exec("
        UPDATE courses SET delivery_method_id = (
            SELECT id FROM delivery_methods
            WHERE name = courses.Method COLLATE NOCASE
               OR (courses.Method = 'Blended Format' AND name = 'Blended')
        )
        WHERE delivery_method_id IS NULL
          AND Method IS NOT NULL AND Method != ''
    ");
    echo "delivery_method_id backfilled: $result rows\n";

    // Report remaining unmatched
    $unmatched = $db->query("
        SELECT COUNT(*) FROM courses
        WHERE topic_id IS NULL AND Topics IS NOT NULL AND Topics != ''
    ")->fetchColumn();
    if ($unmatched > 0) {
        echo "\nWARNING: $unmatched courses have Topics text that didn't match any topic\n";
        $examples = $db->query("
            SELECT DISTINCT Topics FROM courses
            WHERE topic_id IS NULL AND Topics IS NOT NULL AND Topics != ''
            LIMIT 10
        ")->fetchAll(PDO::FETCH_COLUMN);
        echo "  Unmatched values: " . implode(', ', $examples) . "\n";
    }

    $unmatched = $db->query("
        SELECT COUNT(*) FROM courses
        WHERE audience_id IS NULL AND Audience IS NOT NULL AND Audience != ''
    ")->fetchColumn();
    if ($unmatched > 0) {
        echo "\nWARNING: $unmatched courses have Audience text that didn't match any audience\n";
        $examples = $db->query("
            SELECT DISTINCT Audience FROM courses
            WHERE audience_id IS NULL AND Audience IS NOT NULL AND Audience != ''
            LIMIT 10
        ")->fetchAll(PDO::FETCH_COLUMN);
        echo "  Unmatched values: " . implode(', ', $examples) . "\n";
    }

    $unmatched = $db->query("
        SELECT COUNT(*) FROM courses
        WHERE delivery_method_id IS NULL AND Method IS NOT NULL AND Method != ''
    ")->fetchColumn();
    if ($unmatched > 0) {
        echo "\nWARNING: $unmatched courses have Method text that didn't match any delivery method\n";
        $examples = $db->query("
            SELECT DISTINCT Method FROM courses
            WHERE delivery_method_id IS NULL AND Method IS NOT NULL AND Method != ''
            LIMIT 10
        ")->fetchAll(PDO::FETCH_COLUMN);
        echo "  Unmatched values: " . implode(', ', $examples) . "\n";
    }

    echo "\nMigration complete.\n";
} catch (PDOException $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
