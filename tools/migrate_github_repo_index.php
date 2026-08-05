<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: GitHub repo index schema (issue #307 Phase 3).
 *
 * Creates the Git-plane index tables in the MAIN database:
 *
 *   - github_repos     org repo inventory (the crawl universe + cursors)
 *   - repo_files       indexed text content per repo file
 *   - repo_files_fts   external-content FTS5 + sync triggers
 *                       (courses_fts 'delete'-command form)
 *   - repo_links       per-occurrence link index with byte offsets
 *   - repo_index_runs  worker invocation history
 *
 * Machine-written cache tables (like github_docs): no audit triggers.
 * Mirrors the block in database/schema.sql exactly. Safe to run multiple
 * times (everything is IF NOT EXISTS).
 *
 * Usage:
 *   php tools/migrate_github_repo_index.php
 *   php tools/migrate_github_repo_index.php --dry-run
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

$options = getopt('', ['dry-run']);
$dryRun  = isset($options['dry-run']);

echo "=== GitHub repo index schema migration (#307 Phase 3) ===\n";
echo $dryRun ? "Mode: DRY RUN (no changes)\n\n" : "\n";

$objects = [
    'table: github_repos'            => "type='table' AND name='github_repos'",
    'table: repo_files'              => "type='table' AND name='repo_files'",
    'table: repo_links'              => "type='table' AND name='repo_links'",
    'table: repo_index_runs'         => "type='table' AND name='repo_index_runs'",
    'fts5: repo_files_fts'           => "name='repo_files_fts'",
    'trigger: repo_files_fts_insert' => "type='trigger' AND name='repo_files_fts_insert'",
    'trigger: repo_files_fts_update' => "type='trigger' AND name='repo_files_fts_update'",
    'trigger: repo_files_fts_delete' => "type='trigger' AND name='repo_files_fts_delete'",
];

$before = [];
foreach ($objects as $label => $where) {
    $before[$label] = (bool)$db->query("SELECT name FROM sqlite_master WHERE $where")->fetchColumn();
}

if (!$dryRun) {
    // Extract and execute the canonical block from schema.sql so this
    // migration can never drift from it.
    $schema = file_get_contents(__DIR__ . '/../database/schema.sql');
    if ($schema === false) {
        echo "ERROR: cannot read database/schema.sql\n";
        exit(1);
    }
    $start = strpos($schema, '-- GITHUB REPO INDEX (#307');
    $end = strpos($schema, '-- ENROLLMENT / COHORT', (int)$start);
    if ($start === false || $end === false) {
        echo "ERROR: could not locate the GITHUB REPO INDEX block in schema.sql\n";
        exit(1);
    }
    $block = substr($schema, $start, $end - $start);
    // Strip the section-divider comment line that precedes the next section.
    $block = preg_replace('/^-- =+\s*$/m', '', $block) ?? $block;
    $db->exec($block);

    // Installs that created github_repos before the topics column existed
    // (CREATE IF NOT EXISTS does not add columns to an existing table).
    $cols = array_column($db->query('PRAGMA table_info(github_repos)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('topics', $cols, true)) {
        $db->exec("ALTER TABLE github_repos ADD COLUMN topics TEXT NOT NULL DEFAULT ''");
        echo "  - column: github_repos.topics ... added\n";
    }
}

echo "Schema:\n";
foreach ($objects as $label => $where) {
    if ($before[$label]) {
        echo "  - $label ... already present\n";
    } else {
        echo "  - $label ... " . ($dryRun ? "would create\n" : "created\n");
    }
}

echo "\nNext steps: the 'repo_index' scheduled task enumerates the org daily and\n";
echo "indexes pushed repos every 15 minutes. Manual backfill: php tools/repo-index.php --loop\n";
echo "\nDone.\n";
