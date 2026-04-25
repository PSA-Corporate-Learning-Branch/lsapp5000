<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Phase 1 documentation mini-CMS write infrastructure.
 *
 * Run once:  php tools/migrate_documentation_writes.php
 *
 * Creates the rate-limit table and seeds the three app_settings keys that
 * gate the documentation write service. Idempotent — safe to re-run.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/app_settings.php';

global $db;

$db->exec("
    CREATE TABLE IF NOT EXISTS documentation_write_limits (
        idir TEXT NOT NULL,
        bucket_hour TEXT NOT NULL,
        write_count INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (idir, bucket_hour)
    )
");

$defaults = [
    'documentation_write_mode' => 'disabled',
    'documentation_write_repo' => 'lsapp5000',
    'documentation_write_rate_limit_per_hour' => '30',
];

foreach ($defaults as $key => $value) {
    if (getAppSetting($key) === null) {
        setAppSetting($key, $value);
        echo "  seeded $key = $value\n";
    } else {
        echo "  $key already set; left untouched\n";
    }
}

echo "OK: documentation write tables and settings ensured.\n";
