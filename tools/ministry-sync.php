<?php

/**
 * Weekly ministry directory sync (#547).
 *
 * php tools/ministry-sync.php
 * php tools/ministry-sync.php --dry-run
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/ministry_service.php';

$dryRun = in_array('--dry-run', $argv, true);

try {
    if (!file_exists(DATABASE_PATH)) {
        throw new RuntimeException('Application database does not exist.');
    }
    require_once __DIR__ . '/../includes/db_connection.php';

    if (!$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'ministries'")->fetchColumn()) {
        throw new RuntimeException('Run php tools/migrate_ministries.php before syncing ministries.');
    }

    $result = syncMinistries($db, fetchMinistryJson(), $dryRun);
    echo 'Ministry sync' . ($dryRun ? ' (dry run; proposed changes)' : '') . ":\n";
    foreach ($result as $label => $count) {
        echo "  {$label}: {$count}\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Ministry sync failed: ' . $e->getMessage() . "\n");
    exit(1);
}
