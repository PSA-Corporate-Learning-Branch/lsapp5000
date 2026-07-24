<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: content index schema for the content inventory (issue #307).
 *
 * Creates the content-index engine's tables in content_inventory.db:
 *
 *   - file_contents       stored text content (name denormalized for FTS)
 *   - file_contents_fts   external-content FTS5 index + sync triggers in the
 *                          courses_fts 'delete'-command form
 *   - file_links          extracted links with byte offsets and resolution
 *   - content_change_log  hash-level content change history
 *   - content_index_runs  indexer invocation history
 *
 * Plus two supporting objects that touch existing tables WITHOUT changing
 * them: an expression index on files for case-insensitive path lookups, and a
 * BEFORE DELETE trigger on files that re-flags inbound links broken when
 * their target is removed.
 *
 * All schema work is done by contentIndexEnsureSchema() (idempotent), which
 * the indexer also self-heals on every run — running this migration just
 * creates everything up front and reports what happened.
 *
 * Safe to run multiple times.
 *
 * Usage:
 *   php tools/migrate_content_inventory_content_index.php
 *   php tools/migrate_content_inventory_content_index.php --dry-run
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_index_service.php';

$options = getopt('', ['dry-run']);
$dryRun  = isset($options['dry-run']);

$db = getContentInventoryDb();

echo "=== Content index schema migration (#307) ===\n";
echo $dryRun ? "Mode: DRY RUN (no changes)\n\n" : "\n";

$hasFiles = (bool)$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='files'")->fetchColumn();
if (!$hasFiles) {
    echo "No files table found in the content inventory DB. Run the base migrations / scanner first.\n";
    exit(1);
}

$objects = [
    'table: file_contents'              => "type='table' AND name='file_contents'",
    'table: file_links'                 => "type='table' AND name='file_links'",
    'table: content_change_log'         => "type='table' AND name='content_change_log'",
    'table: content_index_runs'         => "type='table' AND name='content_index_runs'",
    'fts5: file_contents_fts'           => "name='file_contents_fts'",
    'trigger: file_contents_fts_insert' => "type='trigger' AND name='file_contents_fts_insert'",
    'trigger: file_contents_fts_update' => "type='trigger' AND name='file_contents_fts_update'",
    'trigger: file_contents_fts_delete' => "type='trigger' AND name='file_contents_fts_delete'",
    'trigger: file_links_target_removed' => "type='trigger' AND name='file_links_target_removed'",
    'index: idx_files_path_norm'        => "type='index' AND name='idx_files_path_norm'",
];

$before = [];
foreach ($objects as $label => $where) {
    $before[$label] = (bool)$db->query("SELECT name FROM sqlite_master WHERE $where")->fetchColumn();
}

if (!$dryRun) {
    contentIndexEnsureSchema($db);
}

echo "Schema:\n";
foreach ($objects as $label => $where) {
    if ($before[$label]) {
        echo "  - $label ... already present\n";
    } else {
        echo "  - $label ... " . ($dryRun ? "would create\n" : "created\n");
    }
}

if (!$dryRun) {
    $verify = contentIndexVerifyFts($db, false);
    echo "\nFTS integrity: " . ($verify['ok'] ? 'OK' : "FAILED — {$verify['error']}") . "\n";
}

echo "\nNext steps: the 'content_index' scheduled task (registered in code) picks up\n";
echo "from here — indexing waits for a completed scan run per source, then fills\n";
echo "the index across budgeted invocations. Manual backfill: php tools/content-index.php --loop\n";
echo "\nDone.\n";
