<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Data fix: JS/JSON string-literal links are never "broken" (issue #307).
 *
 * The broken-link report's job is dead URLs and missing files that a person
 * authored into content. JS string literals are only HINTS — AMD module IDs
 * ("../lib/oop") and token names ("string.attribute-value.xml") in vendored
 * course players resolve nowhere and were flooding the report as "broken".
 * The indexers now store is_broken = NULL (unverifiable) for unresolved
 * js.string links; this migration re-flags rows indexed before that change.
 *
 * Also covers repo_links in the main DB when that table exists (#307 Phase 3).
 *
 * Safe to run multiple times.
 *
 * Usage:
 *   php tools/migrate_broken_link_semantics.php
 *   php tools/migrate_broken_link_semantics.php --dry-run
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';

$options = getopt('', ['dry-run']);
$dryRun  = isset($options['dry-run']);

echo "=== Broken-link semantics data fix (#307) ===\n";
echo $dryRun ? "Mode: DRY RUN (no changes)\n\n" : "\n";

$targets = [
    ['label' => 'content_inventory.db file_links', 'db' => getContentInventoryDb(), 'table' => 'file_links'],
    ['label' => 'main db repo_links',              'db' => $db,                     'table' => 'repo_links'],
];

foreach ($targets as $t) {
    $hasTable = (bool)$t['db']->query("SELECT name FROM sqlite_master WHERE type='table' AND name='{$t['table']}'")->fetchColumn();
    if (!$hasTable) {
        echo "  - {$t['label']} ... table not present, skipped\n";
        continue;
    }
    $count = (int)$t['db']->query("SELECT COUNT(*) FROM {$t['table']} WHERE context = 'js.string' AND is_broken = 1")->fetchColumn();
    if ($count === 0) {
        echo "  - {$t['label']} ... nothing to re-flag\n";
        continue;
    }
    if ($dryRun) {
        echo "  - {$t['label']} ... would re-flag " . number_format($count) . " row(s) to unverifiable\n";
        continue;
    }
    $t['db']->exec("UPDATE {$t['table']} SET is_broken = NULL WHERE context = 'js.string' AND is_broken = 1");
    echo "  - {$t['label']} ... re-flagged " . number_format($count) . " row(s) to unverifiable\n";
}

echo "\nDone.\n";
