<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add audit triggers for topics, audiences, and delivery_methods.
 *
 * Run once:  php tools/migrate_taxonomy_triggers.php
 *
 * These tables now have CRUD via taxonomy.php and need audit coverage.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->sqliteCreateFunction('audit_actor', fn () => 'cli:migrate', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    if ($oldJson === null || $newJson === null) {
        return null;
    }
    $old = json_decode($oldJson, true) ?? [];
    $new = json_decode($newJson, true) ?? [];
    $diff = [];
    foreach ($old as $key => $val) {
        $newVal = $new[$key] ?? null;
        if ((string)($val ?? '') !== (string)($newVal ?? '')) {
            $diff[$key] = ['old' => $val, 'new' => $newVal];
        }
    }
    return empty($diff) ? null : json_encode($diff);
}, 2);

$tables = ['topics', 'audiences', 'delivery_methods'];
$created = 0;

foreach ($tables as $table) {
    $cols = "json_object('id', NEW.id, 'name', NEW.name, 'slug', NEW.slug, 'display_order', NEW.display_order)";
    $oldCols = str_replace('NEW.', 'OLD.', $cols);
    $delCols = "json_object('id', OLD.id, 'name', OLD.name)";

    $db->exec("
        CREATE TRIGGER IF NOT EXISTS audit_{$table}_ins AFTER INSERT ON {$table} BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('{$table}.inserted', '{$table}', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(), {$cols});
        END
    ");

    $db->exec("
        CREATE TRIGGER IF NOT EXISTS audit_{$table}_upd AFTER UPDATE ON {$table} BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
            VALUES ('{$table}.updated', '{$table}', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
                audit_diff({$oldCols}, {$cols}));
        END
    ");

    $db->exec("
        CREATE TRIGGER IF NOT EXISTS audit_{$table}_del AFTER DELETE ON {$table} BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('{$table}.deleted', '{$table}', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(), {$delCols});
        END
    ");

    $created += 3;
    echo "Created 3 audit triggers for {$table}.\n";
}

echo "\nDone: {$created} triggers created.\n";
