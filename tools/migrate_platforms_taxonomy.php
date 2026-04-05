<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add taxonomy columns to platforms table
 *
 * Adds slug, display_order, and created_at columns to bring platforms
 * in line with topics, audiences, and delivery_methods. Backfills slugs
 * from existing id values and adds a UNIQUE constraint on name.
 *
 * Also drops and recreates audit triggers to include new columns.
 *
 * Run once:  php tools/migrate_platforms_taxonomy.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register audit functions for trigger recreation
$db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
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
        if ((string) ($val ?? '') !== (string) ($newVal ?? '')) {
            $diff[$key] = ['old' => $val, 'new' => $newVal];
        }
    }
    foreach ($new as $key => $val) {
        if (!array_key_exists($key, $old)) {
            $diff[$key] = ['old' => null, 'new' => $val];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

echo "=== Platforms Taxonomy Migration ===\n\n";

$columns = array_column(
    $db->query("PRAGMA table_info(platforms)")->fetchAll(),
    'name'
);

// Add slug column
if (!in_array('slug', $columns)) {
    $db->exec("ALTER TABLE platforms ADD COLUMN slug TEXT");
    // Backfill slug from id (existing ids are already slug-formatted)
    $db->exec("UPDATE platforms SET slug = id WHERE slug IS NULL");
    echo "  Added slug column (backfilled from id)\n";
} else {
    echo "  slug column already exists\n";
}

// Add display_order column
if (!in_array('display_order', $columns)) {
    $db->exec("ALTER TABLE platforms ADD COLUMN display_order INTEGER DEFAULT 0");
    echo "  Added display_order column\n";
} else {
    echo "  display_order column already exists\n";
}

// Add created_at column
if (!in_array('created_at', $columns)) {
    // SQLite ALTER TABLE doesn't support non-constant defaults, so use NULL default and backfill
    $db->exec("ALTER TABLE platforms ADD COLUMN created_at DATETIME");
    $db->exec("UPDATE platforms SET created_at = datetime('now', 'localtime') WHERE created_at IS NULL");
    echo "  Added created_at column (backfilled with current timestamp)\n";
} else {
    echo "  created_at column already exists\n";
}

// Add UNIQUE index on name (if not exists)
$indexes = $db->query("SELECT name FROM sqlite_master WHERE type='index' AND tbl_name='platforms'")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('idx_platforms_name_unique', $indexes)) {
    $db->exec("CREATE UNIQUE INDEX idx_platforms_name_unique ON platforms(name)");
    echo "  Added UNIQUE index on name\n";
} else {
    echo "  UNIQUE index on name already exists\n";
}

// Recreate audit triggers with new columns
echo "\n  Updating audit triggers...\n";

$db->exec("DROP TRIGGER IF EXISTS audit_platforms_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_platforms_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_platforms_del");

$db->exec("CREATE TRIGGER audit_platforms_ins AFTER INSERT ON platforms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('platforms.inserted', 'platforms', NEW.id, 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description,
            'link', NEW.link, 'slug', NEW.slug, 'display_order', NEW.display_order));
END");

$db->exec("CREATE TRIGGER audit_platforms_upd AFTER UPDATE ON platforms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('platforms.updated', 'platforms', NEW.id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description,
                'link', OLD.link, 'slug', OLD.slug, 'display_order', OLD.display_order),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description,
                'link', NEW.link, 'slug', NEW.slug, 'display_order', NEW.display_order)));
END");

$db->exec("CREATE TRIGGER audit_platforms_del AFTER DELETE ON platforms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('platforms.deleted', 'platforms', OLD.id, 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description,
            'link', OLD.link, 'slug', OLD.slug, 'display_order', OLD.display_order));
END");

echo "  Audit triggers updated\n";

$count = (int) $db->query("SELECT COUNT(*) FROM platforms")->fetchColumn();
echo "\nMigration complete. $count platforms in table.\n";
