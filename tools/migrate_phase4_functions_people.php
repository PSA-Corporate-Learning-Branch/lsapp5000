<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase 4 migration (issue #78): drop functions_people.person_idir.
 *
 * The person_idir column is part of the PRIMARY KEY, so this requires
 * a table rebuild. Replaces PK (function_id, person_idir) with
 * PK (function_id, person_id) and makes person_id NOT NULL.
 *
 * Audit triggers' entity_id construction switches from
 * function_id||':'||person_idir to function_id||':'||person_id.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$cols = array_column($db->query("PRAGMA table_info(functions_people)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('person_idir', $cols, true)) {
    echo "functions_people.person_idir already dropped — nothing to do.\n";
    exit(0);
}

$orphans = (int)$db->query("SELECT COUNT(*) FROM functions_people WHERE person_id IS NULL")->fetchColumn();
if ($orphans > 0) {
    echo "ABORT: $orphans functions_people row(s) have NULL person_id.\n";
    exit(1);
}

echo "Rebuilding functions_people (drop person_idir, person_id NOT NULL, new PK)...\n";

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

$db->exec("DROP TRIGGER IF EXISTS audit_functions_people_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_functions_people_del");
$db->exec("DROP INDEX IF EXISTS idx_functions_people_person");
$db->exec("DROP INDEX IF EXISTS idx_functions_people_person_id");
$db->exec("DROP INDEX IF EXISTS idx_functions_people_function");

$db->exec("
    CREATE TABLE functions_people_new (
        function_id INTEGER NOT NULL,
        person_id INTEGER NOT NULL REFERENCES people(id),
        PRIMARY KEY (function_id, person_id),
        FOREIGN KEY (function_id) REFERENCES functions(id) ON DELETE CASCADE
    )
");

$db->exec("
    INSERT INTO functions_people_new (function_id, person_id)
    SELECT function_id, person_id FROM functions_people
");

$db->exec("DROP TABLE functions_people");
$db->exec("ALTER TABLE functions_people_new RENAME TO functions_people");

$db->exec("CREATE INDEX idx_functions_people_function ON functions_people(function_id)");
$db->exec("CREATE INDEX idx_functions_people_person_id ON functions_people(person_id)");

$db->exec("
    CREATE TRIGGER audit_functions_people_ins AFTER INSERT ON functions_people BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('functions_people.inserted', 'functions_people',
            CAST(NEW.function_id AS TEXT) || ':' || CAST(NEW.person_id AS TEXT), 'insert',
            audit_actor(), audit_ip(),
            json_object('function_id', NEW.function_id, 'person_id', NEW.person_id));
    END
");
$db->exec("
    CREATE TRIGGER audit_functions_people_del AFTER DELETE ON functions_people BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('functions_people.deleted', 'functions_people',
            CAST(OLD.function_id AS TEXT) || ':' || CAST(OLD.person_id AS TEXT), 'delete',
            audit_actor(), audit_ip(),
            json_object('function_id', OLD.function_id, 'person_id', OLD.person_id));
    END
");

$db->commit();
$db->exec('PRAGMA foreign_keys = ON');

$total = (int)$db->query("SELECT COUNT(*) FROM functions_people")->fetchColumn();
echo "  functions_people rebuilt. Total rows: $total\n";
echo "Done.\n";
