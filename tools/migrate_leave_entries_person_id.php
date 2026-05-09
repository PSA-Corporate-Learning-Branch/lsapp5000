<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add person_id and created_by_id INTEGER columns to leave_entries.
 *
 * Phase 2a of the people.id migration (issue #78). Backfills both columns
 * from people.id via case-insensitive IDIR match. Audit triggers updated
 * to capture the new columns.
 *
 * Idempotent. Safe to re-run.
 *
 * Run once:  php tools/migrate_leave_entries_person_id.php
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

$tableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='leave_entries'")->fetchColumn();
if (!$tableExists) {
    echo "leave_entries table missing.\n";
    exit(1);
}

$cols = array_column($db->query("PRAGMA table_info(leave_entries)")->fetchAll(PDO::FETCH_ASSOC), 'name');

if (!in_array('person_id', $cols, true)) {
    echo "Adding person_id column...\n";
    $db->exec("ALTER TABLE leave_entries ADD COLUMN person_id INTEGER REFERENCES people(id)");
} else {
    echo "person_id already exists.\n";
}

if (!in_array('created_by_id', $cols, true)) {
    echo "Adding created_by_id column...\n";
    $db->exec("ALTER TABLE leave_entries ADD COLUMN created_by_id INTEGER REFERENCES people(id)");
} else {
    echo "created_by_id already exists.\n";
}

$personNullCount = (int)$db->query("SELECT COUNT(*) FROM leave_entries WHERE person_id IS NULL")->fetchColumn();
if ($personNullCount > 0) {
    echo "Backfilling person_id for $personNullCount row(s)...\n";
    $db->exec("
        UPDATE leave_entries
        SET person_id = (SELECT p.id FROM people p WHERE LOWER(p.IDIR) = LOWER(leave_entries.person_idir))
        WHERE person_id IS NULL
    ");

    $orphans = (int)$db->query("SELECT COUNT(*) FROM leave_entries WHERE person_id IS NULL")->fetchColumn();
    if ($orphans > 0) {
        echo "  WARNING: $orphans leave_entries row(s) reference a person_idir not in people.\n";
        $rows = $db->query("SELECT id, person_idir, start_date FROM leave_entries WHERE person_id IS NULL")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            echo "    id={$r['id']} person_idir={$r['person_idir']} start_date={$r['start_date']}\n";
        }
    }
} else {
    echo "All leave_entries rows already have person_id.\n";
}

$createdByNullCount = (int)$db->query("SELECT COUNT(*) FROM leave_entries WHERE created_by_id IS NULL")->fetchColumn();
if ($createdByNullCount > 0) {
    echo "Backfilling created_by_id for $createdByNullCount row(s)...\n";
    $db->exec("
        UPDATE leave_entries
        SET created_by_id = (SELECT p.id FROM people p WHERE LOWER(p.IDIR) = LOWER(leave_entries.created_by))
        WHERE created_by_id IS NULL
    ");

    $orphans = (int)$db->query("SELECT COUNT(*) FROM leave_entries WHERE created_by_id IS NULL")->fetchColumn();
    if ($orphans > 0) {
        echo "  WARNING: $orphans leave_entries row(s) reference a created_by not in people.\n";
        $rows = $db->query("SELECT id, created_by, start_date FROM leave_entries WHERE created_by_id IS NULL")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            echo "    id={$r['id']} created_by={$r['created_by']} start_date={$r['start_date']}\n";
        }
    }
} else {
    echo "All leave_entries rows already have created_by_id.\n";
}

$indexes = array_column($db->query("PRAGMA index_list(leave_entries)")->fetchAll(PDO::FETCH_ASSOC), 'name');
foreach ([
    'idx_leave_entries_person_id' => 'person_id',
    'idx_leave_entries_created_by_id' => 'created_by_id',
] as $idxName => $col) {
    if (!in_array($idxName, $indexes, true)) {
        echo "Creating $idxName...\n";
        $db->exec("CREATE INDEX $idxName ON leave_entries($col)");
    } else {
        echo "Index $idxName already exists.\n";
    }
}

echo "Updating leave_entries audit triggers...\n";
$db->exec("DROP TRIGGER IF EXISTS audit_leave_entries_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_leave_entries_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_leave_entries_del");

$db->exec("
CREATE TRIGGER audit_leave_entries_ins AFTER INSERT ON leave_entries BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('leave_entries.inserted', 'leave_entries', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'person_idir', NEW.person_idir, 'person_id', NEW.person_id, 'leave_type_id', NEW.leave_type_id,
            'start_date', NEW.start_date, 'end_date', NEW.end_date,
            'start_portion', NEW.start_portion, 'end_portion', NEW.end_portion,
            'source', NEW.source, 'created_by', NEW.created_by, 'created_by_id', NEW.created_by_id));
END
");

$db->exec("
CREATE TRIGGER audit_leave_entries_upd AFTER UPDATE ON leave_entries BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('leave_entries.updated', 'leave_entries', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'person_idir', OLD.person_idir, 'person_id', OLD.person_id, 'leave_type_id', OLD.leave_type_id,
                'start_date', OLD.start_date, 'end_date', OLD.end_date,
                'start_portion', OLD.start_portion, 'end_portion', OLD.end_portion,
                'notes', OLD.notes, 'source', OLD.source),
            json_object('id', NEW.id, 'person_idir', NEW.person_idir, 'person_id', NEW.person_id, 'leave_type_id', NEW.leave_type_id,
                'start_date', NEW.start_date, 'end_date', NEW.end_date,
                'start_portion', NEW.start_portion, 'end_portion', NEW.end_portion,
                'notes', NEW.notes, 'source', NEW.source)));
END
");

$db->exec("
CREATE TRIGGER audit_leave_entries_del AFTER DELETE ON leave_entries BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('leave_entries.deleted', 'leave_entries', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'person_idir', OLD.person_idir, 'person_id', OLD.person_id, 'leave_type_id', OLD.leave_type_id,
            'start_date', OLD.start_date, 'end_date', OLD.end_date));
END
");

$total = (int)$db->query("SELECT COUNT(*) FROM leave_entries")->fetchColumn();
$personLinked = (int)$db->query("SELECT COUNT(*) FROM leave_entries WHERE person_id IS NOT NULL")->fetchColumn();
$createdByLinked = (int)$db->query("SELECT COUNT(*) FROM leave_entries WHERE created_by_id IS NOT NULL")->fetchColumn();

echo "\nMigration complete.\n";
echo "  leave_entries rows total : $total\n";
echo "  leave_entries with person_id : $personLinked\n";
echo "  leave_entries with created_by_id : $createdByLinked\n";
