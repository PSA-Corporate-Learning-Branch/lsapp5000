<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Load vacation seed data (from a prior spreadsheet import) into the database.
 * This is the persistence path: re-run after a DB reset to restore imported leave data.
 *
 * Usage:  php tools/import_vacation_seed.php
 */

require_once __DIR__ . '/../includes/config.php';

$seedFile = __DIR__ . '/../import-data/vacation_seed.sql';
if (!file_exists($seedFile)) {
    echo "No vacation seed file found at $seedFile — skipping.\n";
    exit(0);
}

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->sqliteCreateFunction('audit_actor', fn () => 'import', 0);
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

echo "Loading vacation seed data...\n";

$sql = file_get_contents($seedFile);
$db->exec($sql);

$count = $db->query("SELECT COUNT(*) FROM leave_entries WHERE source = 'import'")->fetchColumn();
echo "Loaded $count imported leave entries.\n";
