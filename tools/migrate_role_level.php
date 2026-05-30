<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add role_level column to people table for RBAC.
 *
 * Run once:  php tools/migrate_role_level.php
 *
 * Adds:
 *   role_level — 0 (user), 1 (admin), 2 (super)
 *
 * Backfills from the existing Super column.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register audit functions
$db->sqliteCreateFunction('audit_actor', fn () => 'cli:migrate_role_level', 0);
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

if (!in_array('role_level', $columnNames)) {
    echo "Adding role_level column...\n";
    $db->exec("ALTER TABLE people ADD COLUMN role_level INTEGER NOT NULL DEFAULT 0");

    // Backfill from Super column — admins by default; only the designated superadmins get level 2
    $superIdirs = ['ahaggett', 'bnovak', 'clan'];
    $superList = "'" . implode("', '", $superIdirs) . "'";
    $result = $db->exec("UPDATE people SET role_level = 1 WHERE Super IN ('1', 'Yes')");
    echo "Backfilled $result users to role_level = 1 (admin).\n";
    $db->exec("UPDATE people SET role_level = 2 WHERE IDIR IN ($superList)");
    echo "Set " . implode(', ', $superIdirs) . " to role_level = 2 (super).\n";
} else {
    echo "role_level column already exists.\n";
}

// Show summary
$counts = $db->query("SELECT role_level, COUNT(*) as cnt FROM people GROUP BY role_level ORDER BY role_level")->fetchAll(PDO::FETCH_ASSOC);
echo "\nRole distribution:\n";
foreach ($counts as $row) {
    $label = match ((int)$row['role_level']) {
        0 => 'User',
        1 => 'Admin',
        2 => 'Super',
        default => 'Unknown',
    };
    echo "  Level {$row['role_level']} ($label): {$row['cnt']}\n";
}

echo "\nMigration complete.\n";
