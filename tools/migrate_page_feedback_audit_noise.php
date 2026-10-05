<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Stop timestamp-only and empty feedback thread updates flooding the audit log.
 * Existing audit history is preserved. Safe to re-run.
 *
 * Run: php tools/migrate_page_feedback_audit_noise.php
 *      php tools/migrate_page_feedback_audit_noise.php --db=/path/to/database.db
 */
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/audit_trigger_schema.php';

$options = getopt('', ['db:']);
$dbFile = $options['db'] ?? DATABASE_PATH;
if (!is_string($dbFile) || !is_file($dbFile)) {
    fwrite(STDERR, "Database not found.\n");
    exit(1);
}

$triggers = loadAuditTriggerDefinitions(__DIR__ . '/../database/schema.sql');
$triggerName = 'audit_page_feedback_threads_upd';
if (!isset($triggers[$triggerName])) {
    fwrite(STDERR, "Feedback thread update trigger missing from canonical schema.\n");
    exit(1);
}

$db = new PDO('sqlite:' . $dbFile);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA busy_timeout = 5000');
$db->beginTransaction();
try {
    $db->exec("DROP TRIGGER IF EXISTS $triggerName");
    $db->exec($triggers[$triggerName]);
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, 'Migration failed (rolled back): ' . $e->getMessage() . "\n");
    exit(1);
}

echo "Feedback thread audit trigger updated. Existing history preserved.\n";
echo "To remove historical noise, back up the database, then run tools/cleanup_page_feedback_audit_noise.php (supports --dry-run and --db).\n";
