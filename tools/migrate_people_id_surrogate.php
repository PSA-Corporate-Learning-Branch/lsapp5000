<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add surrogate `id` INTEGER column to people table.
 *
 * Phase 1 of the people.id migration (issue #78). Adds a stable internal
 * identifier so future phases can migrate FK columns away from IDIR. IDIR
 * remains the PRIMARY KEY for now; this column is just UNIQUE.
 *
 * Backfill uses rowid, which is monotonic and stable in SQLite. Existing
 * rows get id = their current rowid; new inserts must specify id explicitly
 * (Phase 2 will update writers to do this via a helper).
 *
 * Also adds a case-insensitive uniqueness index on IDIR to harden the
 * implicit uniqueness that auth.php's LOWER(IDIR) lookups already rely on.
 *
 * Idempotent. Safe to re-run.
 *
 * Run once:  php tools/migrate_people_id_surrogate.php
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

$columns = $db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('id', $columnNames, true)) {
    echo "Adding id column to people...\n";
    $db->exec("ALTER TABLE people ADD COLUMN id INTEGER");
} else {
    echo "id column already exists.\n";
}

$nullCount = (int)$db->query("SELECT COUNT(*) FROM people WHERE id IS NULL")->fetchColumn();
if ($nullCount > 0) {
    echo "Backfilling id from rowid for $nullCount row(s)...\n";
    $db->exec("UPDATE people SET id = rowid WHERE id IS NULL");
} else {
    echo "All people rows already have an id.\n";
}

$indexes = $db->query("PRAGMA index_list(people)")->fetchAll(PDO::FETCH_ASSOC);
$existingIndexNames = array_column($indexes, 'name');

$hasUniqueId = false;
foreach ($indexes as $idx) {
    if ((int)$idx['unique'] !== 1) {
        continue;
    }
    $cols = $db->query("PRAGMA index_info(" . $db->quote($idx['name']) . ")")->fetchAll(PDO::FETCH_ASSOC);
    $colNames = array_map(fn($c) => $c['name'], $cols);
    if ($colNames === ['id']) {
        $hasUniqueId = true;
        break;
    }
}
if (!$hasUniqueId) {
    echo "Creating unique index on people.id...\n";
    $db->exec("CREATE UNIQUE INDEX idx_people_id ON people(id)");
} else {
    echo "Unique index on people.id already exists.\n";
}

if (!in_array('idx_people_idir_nocase', $existingIndexNames, true)) {
    echo "Creating case-insensitive unique index on people.IDIR...\n";
    $dupCount = (int)$db->query("
        SELECT COUNT(*) FROM (
            SELECT LOWER(IDIR) AS lidir, COUNT(*) c FROM people GROUP BY lidir HAVING c > 1
        )
    ")->fetchColumn();
    if ($dupCount > 0) {
        echo "  WARNING: $dupCount IDIR group(s) collide case-insensitively. Resolve manually before retrying.\n";
        echo "  Query: SELECT LOWER(IDIR) lidir, GROUP_CONCAT(IDIR) idirs FROM people GROUP BY lidir HAVING COUNT(*) > 1;\n";
        exit(1);
    }
    $db->exec("CREATE UNIQUE INDEX idx_people_idir_nocase ON people(IDIR COLLATE NOCASE)");
} else {
    echo "Case-insensitive IDIR index already exists.\n";
}

// Post-Phase-E short-circuit: if the people table is already in
// snake_case state (idir column present in lowercase), schema.sql has
// already defined the canonical audit_people_* triggers referencing
// snake_case columns. The PascalCase trigger DDL below would clobber
// them and break every people write.
$hasLowercaseIdir = false;
foreach ($columns as $c) {
    if ($c['name'] === 'idir') {
        $hasLowercaseIdir = true;
        break;
    }
}
if ($hasLowercaseIdir) {
    echo "Post-Phase-E people schema detected (idir column is lowercase). "
       . "Schema.sql already provides the canonical triggers — skipping rebuild.\n";
    echo "\nMigration complete (id backfill only).\n";
    $total = (int)$db->query("SELECT COUNT(*) FROM people")->fetchColumn();
    $withId = (int)$db->query("SELECT COUNT(*) FROM people WHERE id IS NOT NULL")->fetchColumn();
    $maxId = (int)$db->query("SELECT COALESCE(MAX(id), 0) FROM people")->fetchColumn();
    echo "  people rows total : $total\n";
    echo "  people rows with id : $withId\n";
    echo "  next available id : " . ($maxId + 1) . "\n";
    exit(0);
}

echo "Updating people audit triggers to include id...\n";

$db->exec("DROP TRIGGER IF EXISTS audit_people_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_people_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_people_del");

$jsonCols = "
    'id', %s.id, 'IDIR', %s.IDIR, 'Role', %s.Role, 'Name', %s.Name, 'preferred_name', %s.preferred_name,
    'Email', %s.Email, 'Status', %s.Status, 'Phone', %s.Phone, 'Title', %s.Title,
    'Super', %s.Super, 'Director', %s.Director, 'Pronouns', %s.Pronouns, 'Colors', %s.Colors,
    'iStore', %s.iStore, 'kepler', %s.kepler,
    'level1_program', %s.level1_program, 'level2_division', %s.level2_division,
    'level3_branch', %s.level3_branch, 'jobcode_desc', %s.jobcode_desc,
    'GUID', %s.GUID, 'audit_flag', %s.audit_flag, 'profile_image', %s.profile_image,
    'github_handle', %s.github_handle, 'contractor_org', %s.contractor_org, 'role_level', %s.role_level,
    'flex_schedule', %s.flex_schedule, 'email_notification_mode', %s.email_notification_mode
";

$newJson = str_replace('%s', 'NEW', $jsonCols);
$oldJson = str_replace('%s', 'OLD', $jsonCols);

$db->exec("
CREATE TRIGGER audit_people_ins AFTER INSERT ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.inserted', 'people', NEW.IDIR, 'insert', audit_actor(), audit_ip(),
        json_object($newJson));
END
");

$db->exec("
CREATE TRIGGER audit_people_upd AFTER UPDATE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('people.updated', 'people', NEW.IDIR, 'update', audit_actor(), audit_ip(),
        audit_diff(json_object($oldJson), json_object($newJson)));
END
");

$db->exec("
CREATE TRIGGER audit_people_del AFTER DELETE ON people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('people.deleted', 'people', OLD.IDIR, 'delete', audit_actor(), audit_ip(),
        json_object($oldJson));
END
");

$total = (int)$db->query("SELECT COUNT(*) FROM people")->fetchColumn();
$withId = (int)$db->query("SELECT COUNT(*) FROM people WHERE id IS NOT NULL")->fetchColumn();
$maxId = (int)$db->query("SELECT COALESCE(MAX(id), 0) FROM people")->fetchColumn();

echo "\nMigration complete.\n";
echo "  people rows total : $total\n";
echo "  people rows with id : $withId\n";
echo "  next available id : " . ($maxId + 1) . "\n";
