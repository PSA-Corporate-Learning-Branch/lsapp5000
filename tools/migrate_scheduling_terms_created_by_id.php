<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add created_by_id INTEGER column to scheduling_terms.
 *
 * Phase 2a of the people.id migration (issue #78). Backfills created_by_id
 * from people.id via case-insensitive IDIR match. Audit insert trigger
 * updated to include the new column.
 *
 * Idempotent. Safe to re-run.
 *
 * Run once:  php tools/migrate_scheduling_terms_created_by_id.php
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

$tableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='scheduling_terms'")->fetchColumn();
if (!$tableExists) {
    echo "scheduling_terms table missing.\n";
    exit(1);
}

$cols = array_column($db->query("PRAGMA table_info(scheduling_terms)")->fetchAll(PDO::FETCH_ASSOC), 'name');

if (!in_array('created_by_id', $cols, true)) {
    echo "Adding created_by_id column...\n";
    $db->exec("ALTER TABLE scheduling_terms ADD COLUMN created_by_id INTEGER REFERENCES people(id)");
} else {
    echo "created_by_id already exists.\n";
}

$nullCount = (int)$db->query("SELECT COUNT(*) FROM scheduling_terms WHERE created_by_id IS NULL")->fetchColumn();
if ($nullCount > 0) {
    echo "Backfilling created_by_id for $nullCount row(s)...\n";
    $db->exec("
        UPDATE scheduling_terms
        SET created_by_id = (
            SELECT p.id FROM people p WHERE LOWER(p.IDIR) = LOWER(scheduling_terms.created_by)
        )
        WHERE created_by_id IS NULL
    ");

    $orphans = (int)$db->query("SELECT COUNT(*) FROM scheduling_terms WHERE created_by_id IS NULL")->fetchColumn();
    if ($orphans > 0) {
        echo "  WARNING: $orphans scheduling_terms row(s) reference an idir not in people.\n";
        $rows = $db->query("SELECT id, name, created_by FROM scheduling_terms WHERE created_by_id IS NULL")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            echo "    id={$r['id']} name={$r['name']} created_by={$r['created_by']}\n";
        }
    }
} else {
    echo "All scheduling_terms rows already have created_by_id.\n";
}

$indexes = array_column($db->query("PRAGMA index_list(scheduling_terms)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('idx_scheduling_terms_created_by_id', $indexes, true)) {
    echo "Creating idx_scheduling_terms_created_by_id...\n";
    $db->exec("CREATE INDEX idx_scheduling_terms_created_by_id ON scheduling_terms(created_by_id)");
} else {
    echo "Index already exists.\n";
}

echo "Updating scheduling_terms insert audit trigger...\n";
$db->exec("DROP TRIGGER IF EXISTS audit_scheduling_terms_ins");
$db->exec("
CREATE TRIGGER audit_scheduling_terms_ins AFTER INSERT ON scheduling_terms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_terms.inserted', 'scheduling_terms', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'start_date', NEW.start_date,
            'end_date', NEW.end_date, 'status', NEW.status, 'created_by', NEW.created_by, 'created_by_id', NEW.created_by_id));
END
");

$total = (int)$db->query("SELECT COUNT(*) FROM scheduling_terms")->fetchColumn();
$linked = (int)$db->query("SELECT COUNT(*) FROM scheduling_terms WHERE created_by_id IS NOT NULL")->fetchColumn();

echo "\nMigration complete.\n";
echo "  scheduling_terms rows total : $total\n";
echo "  scheduling_terms with created_by_id : $linked\n";
