<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: install the scheduled_tasks audit triggers on existing databases.
 *
 * The unified-scheduler change shipped audit_scheduled_tasks_{ins,upd,del} only
 * inside tools/migrate_scheduled_tasks.php — they were never added to the
 * canonical database/schema.sql or tests/setup.sql. As a result, a DB built
 * straight from schema.sql lacks them (192 audit triggers) while a DB that ran
 * the scheduler migration has them (195), so tools/check_audit_triggers.php
 * reports drift either way.
 *
 * The triggers are now declared in schema.sql + tests/setup.sql. This migration
 * drops-and-recreates them on an existing database so every install converges to
 * the same canonical set (matching the bodies in schema.sql verbatim).
 *
 * Idempotent. Run once:  php tools/migrate_scheduled_tasks_audit_triggers.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$triggers = [
    'audit_scheduled_tasks_ins' => "
        CREATE TRIGGER audit_scheduled_tasks_ins AFTER INSERT ON scheduled_tasks BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('scheduled_tasks.inserted', 'scheduled_tasks', NEW.key, 'insert', audit_actor(), audit_ip(),
                json_object('key', NEW.key, 'label', NEW.label, 'command', NEW.command,
                    'schedule', NEW.schedule, 'platform', NEW.platform, 'enabled', NEW.enabled,
                    'sort_order', NEW.sort_order));
        END
    ",
    'audit_scheduled_tasks_upd' => "
        CREATE TRIGGER audit_scheduled_tasks_upd AFTER UPDATE ON scheduled_tasks BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
            SELECT 'scheduled_tasks.updated', 'scheduled_tasks', NEW.key, 'update', audit_actor(), audit_ip(),
                audit_diff(
                    json_object('key', OLD.key, 'label', OLD.label, 'command', OLD.command,
                        'schedule', OLD.schedule, 'platform', OLD.platform, 'enabled', OLD.enabled,
                        'sort_order', OLD.sort_order),
                    json_object('key', NEW.key, 'label', NEW.label, 'command', NEW.command,
                        'schedule', NEW.schedule, 'platform', NEW.platform, 'enabled', NEW.enabled,
                        'sort_order', NEW.sort_order))
            WHERE audit_diff(
                json_object('key', OLD.key, 'label', OLD.label, 'command', OLD.command,
                    'schedule', OLD.schedule, 'platform', OLD.platform, 'enabled', OLD.enabled,
                    'sort_order', OLD.sort_order),
                json_object('key', NEW.key, 'label', NEW.label, 'command', NEW.command,
                    'schedule', NEW.schedule, 'platform', NEW.platform, 'enabled', NEW.enabled,
                    'sort_order', NEW.sort_order)) IS NOT NULL;
        END
    ",
    'audit_scheduled_tasks_del' => "
        CREATE TRIGGER audit_scheduled_tasks_del AFTER DELETE ON scheduled_tasks BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('scheduled_tasks.deleted', 'scheduled_tasks', OLD.key, 'delete', audit_actor(), audit_ip(),
                json_object('key', OLD.key, 'label', OLD.label, 'command', OLD.command,
                    'schedule', OLD.schedule, 'platform', OLD.platform, 'enabled', OLD.enabled,
                    'sort_order', OLD.sort_order));
        END
    ",
];

$db->beginTransaction();
foreach ($triggers as $name => $sql) {
    $db->exec("DROP TRIGGER IF EXISTS $name");
    $db->exec($sql);
    echo "  ~ $name\n";
}
$db->commit();

echo "\nMigration complete: scheduled_tasks audit triggers installed.\n";
