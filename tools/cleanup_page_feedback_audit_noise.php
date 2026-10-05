<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Remove historical timestamp-only CLI feedback thread audit entries.
 * Run migrate_page_feedback_audit_noise.php first to prevent new noise.
 * Back up the database before applying this cleanup.
 *
 * php tools/cleanup_page_feedback_audit_noise.php --dry-run
 * php tools/cleanup_page_feedback_audit_noise.php
 * Both commands accept --db=/path/to/database.db. Safe to re-run.
 * Human activity, real field changes, and empty/invalid payloads are preserved.
 */
require_once __DIR__ . '/../includes/config.php';

$options = getopt('', ['dry-run', 'db:']);
$dryRun = isset($options['dry-run']);
$dbFile = $options['db'] ?? DATABASE_PATH;
if (!is_string($dbFile) || !is_file($dbFile)) {
    fwrite(STDERR, "Database not found.\n");
    exit(1);
}

$db = new PDO('sqlite:' . $dbFile);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA busy_timeout = 5000');

$noiseWhere = "
    event_type = 'page_feedback_threads.updated'
    AND entity_type = 'page_feedback_threads'
    AND action = 'update'
    AND actor = 'cli'
    AND CASE WHEN json_valid(changes_json) THEN
        json_type(changes_json, '$.updated_at') = 'object'
        AND (SELECT COUNT(*) FROM json_each(changes_json)) = 1
    ELSE 0 END
";

echo "Database: $dbFile\n";
if ($dryRun) {
    $noise = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE $noiseWhere")->fetchColumn();
    echo "Would delete: $noise timestamp-only CLI feedback updates (dry run — nothing changed)\n";
    exit(0);
}

$db->beginTransaction();
try {
    $deleted = (int)$db->exec("DELETE FROM audit_log WHERE $noiseWhere");
    $remaining = (int)$db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, 'Cleanup failed (rolled back): ' . $e->getMessage() . "\n");
    exit(1);
}

echo "Deleted: $deleted timestamp-only CLI feedback updates\n";
echo "Audit rows remaining: $remaining\n";
