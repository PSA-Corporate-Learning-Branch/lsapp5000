<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create link_categories and links tables for the footer link manager.
 *
 * Run once:  php tools/migrate_links.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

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
        if ((string)($val ?? '') !== (string)($newVal ?? '')) {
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

// Create tables
$tables = $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);

if (!in_array('link_categories', $tables)) {
    echo "Creating link_categories table...\n";
    $db->exec("
        CREATE TABLE link_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            parent_id INTEGER,
            sort_order INTEGER DEFAULT 0,
            FOREIGN KEY (parent_id) REFERENCES link_categories(id) ON DELETE SET NULL
        )
    ");
} else {
    echo "link_categories table already exists.\n";
}

if (!in_array('links', $tables)) {
    echo "Creating links table...\n";
    $db->exec("
        CREATE TABLE links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category_id INTEGER NOT NULL,
            title TEXT NOT NULL,
            url TEXT NOT NULL,
            description TEXT,
            sort_order INTEGER DEFAULT 0,
            FOREIGN KEY (category_id) REFERENCES link_categories(id) ON DELETE CASCADE
        )
    ");
    $db->exec("CREATE INDEX idx_links_category ON links(category_id)");
} else {
    echo "links table already exists.\n";
}

// Create audit triggers
echo "Creating audit triggers...\n";

$db->exec("DROP TRIGGER IF EXISTS audit_link_categories_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_link_categories_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_link_categories_del");
$db->exec("DROP TRIGGER IF EXISTS audit_links_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_links_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_links_del");

$db->exec("
CREATE TRIGGER audit_link_categories_ins AFTER INSERT ON link_categories BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('link_categories.inserted', 'link_categories', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'parent_id', NEW.parent_id, 'sort_order', NEW.sort_order));
END
");
$db->exec("
CREATE TRIGGER audit_link_categories_upd AFTER UPDATE ON link_categories BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('link_categories.updated', 'link_categories', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'parent_id', OLD.parent_id, 'sort_order', OLD.sort_order),
            json_object('id', NEW.id, 'name', NEW.name, 'parent_id', NEW.parent_id, 'sort_order', NEW.sort_order)));
END
");
$db->exec("
CREATE TRIGGER audit_link_categories_del AFTER DELETE ON link_categories BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('link_categories.deleted', 'link_categories', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name, 'parent_id', OLD.parent_id, 'sort_order', OLD.sort_order));
END
");

$db->exec("
CREATE TRIGGER audit_links_ins AFTER INSERT ON links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('links.inserted', 'links', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'category_id', NEW.category_id, 'title', NEW.title, 'url', NEW.url, 'description', NEW.description, 'sort_order', NEW.sort_order));
END
");
$db->exec("
CREATE TRIGGER audit_links_upd AFTER UPDATE ON links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('links.updated', 'links', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'category_id', OLD.category_id, 'title', OLD.title, 'url', OLD.url, 'description', OLD.description, 'sort_order', OLD.sort_order),
            json_object('id', NEW.id, 'category_id', NEW.category_id, 'title', NEW.title, 'url', NEW.url, 'description', NEW.description, 'sort_order', NEW.sort_order)));
END
");
$db->exec("
CREATE TRIGGER audit_links_del AFTER DELETE ON links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('links.deleted', 'links', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'category_id', OLD.category_id, 'title', OLD.title, 'url', OLD.url, 'description', OLD.description, 'sort_order', OLD.sort_order));
END
");

echo "\nMigration complete.\n";
