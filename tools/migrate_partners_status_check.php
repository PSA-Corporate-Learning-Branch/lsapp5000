<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: widen partners.status to the domain the application actually uses.
 *
 * The CHECK read `status IN ('active', 'inactive')` while the app writes four
 * states. That broke partner intake outright — learninghub/partners/new-partner-form.php
 * inserts 'requested' and got:
 *
 *   SQLSTATE[23000]: CHECK constraint failed: status IN ('active', 'inactive')
 *
 * so the public form showed "An error occurred while submitting your request"
 * for every submission. partners/index.php:53 writes 'rejected' and failed the
 * same way, as did an admin picking either from the edit form's own dropdown.
 *
 * The lifecycle, read from the code that writes it:
 *
 *   requested   learninghub/partners/new-partner-form.php:60   (public intake)
 *   active      partners/index.php:31                          (approve)
 *   rejected    partners/index.php:53                          (reject)
 *   inactive    partners/index.php:786-789                     (admin edit; retire)
 *
 * Why it was wrong is worth recording. The original CHECK
 * (tools/migrate_check_constraints.php) enumerated the domain from the DATA
 * that happened to exist — 26 active, 6 inactive, no partner mid-request that
 * day — rather than from the code. A CHECK derived from a snapshot of rows
 * encodes a coincidence, not a rule, and then silently forbids the states the
 * snapshot missed. It is the mirror image of having no constraint at all: the
 * database confidently enforces the wrong thing.
 *
 * SQLite has no ALTER CONSTRAINT, so this is the 12-step rebuild. The new table
 * is DERIVED from the live CREATE TABLE rather than retyped, and triggers and
 * indexes are captured from sqlite_master and replayed verbatim — the audit
 * triggers carry explicit json_object() column lists and retyping those is how
 * audit gaps appear. partners.id is a plain INTEGER PRIMARY KEY (no
 * AUTOINCREMENT, no sqlite_sequence row), so there is no counter to preserve.
 *
 * Idempotent. Refuses if any row holds a status outside the new domain.
 *
 * Run once:  php tools/migrate_partners_status_check.php
 */

require_once __DIR__ . '/../includes/config.php';

const PARTNER_STATUS_DDL = "status TEXT DEFAULT 'active' CHECK(status IN ('requested', 'active', 'inactive', 'rejected'))";
const PARTNER_STATUSES = ['requested', 'active', 'inactive', 'rejected'];

$options = getopt('', ['db:']);
$dbFile = $options['db'] ?? DATABASE_PATH;

if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$existingSql = $db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='partners'")->fetchColumn();
if ($existingSql === false) {
    fwrite(STDERR, "partners table not found\n");
    exit(1);
}

if (str_contains((string)$existingSql, "'requested'")) {
    echo "partners.status already admits 'requested'; nothing to do.\n";
    exit(0);
}

// Refuse rather than silently drop rows the new constraint would reject.
$quoted = implode(', ', array_map(fn ($s) => "'$s'", PARTNER_STATUSES));
$invalid = $db->query("SELECT COUNT(*) FROM partners WHERE status IS NOT NULL AND status NOT IN ($quoted)")->fetchColumn();
if ($invalid > 0) {
    fwrite(STDERR, "Refusing to rebuild: $invalid partner(s) hold a status outside ($quoted).\n");
    fwrite(STDERR, "Inspect with: SELECT DISTINCT status FROM partners;\n");
    exit(1);
}

// Derive the new table from the live definition — never retype ~7 columns.
//
// Rewrite only the CHECK clause, not the whole column definition. A pattern
// that tries to swallow the column stops at the first comma or paren, and the
// clause contains both — CHECK(status IN ('active', 'inactive')) — so it
// truncates mid-list and emits a table definition that will not parse.
$newTableSql = preg_replace(
    '/CHECK\s*\(\s*status\s+IN\s*\([^)]*\)\s*\)/i',
    "CHECK(status IN ('requested', 'active', 'inactive', 'rejected'))",
    (string)$existingSql,
    1,
    $statusReplacements
);
if ($statusReplacements !== 1 || $newTableSql === null) {
    fwrite(STDERR, "Could not locate a status CHECK clause to rewrite. Aborting.\n");
    fwrite(STDERR, "Live definition was:\n$existingSql\n");
    exit(1);
}

// Prove the rewrite produced valid SQL before touching the real table — a
// syntax error discovered mid-rebuild is a worse place to find out.
try {
    $probe = new PDO('sqlite::memory:');
    $probe->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $probe->exec(preg_replace('/^CREATE\s+TABLE\s+("?)partners\1/i', 'CREATE TABLE probe', $newTableSql, 1));
} catch (\Throwable $e) {
    fwrite(STDERR, "The rewritten table definition does not parse. Aborting.\n");
    fwrite(STDERR, "  " . $e->getMessage() . "\n\n$newTableSql\n");
    exit(1);
}

$newTableSql = preg_replace(
    '/^CREATE\s+TABLE\s+("?)partners\1\s*\(/i',
    'CREATE TABLE partners_new (',
    $newTableSql,
    1,
    $nameReplacements
);
if ($nameReplacements !== 1 || $newTableSql === null) {
    fwrite(STDERR, "Could not rewrite the table name. Aborting.\n");
    exit(1);
}

$dependents = $db->query("
    SELECT sql FROM sqlite_master
    WHERE tbl_name = 'partners' AND type IN ('index', 'trigger') AND sql IS NOT NULL
    ORDER BY CASE type WHEN 'index' THEN 0 ELSE 1 END, name
")->fetchAll(PDO::FETCH_COLUMN);

/**
 * PRAGMA foreign_keys = ON only guards new writes — it never validates rows
 * already on disk, so real databases here carry legacy violations. Demanding a
 * globally clean result would refuse to run on any of them; the only question
 * this migration may ask is whether IT broke something.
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

echo "Widening partners.status to ('requested', 'active', 'inactive', 'rejected')\n";
echo "  Preserving " . count($dependents) . " index(es)/trigger(s).\n";
echo "  Baselining referential integrity...\n";
$before = $violationSet($db);
if ($before !== []) {
    echo "  Note: " . count($before) . " pre-existing FK violation(s), unrelated to this migration.\n";
}

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

try {
    $db->exec($newTableSql);
    $db->exec("INSERT INTO partners_new SELECT * FROM partners");
    $copied = (int)$db->query("SELECT COUNT(*) FROM partners_new")->fetchColumn();
    echo "  Copied $copied rows.\n";

    $db->exec("DROP TABLE partners");
    $db->exec("ALTER TABLE partners_new RENAME TO partners");

    foreach ($dependents as $sql) {
        $db->exec($sql);
    }
    echo "  Replayed " . count($dependents) . " dependent object(s).\n";

    echo "  Verifying referential integrity...\n";
    $introduced = array_diff_key($violationSet($db), $before);
    if ($introduced !== []) {
        fwrite(STDERR, "Rebuild introduced " . count($introduced) . " new FK violation(s):\n");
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
    echo "  No new FK violations. Done — partner requests will submit again.\n";
} catch (\Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    $db->exec('PRAGMA foreign_keys = ON');
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
