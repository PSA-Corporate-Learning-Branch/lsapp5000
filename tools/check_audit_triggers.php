<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * CI guard: verify the live database's audit_* triggers match the canonical
 * set declared in database/schema.sql.
 *
 * Table-rebuild migrations and CSV re-imports drop audit triggers and do not
 * always reinstall the full set, which silently disables audit logging for the
 * affected tables. This check fails the build when the installed triggers drift
 * from the schema so the gap can't go unnoticed again. Missing triggers are
 * restored with `php tools/reinstall_audit_triggers.php`; unexpected triggers
 * (in the DB but not schema.sql) are NOT removed by that tool — they must be
 * added to schema.sql or dropped (see the per-case guidance printed below).
 *
 * When no database file exists (e.g. a clean CI runner with no dev DB), the
 * check skips with a notice and exits 0 — there is nothing to drift from.
 *
 * Run:  php tools/check_audit_triggers.php
 * Exit: 0 = match or skipped, 1 = drift detected, 2 = setup error.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/audit_trigger_schema.php';

$schemaPath = __DIR__ . '/../database/schema.sql';
if (!file_exists($schemaPath)) {
    fwrite(STDERR, "Canonical schema not found at $schemaPath\n");
    exit(2);
}

$expected = array_keys(loadAuditTriggerDefinitions($schemaPath));
sort($expected);
if ($expected === []) {
    fwrite(STDERR, "No audit triggers found in $schemaPath — schema looks wrong.\n");
    exit(2);
}

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "check:audit-triggers — SKIP: no database at $dbFile (nothing to verify).\n";
    exit(0);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$installed = installedAuditTriggerNames($db);

$missing = array_values(array_diff($expected, $installed));
$unexpected = array_values(array_diff($installed, $expected));

if ($missing === [] && $unexpected === []) {
    echo "check:audit-triggers — OK: all " . count($expected) . " audit triggers match the schema.\n";
    exit(0);
}

fwrite(STDERR, "check:audit-triggers — DRIFT DETECTED\n");
fwrite(STDERR, "  Database: $dbFile\n");
fwrite(STDERR, "  Expected (schema.sql): " . count($expected) . "\n");
fwrite(STDERR, "  Installed:             " . count($installed) . "\n");

if ($missing !== []) {
    fwrite(STDERR, "\n  Missing " . count($missing) . " trigger(s) — audit logging is OFF for these:\n");
    foreach ($missing as $name) {
        fwrite(STDERR, "    - $name\n");
    }
}

if ($unexpected !== []) {
    fwrite(STDERR, "\n  Unexpected " . count($unexpected) . " trigger(s) not in schema.sql:\n");
    foreach ($unexpected as $name) {
        fwrite(STDERR, "    + $name\n");
    }
}

if ($missing !== []) {
    fwrite(STDERR, "\n  Fix (restore missing): php tools/reinstall_audit_triggers.php\n");
}

if ($unexpected !== []) {
    fwrite(STDERR, "\n  The unexpected triggers exist in the DB but not in schema.sql.\n");
    fwrite(STDERR, "  reinstall_audit_triggers.php will NOT remove them — it only (re)creates\n");
    fwrite(STDERR, "  schema-declared triggers. Either add them to database/schema.sql +\n");
    fwrite(STDERR, "  tests/setup.sql (with a migration) if the table should be audited, or drop them:\n");
    foreach ($unexpected as $name) {
        fwrite(STDERR, "    DROP TRIGGER IF EXISTS $name;\n");
    }
}

exit(1);
