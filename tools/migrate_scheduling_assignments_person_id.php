<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add person_id INTEGER column to scheduling_assignments.
 *
 * Phase 2a of the people.id migration (issue #78). Backfills person_id
 * from people.id via case-insensitive IDIR match. Audit triggers updated
 * to capture the new column.
 *
 * Idempotent. Safe to re-run.
 *
 * Run once:  php tools/migrate_scheduling_assignments_person_id.php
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

$tableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='scheduling_assignments'")->fetchColumn();
if (!$tableExists) {
    echo "scheduling_assignments table missing.\n";
    exit(1);
}

$cols = array_column($db->query("PRAGMA table_info(scheduling_assignments)")->fetchAll(PDO::FETCH_ASSOC), 'name');

if (!in_array('person_id', $cols, true)) {
    echo "Adding person_id column...\n";
    $db->exec("ALTER TABLE scheduling_assignments ADD COLUMN person_id INTEGER REFERENCES people(id)");
} else {
    echo "person_id already exists.\n";
}

$nullCount = (int)$db->query("SELECT COUNT(*) FROM scheduling_assignments WHERE person_id IS NULL")->fetchColumn();
if ($nullCount > 0) {
    echo "Backfilling person_id for $nullCount row(s)...\n";
    $db->exec("
        UPDATE scheduling_assignments
        SET person_id = (
            SELECT p.id FROM people p WHERE LOWER(p.IDIR) = LOWER(scheduling_assignments.IDIR)
        )
        WHERE person_id IS NULL
    ");

    $orphans = (int)$db->query("SELECT COUNT(*) FROM scheduling_assignments WHERE person_id IS NULL")->fetchColumn();
    if ($orphans > 0) {
        echo "  WARNING: $orphans row(s) reference an idir not in people.\n";
        $rows = $db->query("SELECT id, scheduling_class_id, IDIR, role FROM scheduling_assignments WHERE person_id IS NULL")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            echo "    id={$r['id']} class={$r['scheduling_class_id']} IDIR={$r['IDIR']} role={$r['role']}\n";
        }
    }
} else {
    echo "All scheduling_assignments rows already have person_id.\n";
}

$indexes = array_column($db->query("PRAGMA index_list(scheduling_assignments)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('idx_scheduling_assignments_person_id', $indexes, true)) {
    echo "Creating idx_scheduling_assignments_person_id...\n";
    $db->exec("CREATE INDEX idx_scheduling_assignments_person_id ON scheduling_assignments(person_id)");
} else {
    echo "Index already exists.\n";
}

echo "Updating scheduling_assignments audit triggers...\n";
$db->exec("DROP TRIGGER IF EXISTS audit_scheduling_assign_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_scheduling_assign_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_scheduling_assign_del");

$db->exec("
CREATE TRIGGER audit_scheduling_assign_ins AFTER INSERT ON scheduling_assignments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_assignments.inserted', 'scheduling_assignments', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'scheduling_class_id', NEW.scheduling_class_id,
            'IDIR', NEW.IDIR, 'person_id', NEW.person_id, 'role', NEW.role, 'status', NEW.status,
            'tech_type', NEW.tech_type, 'tech_hours', NEW.tech_hours, 'assigned_by', NEW.assigned_by));
END
");

$db->exec("
CREATE TRIGGER audit_scheduling_assign_upd AFTER UPDATE ON scheduling_assignments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('scheduling_assignments.updated', 'scheduling_assignments', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'scheduling_class_id', OLD.scheduling_class_id,
                'IDIR', OLD.IDIR, 'person_id', OLD.person_id, 'role', OLD.role, 'status', OLD.status, 'response_note', OLD.response_note,
                'tech_type', OLD.tech_type, 'tech_hours', OLD.tech_hours),
            json_object('id', NEW.id, 'scheduling_class_id', NEW.scheduling_class_id,
                'IDIR', NEW.IDIR, 'person_id', NEW.person_id, 'role', NEW.role, 'status', NEW.status, 'response_note', NEW.response_note,
                'tech_type', NEW.tech_type, 'tech_hours', NEW.tech_hours)));
END
");

$db->exec("
CREATE TRIGGER audit_scheduling_assign_del AFTER DELETE ON scheduling_assignments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_assignments.deleted', 'scheduling_assignments', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'scheduling_class_id', OLD.scheduling_class_id,
            'IDIR', OLD.IDIR, 'person_id', OLD.person_id, 'role', OLD.role, 'status', OLD.status,
            'tech_type', OLD.tech_type, 'tech_hours', OLD.tech_hours));
END
");

$total = (int)$db->query("SELECT COUNT(*) FROM scheduling_assignments")->fetchColumn();
$linked = (int)$db->query("SELECT COUNT(*) FROM scheduling_assignments WHERE person_id IS NOT NULL")->fetchColumn();

echo "\nMigration complete.\n";
echo "  scheduling_assignments rows total : $total\n";
echo "  scheduling_assignments with person_id : $linked\n";
