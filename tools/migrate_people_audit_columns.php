<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Add audit tracking columns to the people table.
 *
 * Run once:  php tools/migrate_people_audit_columns.php
 *
 * Adds:
 *   last_audited_at  — timestamp of last demographic API check
 *   audit_flag       — null when clean, or a reason string when flagged
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register custom SQLite functions required by audit triggers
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

// Check if columns already exist
$columns = $db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('last_audited_at', $columnNames)) {
    echo "Adding last_audited_at column to people...\n";
    $db->exec("ALTER TABLE people ADD COLUMN last_audited_at TEXT");
} else {
    echo "last_audited_at column already exists.\n";
}

if (!in_array('audit_flag', $columnNames)) {
    echo "Adding audit_flag column to people...\n";
    $db->exec("ALTER TABLE people ADD COLUMN audit_flag TEXT");
} else {
    echo "audit_flag column already exists.\n";
}

echo "\nMigration complete.\n";
