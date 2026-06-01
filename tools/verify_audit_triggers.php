<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Pre-flight: verify the canonical audit triggers are COMPATIBLE with a
 * database's actual columns before (or after) reinstalling them.
 *
 * SQLite does not resolve NEW./OLD. column references when a trigger is
 * created — only when it fires. So reinstalling triggers from a newer
 * schema.sql onto a database whose columns are behind (e.g. missing the
 * Phase E snake_case renames) succeeds silently, then breaks the first write
 * to that table with "no such column". This check catches that statically.
 *
 * For every audit_* trigger in database/schema.sql it extracts the target
 * table and every NEW./OLD. column it references, then confirms each column
 * exists in the target table. Fully read-only — it touches no data and works
 * on empty tables (unlike a runtime UPDATE smoke test).
 *
 * Run on prod after `git pull`, before `php tools/reinstall_audit_triggers.php`:
 *
 *     php tools/verify_audit_triggers.php
 *
 *   All OK  -> safe to reinstall.
 *   Any FAIL with "no such column" -> the DB is missing column migrations;
 *               apply those first or reinstalling will break writes.
 *
 * Exit: 0 = compatible or skipped, 1 = incompatible, 2 = setup error.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/audit_trigger_schema.php';

$schemaPath = __DIR__ . '/../database/schema.sql';
if (!file_exists($schemaPath)) {
    fwrite(STDERR, "Canonical schema not found at $schemaPath\n");
    exit(2);
}

$defs = loadAuditTriggerDefinitions($schemaPath);
if ($defs === []) {
    fwrite(STDERR, "No audit triggers found in $schemaPath — schema looks wrong.\n");
    exit(2);
}

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "verify:audit-triggers — SKIP: no database at $dbFile (nothing to verify).\n";
    exit(0);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Collect the columns each target table's triggers reference.
// json_object('course_name', NEW.course_name) -> only NEW.course_name is a
// column ref; the 'course_name' literal key is ignored.
$byTable = [];
foreach ($defs as $createSql) {
    if (!preg_match('/\bON\s+["`\[]?(\w+)/i', $createSql, $tm)) {
        continue;
    }
    $table = $tm[1];
    if (preg_match_all('/\b(?:NEW|OLD)\.\s*["`\[]?(\w+)/i', $createSql, $cm)) {
        foreach ($cm[1] as $col) {
            $byTable[$table][strtolower($col)] = $col;
        }
    }
}
ksort($byTable);

$failures = [];

foreach ($byTable as $table => $cols) {
    $info = $db->query('PRAGMA table_info("' . $table . '")')->fetchAll(PDO::FETCH_ASSOC);

    if ($info === []) {
        $failures[$table] = ['(table does not exist in this database)'];
        printf("FAIL  %-32s table missing\n", $table);
        continue;
    }

    $actual = [];
    foreach ($info as $row) {
        $actual[strtolower((string)$row['name'])] = true;
    }

    $missing = [];
    foreach ($cols as $lower => $original) {
        if (!isset($actual[$lower])) {
            $missing[] = $original;
        }
    }

    if ($missing !== []) {
        $failures[$table] = $missing;
        printf("FAIL  %-32s missing column(s): %s\n", $table, implode(', ', $missing));
    } else {
        printf("OK    %-32s %d column(s) checked\n", $table, count($cols));
    }
}

echo "\n";

if ($failures === []) {
    echo "verify:audit-triggers — OK: all " . count($byTable)
        . " audited tables are compatible with the canonical triggers.\n";
    exit(0);
}

fwrite(STDERR, "verify:audit-triggers — INCOMPATIBLE\n");
fwrite(STDERR, "  Database: $dbFile\n");
fwrite(STDERR, "  " . count($failures) . " table(s) would break on the next write if triggers are (re)installed:\n");
foreach ($failures as $table => $missing) {
    fwrite(STDERR, "    - $table: " . implode(', ', $missing) . "\n");
}
fwrite(STDERR, "\n  This database is missing column migrations. Apply the relevant\n");
fwrite(STDERR, "  tools/migrate_*.php scripts first, then re-run this check until clean\n");
fwrite(STDERR, "  before running tools/reinstall_audit_triggers.php.\n");
exit(1);
