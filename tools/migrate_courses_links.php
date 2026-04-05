<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create courses_links table with audit triggers.
 *
 * Run once:  php tools/migrate_courses_links.php
 *
 * Normalizes course links into a dedicated table instead of hardcoded
 * columns (RegistrationLink, EvaluationsLink, PathLAN, etc.).
 * Existing columns are preserved for backwards compatibility.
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

$exists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='courses_links'")->fetchColumn();
if (!$exists) {
    echo "Creating courses_links table...\n";
    $db->exec("
        CREATE TABLE courses_links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            CourseID TEXT NOT NULL,
            url TEXT NOT NULL,
            title TEXT NOT NULL,
            description TEXT,
            created_by TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            updated_at TEXT,
            sort_order INTEGER DEFAULT 0,
            FOREIGN KEY (CourseID) REFERENCES courses(CourseID)
        )
    ");
    $db->exec("CREATE INDEX idx_courses_links_courseid ON courses_links(CourseID)");

    $db->exec("
    CREATE TRIGGER audit_courses_links_ins AFTER INSERT ON courses_links BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('courses_links.inserted', 'courses_links', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'CourseID', NEW.CourseID, 'url', NEW.url, 'title', NEW.title,
                'description', NEW.description, 'created_by', NEW.created_by));
    END
    ");
    $db->exec("
    CREATE TRIGGER audit_courses_links_upd AFTER UPDATE ON courses_links BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('courses_links.updated', 'courses_links', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('id', OLD.id, 'CourseID', OLD.CourseID, 'url', OLD.url, 'title', OLD.title,
                    'description', OLD.description, 'sort_order', OLD.sort_order),
                json_object('id', NEW.id, 'CourseID', NEW.CourseID, 'url', NEW.url, 'title', NEW.title,
                    'description', NEW.description, 'sort_order', NEW.sort_order)));
    END
    ");
    $db->exec("
    CREATE TRIGGER audit_courses_links_del AFTER DELETE ON courses_links BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('courses_links.deleted', 'courses_links', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'CourseID', OLD.CourseID, 'url', OLD.url, 'title', OLD.title,
                'description', OLD.description, 'created_by', OLD.created_by));
    END
    ");
    echo "Table and triggers created.\n";
} else {
    echo "courses_links already exists.\n";
}

echo "\nMigration complete.\n";
