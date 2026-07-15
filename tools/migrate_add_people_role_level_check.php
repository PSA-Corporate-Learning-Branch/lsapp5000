<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: constrain people.role_level to the three defined tiers.
 *
 * role_level decides whether you are a user (0), an admin (1) or a super user
 * (2), and the database did not constrain it at all — `UPDATE people SET
 * role_level = 999` inserted cleanly. people.status, declared a few lines away
 * and mattering considerably less, has been CHECKed all along.
 *
 * Also normalises NOT NULL. Two shapes exist in the wild:
 *   - fresh install from database/schema.sql -> `role_level INTEGER DEFAULT 0`
 *   - upgraded via migrate_role_level.php    -> `role_level INTEGER NOT NULL DEFAULT 0`
 * Both converge here. (tests/setup.sql already said NOT NULL, so the tests were
 * running against a stricter constraint than a fresh install produced.)
 *
 * SQLite has no ADD CONSTRAINT, so this is the 12-step table rebuild, following
 * tools/migrate_add_courses_status_check.php. Two deliberate differences:
 *
 *   1. The new table is DERIVED from the live CREATE TABLE statement rather
 *      than retyped. people has ~37 columns; hand-copying them into a
 *      migration risks silently dropping one, which is the exact failure mode
 *      this migration exists to prevent.
 *   2. Triggers and indexes are captured from sqlite_master and replayed
 *      verbatim. The audit triggers carry ~30-column json_object() lists;
 *      retyping those is how audit gaps get introduced (see CLAUDE.md).
 *
 * people.id is INTEGER PRIMARY KEY AUTOINCREMENT, so sqlite_sequence is
 * captured and restored — a naive rebuild resets the counter to max(id), and if
 * the highest-numbered person was ever deleted their id gets handed out again,
 * which is precisely what AUTOINCREMENT exists to prevent.
 *
 * Idempotent. Refuses rather than truncates if any row is out of range.
 *
 * Run once:  php tools/migrate_add_people_role_level_check.php
 */

require_once __DIR__ . '/../includes/config.php';

const ROLE_LEVEL_DDL = 'role_level INTEGER NOT NULL DEFAULT 0 CHECK(role_level IN (0, 1, 2))';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$existingSql = $db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='people'")->fetchColumn();
if ($existingSql === false) {
    fwrite(STDERR, "people table not found\n");
    exit(1);
}

if (preg_match('/role_level[^,\n]*CHECK/i', (string)$existingSql)) {
    echo "CHECK constraint already present on people.role_level; nothing to do.\n";
    exit(0);
}

// Refuse rather than silently drop rows the new constraint would reject.
$invalid = $db->query(
    "SELECT COUNT(*) FROM people WHERE role_level IS NULL OR role_level NOT IN (0, 1, 2)"
)->fetchColumn();
if ($invalid > 0) {
    fwrite(STDERR, "Refusing to rebuild: $invalid row(s) have a role_level outside (0, 1, 2) or NULL.\n");
    fwrite(STDERR, "Inspect with: SELECT idir, role_level FROM people WHERE role_level IS NULL OR role_level NOT IN (0,1,2);\n");
    fwrite(STDERR, "Decide what each should be (0=user, 1=admin, 2=super), fix them, then re-run.\n");
    exit(1);
}

// Derive the new table from the live definition — never retype the columns.
$newTableSql = preg_replace(
    '/\brole_level\s+INTEGER[^,\n)]*/i',
    ROLE_LEVEL_DDL,
    (string)$existingSql,
    1,
    $roleLevelReplacements
);
if ($roleLevelReplacements !== 1 || $newTableSql === null) {
    fwrite(STDERR, "Could not locate a role_level column definition to rewrite. Aborting.\n");
    fwrite(STDERR, "Live definition was:\n$existingSql\n");
    exit(1);
}

$newTableSql = preg_replace(
    '/^CREATE\s+TABLE\s+("?)people\1\s*\(/i',
    'CREATE TABLE people_new (',
    $newTableSql,
    1,
    $tableNameReplacements
);
if ($tableNameReplacements !== 1 || $newTableSql === null) {
    fwrite(STDERR, "Could not rewrite the table name. Aborting.\n");
    exit(1);
}

// Capture dependents verbatim. DROP TABLE takes its indexes and triggers with
// it, so these are replayed after the swap.
$dependents = $db->query("
    SELECT type, name, sql FROM sqlite_master
    WHERE tbl_name = 'people' AND type IN ('index', 'trigger') AND sql IS NOT NULL
    ORDER BY CASE type WHEN 'index' THEN 0 ELSE 1 END, name
")->fetchAll(PDO::FETCH_ASSOC);

$sequence = $db->query("SELECT seq FROM sqlite_sequence WHERE name = 'people'")->fetchColumn();

/**
 * Every current referential-integrity violation, as a comparable set.
 *
 * PRAGMA foreign_keys = ON only guards new writes — it never retroactively
 * validates rows already on disk. Databases that were imported or migrated
 * with FKs off therefore carry violations that no runtime check will surface,
 * so this migration cannot demand a globally clean result. The only question
 * it may reasonably ask is whether IT broke something.
 *
 * @return array<string, true>
 */
$violationSet = static function (PDO $db): array {
    $set = [];
    foreach ($db->query("PRAGMA foreign_key_check")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $set[json_encode($row)] = true;
    }
    return $set;
};

echo "Rebuilding people with " . ROLE_LEVEL_DDL . "\n";
echo "  Preserving " . count($dependents) . " index(es)/trigger(s)"
    . ($sequence !== false ? ", AUTOINCREMENT sequence $sequence" : '') . ".\n";

echo "  Baselining referential integrity...\n";
$violationsBefore = $violationSet($db);
if ($violationsBefore !== []) {
    echo "  Note: " . count($violationsBefore) . " pre-existing FK violation(s) in this database,"
        . " unrelated to this migration. They are recorded so any NEW ones stand out.\n";
}

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

try {
    $db->exec($newTableSql);

    // Column order is identical by construction — the DDL was derived, not retyped.
    $db->exec("INSERT INTO people_new SELECT * FROM people");
    $copied = (int)$db->query("SELECT COUNT(*) FROM people_new")->fetchColumn();
    echo "  Copied $copied rows.\n";

    $db->exec("DROP TABLE people");
    $db->exec("ALTER TABLE people_new RENAME TO people");

    foreach ($dependents as $dep) {
        $db->exec($dep['sql']);
    }
    echo "  Replayed " . count($dependents) . " dependent object(s).\n";

    // The rename carries sqlite_sequence over, but reset to max(id) of the
    // copied rows. Restore it so a deleted person's id is not reissued.
    if ($sequence !== false) {
        $updated = $db->prepare("UPDATE sqlite_sequence SET seq = ? WHERE name = 'people'");
        $updated->execute([$sequence]);
        if ($updated->rowCount() === 0) {
            $db->prepare("INSERT INTO sqlite_sequence (name, seq) VALUES ('people', ?)")->execute([$sequence]);
        }
        echo "  Restored AUTOINCREMENT sequence to $sequence.\n";
    }

    // Check BEFORE committing: a violation found after the swap is committed is
    // a report, not a safeguard.
    echo "  Verifying referential integrity...\n";
    $introduced = array_diff_key($violationSet($db), $violationsBefore);
    if ($introduced !== []) {
        fwrite(STDERR, "Rebuild introduced " . count($introduced) . " new foreign key violation(s):\n");
        foreach (array_slice(array_keys($introduced), 0, 20) as $row) {
            fwrite(STDERR, "  $row\n");
        }
        fwrite(STDERR, "Rolling back — the database is unchanged.\n");
        $db->rollBack();
        $db->exec('PRAGMA foreign_keys = ON');
        exit(1);
    }

    $db->commit();
    $db->exec('PRAGMA foreign_keys = ON');
    echo "  No new FK violations. Done.\n";
} catch (\Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $db->exec('PRAGMA foreign_keys = ON');
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
