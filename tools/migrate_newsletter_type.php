<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Add type column to newsletters table.
 *
 * Run once:  php tools/migrate_newsletter_type.php
 *
 * Types:
 *   'newsletter' — recurring, CHEFs sync, multiple campaigns
 *   'one-off'    — single send, CSV import, one campaign
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/newsletter_db.php';

$nlDb = getNewsletterDb();

$columns = $nlDb->query("PRAGMA table_info(newsletters)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('type', $columnNames)) {
    echo "Adding type column to newsletters...\n";
    $nlDb->exec("ALTER TABLE newsletters ADD COLUMN type TEXT DEFAULT 'newsletter'");
} else {
    echo "type column already exists.\n";
}

echo "Migration complete.\n";
