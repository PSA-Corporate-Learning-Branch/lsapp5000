<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Add first_name and last_name columns to people table.
 *
 * Run once:  php tools/migrate_people_names.php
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

foreach (['first_name', 'last_name'] as $col) {
    if (!in_array($col, $columnNames)) {
        echo "Adding $col column to people...\n";
        $db->exec("ALTER TABLE people ADD COLUMN $col TEXT");
    } else {
        echo "$col already exists.\n";
    }
}

// Backfill from existing Name field ("First Last" format)
echo "Backfilling first_name/last_name from Name...\n";
$people = $db->query("SELECT IDIR, Name FROM people WHERE first_name IS NULL AND Name IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
$stmt = $db->prepare("UPDATE people SET first_name = :first, last_name = :last WHERE IDIR = :idir");
foreach ($people as $p) {
    $parts = explode(' ', $p['Name'], 2);
    $stmt->execute([
        ':idir' => $p['IDIR'],
        ':first' => trim($parts[0]),
        ':last' => trim($parts[1] ?? ''),
    ]);
}
echo "  Backfilled " . count($people) . " records.\n";

echo "\nMigration complete.\n";
