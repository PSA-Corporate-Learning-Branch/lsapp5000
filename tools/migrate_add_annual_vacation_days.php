<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add annual_vacation_days column to people table.
 *
 * Run once:  php tools/migrate_add_annual_vacation_days.php
 *
 * Adds:
 *   annual_vacation_days — yearly vacation entitlement in working days
 *                          (default 20 = 4 weeks). Drives the vacation
 *                          progress dashboard.
 *
 * Also reinstalls the people audit triggers so the new column is captured.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/audit_trigger_schema.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register the audit functions the triggers reference.
$db->sqliteCreateFunction('audit_actor', fn () => 'cli:migrate_add_annual_vacation_days', 0);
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

if (!in_array('annual_vacation_days', $columnNames, true)) {
    echo "Adding annual_vacation_days column (default 20)...\n";
    $db->exec("ALTER TABLE people ADD COLUMN annual_vacation_days INTEGER NOT NULL DEFAULT 20");
    echo "Column added.\n";
} else {
    echo "annual_vacation_days column already exists.\n";
}

// Reinstall the people audit triggers so the new column is captured.
$schemaPath = __DIR__ . '/../database/schema.sql';
$expected = loadAuditTriggerDefinitions($schemaPath);
$db->beginTransaction();
try {
    foreach (['audit_people_ins', 'audit_people_upd', 'audit_people_del'] as $name) {
        if (!isset($expected[$name])) {
            throw new RuntimeException("Trigger $name not found in schema.sql");
        }
        $db->exec("DROP TRIGGER IF EXISTS \"$name\"");
        $db->exec($expected[$name]);
        echo "Reinstalled trigger $name\n";
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Trigger reinstall failed (rolled back): " . $e->getMessage() . "\n");
    exit(1);
}

echo "\nMigration complete.\n";
