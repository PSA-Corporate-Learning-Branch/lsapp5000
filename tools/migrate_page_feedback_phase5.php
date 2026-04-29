<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

/**
 * Phase 5 migration for page feedback.
 *
 * Adds anchor_offset_x / anchor_offset_y REAL columns to
 * page_feedback_threads so pin position can resolve relative to its
 * anchored DOM element instead of relying on absolute pixel
 * coordinates that vary by viewport.
 *
 * Idempotent — safe to rerun.
 */
function migratePageFeedbackPhase5(PDO $db): void
{
    $columns = $db->query("PRAGMA table_info(page_feedback_threads)")->fetchAll(PDO::FETCH_ASSOC);
    $names = array_column($columns, 'name');

    if (!in_array('anchor_offset_x', $names, true)) {
        $db->exec("ALTER TABLE page_feedback_threads ADD COLUMN anchor_offset_x REAL");
    }
    if (!in_array('anchor_offset_y', $names, true)) {
        $db->exec("ALTER TABLE page_feedback_threads ADD COLUMN anchor_offset_y REAL");
    }
}

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    $dbFile = DATABASE_PATH;
    if (!file_exists($dbFile)) {
        echo "Database not found at $dbFile\n";
        exit(1);
    }

    $db = new PDO('sqlite:' . $dbFile);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
    $db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);

    migratePageFeedbackPhase5($db);
    echo "Phase 5 page feedback migration complete.\n";
}
