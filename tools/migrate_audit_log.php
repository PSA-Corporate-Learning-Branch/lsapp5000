<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Create audit_log table and triggers for existing databases.
 *
 * Safe to run multiple times — uses IF NOT EXISTS.
 * Triggers use custom SQLite functions registered in db_connection.php.
 *
 * Usage:
 *   php tools/migrate_audit_log.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

echo "Audit Log Migration\n";
echo str_repeat('-', 40) . "\n";

try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS audit_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            event_type TEXT NOT NULL,
            entity_type TEXT NOT NULL,
            entity_id TEXT,
            action TEXT NOT NULL,
            actor TEXT,
            ip_address TEXT,
            changes_json TEXT,
            context_json TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
        )
    ");
    echo "Table audit_log: OK\n";

    $db->exec("CREATE INDEX IF NOT EXISTS idx_audit_log_entity ON audit_log(entity_type, entity_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_audit_log_created ON audit_log(created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_audit_log_actor ON audit_log(actor)");
    echo "Indexes: OK\n";

    // Read trigger SQL from schema.sql and execute each trigger
    $schemaFile = __DIR__ . '/../database/schema.sql';
    $schema = file_get_contents($schemaFile);

    // Extract all CREATE TRIGGER statements from schema
    preg_match_all('/CREATE TRIGGER\s+(audit_\w+)\s.*?END;/s', $schema, $matches);

    $created = 0;
    foreach ($matches[0] as $i => $triggerSql) {
        $triggerName = $matches[1][$i];
        // Drop existing trigger first so updated definitions take effect
        $db->exec("DROP TRIGGER IF EXISTS $triggerName");
        $db->exec($triggerSql);
        $created++;
    }
    echo "Triggers: $created replaced\n";

    echo "\nMigration complete.\n";
} catch (PDOException $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
