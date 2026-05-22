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

// Issue #78 phase 4 dropped leave_entries.person_idir and leave_entries.created_by.
// Older seed files (generated before the rename) use those column names — translate
// each legacy INSERT to the current INSERT...SELECT form that resolves person_id
// from people.IDIR and stores created_by_id = NULL for the SYSTEM source.
if (strpos($sql, 'person_idir') !== false) {
    $sql = preg_replace_callback(
        '/INSERT INTO leave_entries \(person_idir, leave_type_id, start_date, end_date, start_portion, end_portion, notes, source, created_by\) VALUES \(\'([^\']+)\', (\d+), \'([^\']+)\', \'([^\']+)\', \'([^\']+)\', \'([^\']+)\', \'((?:[^\']|\'\')*)\', \'([^\']+)\', \'[^\']+\'\);/',
        function (array $m): string {
            return sprintf(
                "INSERT INTO leave_entries (person_id, leave_type_id, start_date, end_date, start_portion, end_portion, notes, source, created_by_id) SELECT id, %d, '%s', '%s', '%s', '%s', '%s', '%s', NULL FROM _people WHERE idir = '%s' COLLATE NOCASE;",
                (int)$m[2],
                $m[3],
                $m[4],
                $m[5],
                $m[6],
                $m[7],
                $m[8],
                $m[1]
            );
        },
        $sql
    );
}

$db->exec($sql);

$count = $db->query("SELECT COUNT(*) FROM leave_entries WHERE source = 'import'")->fetchColumn();
echo "Loaded $count imported leave entries.\n";
