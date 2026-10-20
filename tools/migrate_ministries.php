<?php

/**
 * Create the ministry directory and audit triggers from the canonical schema.
 * Idempotent; the scheduler registers ministry_sync from its trusted registry.
 *
 * php tools/migrate_ministries.php
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();
require_once __DIR__ . '/../includes/audit_trigger_schema.php';

function migrateMinistries(PDO $db): void
{
    $schema = file_get_contents(__DIR__ . '/../database/schema.sql');
    if ($schema === false || !preg_match('/CREATE TABLE IF NOT EXISTS ministries \(.*?\n\);/s', $schema, $match)) {
        throw new RuntimeException('Could not read the ministries table definition.');
    }
    $triggers = parseAuditTriggerDefinitions($schema);

    $db->beginTransaction();
    try {
        $db->exec($match[0]);
        foreach (['ins', 'upd', 'del'] as $kind) {
            $name = 'audit_ministries_' . $kind;
            if (!isset($triggers[$name])) {
                throw new RuntimeException("Missing canonical trigger: {$name}.");
            }
            $db->exec("DROP TRIGGER IF EXISTS {$name}");
            $db->exec($triggers[$name]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

if (isset($_SERVER['argv'][0]) && realpath($_SERVER['argv'][0]) === realpath(__FILE__)) {
    require_once __DIR__ . '/../includes/config.php';

    try {
        if (!file_exists(DATABASE_PATH)) {
            throw new RuntimeException('Application database does not exist.');
        }
        require_once __DIR__ . '/../includes/db_connection.php';
        migrateMinistries($db);
        echo "Ministries table and audit triggers ready.\n";
        echo "Populate now with: php tools/ministry-sync.php\n";
    } catch (Throwable $e) {
        fwrite(STDERR, 'Ministries migration failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
