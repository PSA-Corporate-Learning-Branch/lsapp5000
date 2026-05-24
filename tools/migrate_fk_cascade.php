<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase F.2 — Add ON DELETE CASCADE to classes_changes and classes_notes.
 *
 * SQLite cannot ALTER a foreign key constraint, so we recreate each table
 * with the new FK definition, preserving data, indexes, and audit triggers.
 */

require_once __DIR__ . '/../includes/db_connection.php';

function hasColumn(PDO $db, string $table, string $col): bool
{
    $stmt = $db->query("PRAGMA table_info('$table')");
    foreach ($stmt as $row) {
        if ($row['name'] === $col) {
            return true;
        }
    }
    return false;
}

function getFKOnDelete(PDO $db, string $table, string $parentTable): ?string
{
    $stmt = $db->query("PRAGMA foreign_key_list('$table')");
    foreach ($stmt as $row) {
        if ($row['table'] === $parentTable) {
            return $row['on_delete'];
        }
    }
    return null;
}

// Idempotency: skip if already CASCADE
$ccAction = getFKOnDelete($db, 'classes_changes', 'classes');
$cnAction = getFKOnDelete($db, 'classes_notes', 'classes');

if ($ccAction === 'CASCADE' && $cnAction === 'CASCADE') {
    echo "Both tables already have ON DELETE CASCADE. Nothing to do.\n";
    exit(0);
}

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

try {
    // --- classes_changes ---
    if ($ccAction !== 'CASCADE') {
        echo "Migrating classes_changes...\n";

        $db->exec("DROP TRIGGER IF EXISTS audit_classes_changes_ins");
        $db->exec("DROP TRIGGER IF EXISTS audit_classes_changes_upd");
        $db->exec("DROP TRIGGER IF EXISTS audit_classes_changes_del");
        $db->exec("DROP INDEX IF EXISTS idx_classes_changes_classid");

        $db->exec("CREATE TABLE classes_changes_new (
            id TEXT PRIMARY KEY,
            class_id TEXT,
            course_name TEXT,
            start_date TEXT,
            city TEXT,
            date_requested TEXT,
            requested_by_person_id INTEGER REFERENCES people(id),
            status TEXT,
            completed_by_person_id INTEGER REFERENCES people(id),
            completed_date TEXT,
            request TEXT,
            request_type TEXT,
            response TEXT,
            scheduled TEXT,
            FOREIGN KEY (class_id) REFERENCES classes(class_id) ON DELETE CASCADE
        )");

        $db->exec("INSERT INTO classes_changes_new SELECT * FROM classes_changes");
        $db->exec("DROP TABLE classes_changes");
        $db->exec("ALTER TABLE classes_changes_new RENAME TO classes_changes");

        $db->exec("CREATE INDEX idx_classes_changes_classid ON classes_changes(class_id)");

        $db->exec("CREATE TRIGGER audit_classes_changes_ins AFTER INSERT ON classes_changes BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('classes_changes.inserted', 'classes_changes', NEW.id, 'insert', audit_actor(), audit_ip(),
                json_object('id', NEW.id, 'class_id', NEW.class_id, 'course_name', NEW.course_name,
                    'start_date', NEW.start_date, 'city', NEW.city, 'date_requested', NEW.date_requested,
                    'requested_by_person_id', NEW.requested_by_person_id, 'status', NEW.status,
                    'completed_by_person_id', NEW.completed_by_person_id, 'completed_date', NEW.completed_date,
                    'request', NEW.request, 'request_type', NEW.request_type, 'response', NEW.response,
                    'scheduled', NEW.scheduled));
        END");
        $db->exec("CREATE TRIGGER audit_classes_changes_upd AFTER UPDATE ON classes_changes BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
            VALUES ('classes_changes.updated', 'classes_changes', NEW.id, 'update', audit_actor(), audit_ip(),
                audit_diff(
                    json_object('id', OLD.id, 'class_id', OLD.class_id, 'course_name', OLD.course_name,
                        'start_date', OLD.start_date, 'city', OLD.city, 'date_requested', OLD.date_requested,
                        'requested_by_person_id', OLD.requested_by_person_id, 'status', OLD.status,
                        'completed_by_person_id', OLD.completed_by_person_id, 'completed_date', OLD.completed_date,
                        'request', OLD.request, 'request_type', OLD.request_type, 'response', OLD.response,
                        'scheduled', OLD.scheduled),
                    json_object('id', NEW.id, 'class_id', NEW.class_id, 'course_name', NEW.course_name,
                        'start_date', NEW.start_date, 'city', NEW.city, 'date_requested', NEW.date_requested,
                        'requested_by_person_id', NEW.requested_by_person_id, 'status', NEW.status,
                        'completed_by_person_id', NEW.completed_by_person_id, 'completed_date', NEW.completed_date,
                        'request', NEW.request, 'request_type', NEW.request_type, 'response', NEW.response,
                        'scheduled', NEW.scheduled)));
        END");
        $db->exec("CREATE TRIGGER audit_classes_changes_del AFTER DELETE ON classes_changes BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('classes_changes.deleted', 'classes_changes', OLD.id, 'delete', audit_actor(), audit_ip(),
                json_object('id', OLD.id, 'class_id', OLD.class_id, 'course_name', OLD.course_name,
                    'start_date', OLD.start_date, 'city', OLD.city, 'date_requested', OLD.date_requested,
                    'requested_by_person_id', OLD.requested_by_person_id, 'status', OLD.status,
                    'completed_by_person_id', OLD.completed_by_person_id, 'completed_date', OLD.completed_date,
                    'request', OLD.request, 'request_type', OLD.request_type, 'response', OLD.response,
                    'scheduled', OLD.scheduled));
        END");

        echo "  classes_changes: done.\n";
    }

    // --- classes_notes ---
    if ($cnAction !== 'CASCADE') {
        echo "Migrating classes_notes...\n";

        $db->exec("DROP TRIGGER IF EXISTS audit_classes_notes_ins");
        $db->exec("DROP TRIGGER IF EXISTS audit_classes_notes_upd");
        $db->exec("DROP TRIGGER IF EXISTS audit_classes_notes_del");
        $db->exec("DROP INDEX IF EXISTS idx_classes_notes_classid");

        $db->exec("CREATE TABLE classes_notes_new (
            id TEXT PRIMARY KEY,
            class_id TEXT,
            date TEXT,
            noted_by_person_id INTEGER REFERENCES people(id),
            note TEXT,
            FOREIGN KEY (class_id) REFERENCES classes(class_id) ON DELETE CASCADE
        )");

        $db->exec("INSERT INTO classes_notes_new SELECT * FROM classes_notes");
        $db->exec("DROP TABLE classes_notes");
        $db->exec("ALTER TABLE classes_notes_new RENAME TO classes_notes");

        $db->exec("CREATE INDEX idx_classes_notes_classid ON classes_notes(class_id)");

        $db->exec("CREATE TRIGGER audit_classes_notes_ins AFTER INSERT ON classes_notes BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('classes_notes.inserted', 'classes_notes', NEW.id, 'insert', audit_actor(), audit_ip(),
                json_object('id', NEW.id, 'class_id', NEW.class_id, 'date', NEW.date,
                    'noted_by_person_id', NEW.noted_by_person_id, 'note', NEW.note));
        END");
        $db->exec("CREATE TRIGGER audit_classes_notes_upd AFTER UPDATE ON classes_notes BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
            VALUES ('classes_notes.updated', 'classes_notes', NEW.id, 'update', audit_actor(), audit_ip(),
                audit_diff(
                    json_object('id', OLD.id, 'class_id', OLD.class_id, 'date', OLD.date,
                        'noted_by_person_id', OLD.noted_by_person_id, 'note', OLD.note),
                    json_object('id', NEW.id, 'class_id', NEW.class_id, 'date', NEW.date,
                        'noted_by_person_id', NEW.noted_by_person_id, 'note', NEW.note)));
        END");
        $db->exec("CREATE TRIGGER audit_classes_notes_del AFTER DELETE ON classes_notes BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('classes_notes.deleted', 'classes_notes', OLD.id, 'delete', audit_actor(), audit_ip(),
                json_object('id', OLD.id, 'class_id', OLD.class_id, 'date', OLD.date,
                    'noted_by_person_id', OLD.noted_by_person_id, 'note', OLD.note));
        END");

        echo "  classes_notes: done.\n";
    }

    $db->commit();
} catch (\Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}

$db->exec('PRAGMA foreign_keys = ON');

// Verify
$violations = $db->query("PRAGMA foreign_key_check")->fetchAll();
echo "FK violations after migration: " . count($violations) . "\n";

$ccAction = getFKOnDelete($db, 'classes_changes', 'classes');
$cnAction = getFKOnDelete($db, 'classes_notes', 'classes');
echo "classes_changes ON DELETE: $ccAction\n";
echo "classes_notes ON DELETE: $cnAction\n";

if ($ccAction !== 'CASCADE' || $cnAction !== 'CASCADE') {
    fwrite(STDERR, "CASCADE not set correctly!\n");
    exit(1);
}

echo "Done.\n";
