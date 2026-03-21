<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add audit triggers for courses_changes_categories and
 * courses_changes_timeline tables.
 *
 * Run once:  php tools/migrate_audit_triggers_categories_timeline.php
 *
 * These tables were missing audit triggers:
 * - courses_changes_categories: full CRUD via guidance.php UI
 * - courses_changes_timeline: append-only via change request UI, cascade-deleted
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register custom SQLite functions required by audit triggers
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

$triggers = [
    // courses_changes_categories
    "CREATE TRIGGER IF NOT EXISTS audit_changes_categories_ins AFTER INSERT ON courses_changes_categories BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('courses_changes_categories.inserted', 'courses_changes_categories',
            CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'category', NEW.category, 'guidance', NEW.guidance,
                'active', NEW.active, 'sort_order', NEW.sort_order));
    END",

    "CREATE TRIGGER IF NOT EXISTS audit_changes_categories_upd AFTER UPDATE ON courses_changes_categories BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('courses_changes_categories.updated', 'courses_changes_categories',
            CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('id', OLD.id, 'category', OLD.category, 'guidance', OLD.guidance,
                    'active', OLD.active, 'sort_order', OLD.sort_order),
                json_object('id', NEW.id, 'category', NEW.category, 'guidance', NEW.guidance,
                    'active', NEW.active, 'sort_order', NEW.sort_order)));
    END",

    "CREATE TRIGGER IF NOT EXISTS audit_changes_categories_del AFTER DELETE ON courses_changes_categories BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('courses_changes_categories.deleted', 'courses_changes_categories',
            CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'category', OLD.category, 'active', OLD.active));
    END",

    // courses_changes_timeline
    "CREATE TRIGGER IF NOT EXISTS audit_changes_timeline_ins AFTER INSERT ON courses_changes_timeline BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('courses_changes_timeline.inserted', 'courses_changes_timeline',
            CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'changeid', NEW.changeid, 'field', NEW.field,
                'previous_value', NEW.previous_value, 'new_value', NEW.new_value,
                'changed_by', NEW.changed_by, 'changed_at', NEW.changed_at));
    END",

    "CREATE TRIGGER IF NOT EXISTS audit_changes_timeline_del AFTER DELETE ON courses_changes_timeline BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('courses_changes_timeline.deleted', 'courses_changes_timeline',
            CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'changeid', OLD.changeid, 'field', OLD.field,
                'previous_value', OLD.previous_value, 'new_value', OLD.new_value,
                'changed_by', OLD.changed_by, 'changed_at', OLD.changed_at));
    END",
];

$created = 0;
foreach ($triggers as $sql) {
    $db->exec($sql);
    $created++;
}

echo "Created $created audit triggers for courses_changes_categories and courses_changes_timeline.\n";
