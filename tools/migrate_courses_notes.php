<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create courses_notes table with audit triggers.
 *
 * Run once:  php tools/migrate_courses_notes.php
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

$tables = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='courses_notes'")->fetchColumn();
if (!$tables) {
    echo "Creating courses_notes table...\n";
    $db->exec("
        CREATE TABLE courses_notes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            CourseID TEXT NOT NULL,
            Note TEXT NOT NULL,
            created_by TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            updated_at TEXT,
            FOREIGN KEY (CourseID) REFERENCES courses(CourseID)
        )
    ");
    $db->exec("CREATE INDEX idx_courses_notes_courseid ON courses_notes(CourseID)");

    $db->exec("
    CREATE TRIGGER audit_courses_notes_ins AFTER INSERT ON courses_notes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('courses_notes.inserted', 'courses_notes', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
            json_object('id', NEW.id, 'CourseID', NEW.CourseID, 'Note', NEW.Note,
                'created_by', NEW.created_by, 'created_at', NEW.created_at));
    END
    ");
    $db->exec("
    CREATE TRIGGER audit_courses_notes_upd AFTER UPDATE ON courses_notes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('courses_notes.updated', 'courses_notes', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('id', OLD.id, 'CourseID', OLD.CourseID, 'Note', OLD.Note,
                    'created_by', OLD.created_by, 'updated_at', OLD.updated_at),
                json_object('id', NEW.id, 'CourseID', NEW.CourseID, 'Note', NEW.Note,
                    'created_by', NEW.created_by, 'updated_at', NEW.updated_at)));
    END
    ");
    $db->exec("
    CREATE TRIGGER audit_courses_notes_del AFTER DELETE ON courses_notes BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('courses_notes.deleted', 'courses_notes', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
            json_object('id', OLD.id, 'CourseID', OLD.CourseID, 'Note', OLD.Note,
                'created_by', OLD.created_by, 'created_at', OLD.created_at));
    END
    ");
    echo "Table and triggers created.\n";
} else {
    echo "courses_notes already exists.\n";
}

echo "\nMigration complete.\n";
