<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase 6 migration (issue #78): make people.id the formal PRIMARY KEY.
 *
 * Promotes `id` from `INTEGER UNIQUE` (nullable, manually assigned) to
 * `INTEGER PRIMARY KEY AUTOINCREMENT` (rowid alias, auto-assigned), and demotes
 * `idir` from PRIMARY KEY to `TEXT NOT NULL`. Case-insensitive idir uniqueness
 * stays enforced by idx_people_idir_nocase.
 *
 * Changing which column is the INTEGER PRIMARY KEY requires a table rebuild in
 * SQLite. This is safe now because Phases 2-4 already moved every relational FK
 * onto people(id); nothing keys off idir being the PK anymore. Existing id
 * values are preserved verbatim, so all FK references stay valid.
 *
 * Side benefit: id-less INSERTs (people.php approve path, onboarding.php) now
 * auto-assign a valid id instead of creating NULL-id rows.
 *
 * Triggers and explicit indexes are captured from sqlite_master and re-applied
 * verbatim — they are independent of the PK constraint.
 *
 * Idempotent. Safe to re-run. Must run AFTER migrate_people_id_surrogate.php.
 *
 * Run once:  php tools/migrate_people_id_pk.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$info = $db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC);
$colNames = array_column($info, 'name');

if (!in_array('id', $colNames, true)) {
    echo "ABORT: people.id column is missing. Run migrate_people_id_surrogate.php first.\n";
    exit(1);
}

$idPk = 0;
foreach ($info as $c) {
    if ($c['name'] === 'id') {
        $idPk = (int)$c['pk'];
    }
}
if ($idPk === 1) {
    echo "people.id is already the primary key — nothing to do.\n";
    exit(0);
}

// Safety net: ensure every row has an id before promoting it to PK.
$nullIds = (int)$db->query("SELECT COUNT(*) FROM people WHERE id IS NULL")->fetchColumn();
if ($nullIds > 0) {
    echo "Backfilling id from rowid for $nullIds row(s)...\n";
    $db->exec("UPDATE people SET id = rowid WHERE id IS NULL");
    $stillNull = (int)$db->query("SELECT COUNT(*) FROM people WHERE id IS NULL")->fetchColumn();
    if ($stillNull > 0) {
        echo "ABORT: $stillNull people row(s) still have NULL id after backfill.\n";
        exit(1);
    }
}

// Guard: the rebuilt people_new table has a hardcoded column set, so the live
// table must match it exactly or the verbatim copy below would fail mid-rebuild
// (after DROP TABLE). Abort cleanly here instead, before touching anything.
$expectedCols = [
    'idir', 'id', 'role', 'name', 'email', 'status', 'phone', 'title', 'super',
    'director', 'pronouns', 'colors', 'istore', 'kepler', 'last_audited_at',
    'audit_flag', 'level1_program', 'level2_division', 'level3_branch',
    'jobcode_desc', 'preferred_name', 'first_name', 'last_name', 'guid',
    'profile_image', 'github_handle', 'github_commits', 'github_prs',
    'github_issues', 'github_last_synced', 'last_accessed_at', 'contractor_org',
    'role_level', 'flex_schedule', 'email_notification_mode', 'annual_vacation_days',
];
$missing = array_diff($expectedCols, $colNames);
$unexpected = array_diff($colNames, $expectedCols);
if ($missing || $unexpected) {
    echo "ABORT: people column set does not match the expected Phase 6 schema.\n";
    if ($missing) {
        echo "  Missing from this DB : " . implode(', ', $missing) . "\n";
    }
    if ($unexpected) {
        echo "  Unexpected in this DB: " . implode(', ', $unexpected) . "\n";
    }
    echo "  Reconcile schema.sql and the people_new DDL in this script before rebuilding.\n";
    exit(1);
}

// Capture existing triggers and explicit (non-autoindex) indexes to re-apply.
$triggerSql = $db->query(
    "SELECT sql FROM sqlite_master WHERE type='trigger' AND tbl_name='people' AND sql IS NOT NULL"
)->fetchAll(PDO::FETCH_COLUMN);
// Exclude idx_people_id: once id is the INTEGER PRIMARY KEY (rowid alias) it is
// inherently unique, so a separate unique index on it is redundant. Legacy DBs
// stepped up via migrate_people_id_surrogate.php may still carry it.
$indexSql = $db->query(
    "SELECT sql FROM sqlite_master WHERE type='index' AND tbl_name='people' AND sql IS NOT NULL AND name != 'idx_people_id'"
)->fetchAll(PDO::FETCH_COLUMN);

// Column list for the verbatim copy (preserves existing id values).
$copyCols = implode(', ', $colNames);

echo "Rebuilding people (id -> PRIMARY KEY AUTOINCREMENT, idir -> NOT NULL)...\n";

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

// Drop triggers up front so the copy into the new table does not fire audit rows.
$db->exec("DROP TRIGGER IF EXISTS audit_people_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_people_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_people_del");
$db->exec("DROP INDEX IF EXISTS idx_people_idir_nocase");
$db->exec("DROP INDEX IF EXISTS idx_people_role");
$db->exec("DROP INDEX IF EXISTS idx_people_id");

$db->exec("
    CREATE TABLE people_new (
        idir TEXT NOT NULL,
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        role TEXT,
        name TEXT,
        email TEXT,
        status TEXT CHECK(status IN ('Active', 'Inactive', 'On Hold')),
        phone TEXT,
        title TEXT,
        super TEXT,
        director TEXT,
        pronouns TEXT,
        colors TEXT,
        istore TEXT,
        kepler TEXT,
        last_audited_at TEXT,
        audit_flag TEXT,
        level1_program TEXT,
        level2_division TEXT,
        level3_branch TEXT,
        jobcode_desc TEXT,
        preferred_name TEXT,
        first_name TEXT,
        last_name TEXT,
        guid TEXT,
        profile_image TEXT,
        github_handle TEXT,
        github_commits INTEGER DEFAULT 0,
        github_prs INTEGER DEFAULT 0,
        github_issues INTEGER DEFAULT 0,
        github_last_synced TEXT,
        last_accessed_at TEXT,
        contractor_org TEXT,
        role_level INTEGER NOT NULL DEFAULT 0,
        flex_schedule TEXT,
        email_notification_mode TEXT NOT NULL DEFAULT 'instant' CHECK(email_notification_mode IN ('instant', 'daily_digest')),
        annual_vacation_days INTEGER NOT NULL DEFAULT 20
    )
");

// Guard the NOT-NULL-with-default columns in case a prod DB predates those
// constraints and holds NULLs.
$selectCols = [];
foreach ($colNames as $c) {
    $selectCols[] = match ($c) {
        'role_level' => "COALESCE(role_level, 0) AS role_level",
        'email_notification_mode' => "COALESCE(email_notification_mode, 'instant') AS email_notification_mode",
        'annual_vacation_days' => "COALESCE(annual_vacation_days, 20) AS annual_vacation_days",
        default => $c,
    };
}
$selectList = implode(', ', $selectCols);

$db->exec("INSERT INTO people_new ($copyCols) SELECT $selectList FROM people");

$db->exec("DROP TABLE people");
$db->exec("ALTER TABLE people_new RENAME TO people");

// Re-apply explicit indexes and triggers verbatim.
foreach ($indexSql as $sql) {
    $db->exec($sql);
}
foreach ($triggerSql as $sql) {
    $db->exec($sql);
}

// Seed the autoincrement high-water mark to MAX(id) so the next auto id is
// never a reused value (ALTER ... RENAME does not carry sqlite_sequence over).
$maxId = (int)$db->query("SELECT COALESCE(MAX(id), 0) FROM people")->fetchColumn();
$db->exec("DELETE FROM sqlite_sequence WHERE name IN ('people', 'people_new')");
$seqStmt = $db->prepare("INSERT INTO sqlite_sequence(name, seq) VALUES ('people', ?)");
$seqStmt->execute([$maxId]);

$db->commit();
$db->exec('PRAGMA foreign_keys = ON');

// Only orphans that point at people are relevant here. The dev/prod DBs carry
// pre-existing unrelated legacy orphans (classes/courses) handled separately by
// cleanup_fk_orphans.php, so a global check would fail spuriously.
$allFk = $db->query("PRAGMA foreign_key_check")->fetchAll(PDO::FETCH_ASSOC);
$fkErrors = array_values(array_filter($allFk, fn($e) => ($e['parent'] ?? '') === 'people'));
$total = (int)$db->query("SELECT COUNT(*) FROM people")->fetchColumn();

echo "\nMigration complete.\n";
echo "  people rows total : $total\n";
echo "  next available id : " . ($maxId + 1) . "\n";
echo "  triggers restored : " . count($triggerSql) . "\n";
echo "  indexes restored  : " . count($indexSql) . "\n";
if ($fkErrors) {
    echo "  WARNING: foreign_key_check reported " . count($fkErrors) . " people-referencing issue(s):\n";
    foreach ($fkErrors as $e) {
        echo "    " . json_encode($e) . "\n";
    }
    exit(1);
}
echo "  foreign_key_check : clean (no people-referencing orphans)\n";
