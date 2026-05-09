<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add person_id INTEGER column to courses_people.
 *
 * Phase 2a of the people.id migration (issue #78). The largest of the
 * eight Phase 2a tables — courses_people is the historical course
 * team junction table imported from the legacy system, so expect a
 * large backfill volume and possibly several orphans (people who
 * were on a course team years ago and have since been removed from
 * the people table).
 *
 * Idempotent. Safe to re-run.
 *
 * Run once:  php tools/migrate_courses_people_person_id.php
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

$cols = array_column($db->query("PRAGMA table_info(courses_people)")->fetchAll(PDO::FETCH_ASSOC), 'name');

if (!in_array('person_id', $cols, true)) {
    echo "Adding person_id column...\n";
    $db->exec("ALTER TABLE courses_people ADD COLUMN person_id INTEGER REFERENCES people(id)");
} else {
    echo "person_id already exists.\n";
}

$nullCount = (int)$db->query("SELECT COUNT(*) FROM courses_people WHERE person_id IS NULL")->fetchColumn();
if ($nullCount > 0) {
    echo "Backfilling person_id for $nullCount row(s)...\n";
    $db->exec("
        UPDATE courses_people
        SET person_id = (SELECT p.id FROM people p WHERE LOWER(p.IDIR) = LOWER(courses_people.IDIR))
        WHERE person_id IS NULL
    ");

    $orphans = (int)$db->query("SELECT COUNT(*) FROM courses_people WHERE person_id IS NULL")->fetchColumn();
    if ($orphans > 0) {
        echo "  WARNING: $orphans courses_people row(s) reference an IDIR not in people.\n";
        $rows = $db->query("
            SELECT CourseID, IDIR, Role, Date FROM courses_people
            WHERE person_id IS NULL
            ORDER BY IDIR, CourseID, Role
            LIMIT 50
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            echo "    course={$r['CourseID']} IDIR={$r['IDIR']} role={$r['Role']} date={$r['Date']}\n";
        }
        if ($orphans > 50) {
            echo "    ... and " . ($orphans - 50) . " more (showing first 50)\n";
        }
    }
} else {
    echo "All courses_people rows already have person_id.\n";
}

$indexes = array_column($db->query("PRAGMA index_list(courses_people)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('idx_courses_people_person_id', $indexes, true)) {
    echo "Creating idx_courses_people_person_id...\n";
    $db->exec("CREATE INDEX idx_courses_people_person_id ON courses_people(person_id)");
} else {
    echo "Index already exists.\n";
}

echo "Updating courses_people audit triggers...\n";
$db->exec("DROP TRIGGER IF EXISTS audit_courses_people_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_courses_people_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_courses_people_del");

$db->exec("
CREATE TRIGGER audit_courses_people_ins AFTER INSERT ON courses_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_people.inserted', 'courses_people', NEW.CourseID || ':' || NEW.IDIR, 'insert',
        audit_actor(), audit_ip(),
        json_object('CourseID', NEW.CourseID, 'Role', NEW.Role, 'IDIR', NEW.IDIR, 'person_id', NEW.person_id,
            'Date', NEW.Date, 'ended_at', NEW.ended_at));
END
");

$db->exec("
CREATE TRIGGER audit_courses_people_upd AFTER UPDATE ON courses_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_people.updated', 'courses_people', NEW.CourseID || ':' || NEW.IDIR, 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('CourseID', OLD.CourseID, 'Role', OLD.Role, 'IDIR', OLD.IDIR, 'person_id', OLD.person_id,
                'Date', OLD.Date, 'ended_at', OLD.ended_at),
            json_object('CourseID', NEW.CourseID, 'Role', NEW.Role, 'IDIR', NEW.IDIR, 'person_id', NEW.person_id,
                'Date', NEW.Date, 'ended_at', NEW.ended_at)));
END
");

$db->exec("
CREATE TRIGGER audit_courses_people_del AFTER DELETE ON courses_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_people.deleted', 'courses_people', OLD.CourseID || ':' || OLD.IDIR, 'delete',
        audit_actor(), audit_ip(),
        json_object('CourseID', OLD.CourseID, 'Role', OLD.Role, 'IDIR', OLD.IDIR, 'person_id', OLD.person_id,
            'Date', OLD.Date, 'ended_at', OLD.ended_at));
END
");

$total = (int)$db->query("SELECT COUNT(*) FROM courses_people")->fetchColumn();
$linked = (int)$db->query("SELECT COUNT(*) FROM courses_people WHERE person_id IS NOT NULL")->fetchColumn();

echo "\nMigration complete.\n";
echo "  courses_people rows total : $total\n";
echo "  courses_people with person_id : $linked\n";
