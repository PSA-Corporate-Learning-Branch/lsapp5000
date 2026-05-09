<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Rename functions_people.person_id (TEXT, holds IDIR) to
 * person_idir, and add a new person_id INTEGER column referencing
 * people(id).
 *
 * Phase 2a of the people.id migration (issue #78). This is a column
 * rename + add. The existing TEXT column was confusingly named — it
 * held an IDIR string but was called person_id. After this migration
 * the table follows the convention used elsewhere: person_idir for
 * the legacy text identifier, person_id for the integer FK.
 *
 * Idempotent. Safe to re-run.
 *
 * Run once:  php tools/migrate_functions_people_person_id.php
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

$peopleCols = array_column($db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('id', $peopleCols, true)) {
    echo "people.id is missing — run tools/migrate_people_id_surrogate.php first.\n";
    exit(1);
}

$cols = array_column($db->query("PRAGMA table_info(functions_people)")->fetchAll(PDO::FETCH_ASSOC), 'name');

// SQLite-quirk note: ALTER TABLE RENAME COLUMN automatically rewrites
// references in trigger bodies. We still drop/recreate triggers below
// to make sure they include the new person_id column.

if (in_array('person_id', $cols, true) && !in_array('person_idir', $cols, true)) {
    // Old shape: person_id is the TEXT IDIR column. Rename it.
    echo "Renaming person_id (TEXT) to person_idir...\n";
    $db->exec("ALTER TABLE functions_people RENAME COLUMN person_id TO person_idir");
    $cols = array_column($db->query("PRAGMA table_info(functions_people)")->fetchAll(PDO::FETCH_ASSOC), 'name');
} else {
    echo "person_idir already exists or person_id already renamed.\n";
}

if (!in_array('person_id', $cols, true)) {
    echo "Adding person_id INTEGER column...\n";
    $db->exec("ALTER TABLE functions_people ADD COLUMN person_id INTEGER REFERENCES people(id)");
} else {
    echo "person_id (INTEGER) column already exists.\n";
}

$nullCount = (int)$db->query("SELECT COUNT(*) FROM functions_people WHERE person_id IS NULL")->fetchColumn();
if ($nullCount > 0) {
    echo "Backfilling person_id for $nullCount row(s)...\n";
    $db->exec("
        UPDATE functions_people
        SET person_id = (
            SELECT p.id FROM people p WHERE LOWER(p.IDIR) = LOWER(functions_people.person_idir)
        )
        WHERE person_id IS NULL
    ");

    $orphans = (int)$db->query("SELECT COUNT(*) FROM functions_people WHERE person_id IS NULL")->fetchColumn();
    if ($orphans > 0) {
        echo "  WARNING: $orphans functions_people row(s) reference an idir that does not exist in people.\n";
        $rows = $db->query("SELECT function_id, person_idir FROM functions_people WHERE person_id IS NULL")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            echo "    function_id={$r['function_id']} person_idir={$r['person_idir']}\n";
        }
    }
} else {
    echo "All functions_people rows already have person_id.\n";
}

$indexes = array_column($db->query("PRAGMA index_list(functions_people)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('idx_functions_people_person_id', $indexes, true)) {
    echo "Creating idx_functions_people_person_id...\n";
    $db->exec("CREATE INDEX idx_functions_people_person_id ON functions_people(person_id)");
} else {
    echo "Index idx_functions_people_person_id already exists.\n";
}

echo "Updating functions_people audit triggers...\n";
$db->exec("DROP TRIGGER IF EXISTS audit_functions_people_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_functions_people_del");

$db->exec("
CREATE TRIGGER audit_functions_people_ins AFTER INSERT ON functions_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('functions_people.inserted', 'functions_people',
        CAST(NEW.function_id AS TEXT) || ':' || NEW.person_idir, 'insert', audit_actor(), audit_ip(),
        json_object('function_id', NEW.function_id, 'person_idir', NEW.person_idir, 'person_id', NEW.person_id));
END
");

$db->exec("
CREATE TRIGGER audit_functions_people_del AFTER DELETE ON functions_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('functions_people.deleted', 'functions_people',
        CAST(OLD.function_id AS TEXT) || ':' || OLD.person_idir, 'delete', audit_actor(), audit_ip(),
        json_object('function_id', OLD.function_id, 'person_idir', OLD.person_idir, 'person_id', OLD.person_id));
END
");

$total = (int)$db->query("SELECT COUNT(*) FROM functions_people")->fetchColumn();
$linked = (int)$db->query("SELECT COUNT(*) FROM functions_people WHERE person_id IS NOT NULL")->fetchColumn();

echo "\nMigration complete.\n";
echo "  functions_people rows total : $total\n";
echo "  functions_people with person_id : $linked\n";
