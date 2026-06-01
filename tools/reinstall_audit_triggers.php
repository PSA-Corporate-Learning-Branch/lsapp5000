<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Reinstall the full set of audit_* triggers from the canonical schema.
 *
 * Table-rebuild migrations and CSV re-imports must DROP audit triggers before
 * recreating a table (SQLite cannot ALTER in place). The canonical full set in
 * database/schema.sql is only ever applied to a brand-new database via
 * setup.sh — it is NOT re-applied to an existing live database. The result is
 * drift: triggers get dropped during a rebuild and are never reinstalled, so
 * audit logging silently stops for those tables.
 *
 * This script reads every `CREATE TRIGGER audit_*` block straight from
 * database/schema.sql and (re)installs it, so the parsed definitions always
 * match the current snake_case schema. Safe to re-run — each trigger is dropped
 * and recreated idempotently inside a single transaction.
 *
 * Run:  php tools/reinstall_audit_triggers.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/audit_trigger_schema.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$schemaPath = __DIR__ . '/../database/schema.sql';
if (!file_exists($schemaPath)) {
    fwrite(STDERR, "Canonical schema not found at $schemaPath\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register the custom SQLite functions the triggers reference. CREATE TRIGGER
// does not resolve these at creation time, but registering keeps this tool
// consistent with the rest of the codebase and safe if a trigger ever fires.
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

$expected = loadAuditTriggerDefinitions($schemaPath);
if ($expected === []) {
    fwrite(STDERR, "No audit triggers found in $schemaPath — aborting.\n");
    exit(1);
}

$before = installedAuditTriggerNames($db);
echo "Database: $dbFile\n";
echo "Canonical audit triggers in schema: " . count($expected) . "\n";
echo "Installed before:                   " . count($before) . "\n\n";

$db->beginTransaction();
try {
    foreach ($expected as $name => $createSql) {
        $db->exec("DROP TRIGGER IF EXISTS \"$name\"");
        $db->exec($createSql);
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Reinstall failed (rolled back): " . $e->getMessage() . "\n");
    exit(1);
}

$after = installedAuditTriggerNames($db);

$restored = array_values(array_diff($after, $before));
sort($restored);

echo "Installed after:                    " . count($after) . "\n";
echo "Newly restored:                     " . count($restored) . "\n";
if ($restored !== []) {
    foreach ($restored as $name) {
        echo "  + $name\n";
    }
}

$missing = array_values(array_diff(array_keys($expected), $after));
if ($missing !== []) {
    fwrite(STDERR, "\nWARNING: " . count($missing) . " expected triggers still missing:\n");
    foreach ($missing as $name) {
        fwrite(STDERR, "  - $name\n");
    }
    exit(1);
}

echo "\nDone. All " . count($expected) . " audit triggers match the canonical schema.\n";
