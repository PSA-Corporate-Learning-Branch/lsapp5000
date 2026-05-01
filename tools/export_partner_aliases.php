<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Export partner_aliases rows to a JSON seed file.
 * Captures partner_name alongside partner_id so the import can re-resolve
 * the FK if partner IDs ever drift.
 *
 * Usage:
 *   php tools/export_partner_aliases.php
 *   php tools/export_partner_aliases.php --db=storage/archive/course_management.db
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
foreach ($argv as $arg) {
    if (strpos($arg, '--db=') === 0) {
        $dbFile = substr($arg, 5);
    }
}

if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$rows = $db->query("
    SELECT pa.alias, pa.partner_id, p.name AS partner_name,
           pa.source, pa.notes, pa.created_at
      FROM partner_aliases pa
      LEFT JOIN partners p ON p.id = pa.partner_id
     ORDER BY pa.alias
")->fetchAll(PDO::FETCH_ASSOC);

$payload = [
    'exported_at' => date('c'),
    'source_db' => $dbFile,
    'aliases' => $rows,
];

$outFile = __DIR__ . '/../import-data/partner_aliases_seed.json';
file_put_contents($outFile, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

printf("Exported %d aliases from %s to %s\n", count($rows), $dbFile, $outFile);
