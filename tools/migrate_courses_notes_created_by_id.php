<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add created_by_id INTEGER column to courses_notes.
 *
 * Phase 2b of the people.id migration (issue #78). courses_notes.created_by
 * is a logical pointer (no declared FK) but is actively joined to people
 * in course.php to display the note author. Adds created_by_id INTEGER FK
 * that resolves to the person's stable id.
 *
 * Idempotent. Safe to re-run.
 *
 * Run once:  php tools/migrate_courses_notes_created_by_id.php
 *
 * Prerequisite: tools/migrate_people_id_surrogate.php must have run.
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

$peopleCols = array_column($db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('id', $peopleCols, true)) {
    echo "people.id is missing — run tools/migrate_people_id_surrogate.php first.\n";
    exit(1);
}

$cols = array_column($db->query("PRAGMA table_info(courses_notes)")->fetchAll(PDO::FETCH_ASSOC), 'name');

if (!in_array('created_by_id', $cols, true)) {
    echo "Adding created_by_id column...\n";
    $db->exec("ALTER TABLE courses_notes ADD COLUMN created_by_id INTEGER REFERENCES people(id)");
} else {
    echo "created_by_id already exists.\n";
}

$nullCount = (int)$db->query("SELECT COUNT(*) FROM courses_notes WHERE created_by_id IS NULL AND created_by IS NOT NULL")->fetchColumn();
if ($nullCount > 0) {
    echo "Backfilling created_by_id for $nullCount row(s)...\n";
    $db->exec("
        UPDATE courses_notes
        SET created_by_id = (SELECT p.id FROM people p WHERE LOWER(p.IDIR) = LOWER(courses_notes.created_by))
        WHERE created_by_id IS NULL AND created_by IS NOT NULL
    ");

    $orphans = (int)$db->query("SELECT COUNT(*) FROM courses_notes WHERE created_by_id IS NULL AND created_by IS NOT NULL AND created_by != ''")->fetchColumn();
    if ($orphans > 0) {
        echo "  WARNING: $orphans courses_notes row(s) reference a created_by not in people.\n";
        $rows = $db->query("SELECT id, CourseID, created_by FROM courses_notes WHERE created_by_id IS NULL AND created_by IS NOT NULL AND created_by != '' LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            echo "    id={$r['id']} course={$r['CourseID']} created_by={$r['created_by']}\n";
        }
        if ($orphans > 20) {
            echo "    ... and " . ($orphans - 20) . " more (showing first 20)\n";
        }
    }
} else {
    echo "All courses_notes rows already have created_by_id.\n";
}

$indexes = array_column($db->query("PRAGMA index_list(courses_notes)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('idx_courses_notes_created_by_id', $indexes, true)) {
    echo "Creating idx_courses_notes_created_by_id...\n";
    $db->exec("CREATE INDEX idx_courses_notes_created_by_id ON courses_notes(created_by_id)");
} else {
    echo "Index already exists.\n";
}

echo "Updating courses_notes audit triggers...\n";
$db->exec("DROP TRIGGER IF EXISTS audit_courses_notes_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_courses_notes_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_courses_notes_del");

$db->exec("
CREATE TRIGGER audit_courses_notes_ins AFTER INSERT ON courses_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_notes.inserted', 'courses_notes', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'CourseID', NEW.CourseID, 'Note', NEW.Note,
            'created_by', NEW.created_by, 'created_by_id', NEW.created_by_id, 'created_at', NEW.created_at));
END
");

$db->exec("
CREATE TRIGGER audit_courses_notes_upd AFTER UPDATE ON courses_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_notes.updated', 'courses_notes', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'CourseID', OLD.CourseID, 'Note', OLD.Note,
                'created_by', OLD.created_by, 'created_by_id', OLD.created_by_id, 'updated_at', OLD.updated_at),
            json_object('id', NEW.id, 'CourseID', NEW.CourseID, 'Note', NEW.Note,
                'created_by', NEW.created_by, 'created_by_id', NEW.created_by_id, 'updated_at', NEW.updated_at)));
END
");

$db->exec("
CREATE TRIGGER audit_courses_notes_del AFTER DELETE ON courses_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_notes.deleted', 'courses_notes', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'CourseID', OLD.CourseID, 'Note', OLD.Note,
            'created_by', OLD.created_by, 'created_by_id', OLD.created_by_id, 'created_at', OLD.created_at));
END
");

$total = (int)$db->query("SELECT COUNT(*) FROM courses_notes")->fetchColumn();
$linked = (int)$db->query("SELECT COUNT(*) FROM courses_notes WHERE created_by_id IS NOT NULL")->fetchColumn();

echo "\nMigration complete.\n";
echo "  courses_notes rows total : $total\n";
echo "  courses_notes with created_by_id : $linked\n";
