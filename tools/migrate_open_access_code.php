<?php

/**
 * Migration: Seed open access code into app_settings
 *
 * Imports the access code and history from legacy-data/open-access-code.json
 * into the app_settings table. Safe to run multiple times — skips if a code
 * already exists.
 *
 * Usage:
 *   php tools/migrate_open_access_code.php
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/app_settings.php';

echo "=== Open Access Code Migration ===\n\n";

// Check if already migrated
$existing = getAppSetting('open_access_code');
if ($existing !== null) {
    echo "Access code already exists in app_settings (code: {$existing}). Skipping.\n";
    exit(0);
}

// Load legacy JSON
$jsonPath = PROJECT_ROOT . 'legacy-data' . DIRECTORY_SEPARATOR . 'open-access-code.json';
if (!file_exists($jsonPath)) {
    echo "Legacy JSON not found at: {$jsonPath}\n";
    echo "Creating a fresh access code instead.\n\n";

    $code = substr(str_shuffle('abcdefghjkmnpqrstuvwxyz23456789'), 0, 10);
    setAppSetting('open_access_code', $code);
    setAppSetting('open_access_code_created', date('Y-m-d H:i:s'));
    setAppSetting('open_access_code_created_by', 'migration');
    setAppSetting('open_access_code_history', json_encode([]));

    echo "Generated new code: {$code}\n";
    echo "Done.\n";
    exit(0);
}

$data = json_decode(file_get_contents($jsonPath), true);
if (!$data || !isset($data[0]['code'])) {
    echo "ERROR: Could not parse legacy JSON or missing code field.\n";
    exit(1);
}

// Import current code
$code = $data[0]['code'];
$created = $data[0]['created'] ?? date('Y-m-d H:i:s');
$createdBy = $data[0]['createdby'] ?? 'unknown';

setAppSetting('open_access_code', $code);
setAppSetting('open_access_code_created', $created);
setAppSetting('open_access_code_created_by', $createdBy);

echo "Imported current code: {$code}\n";
echo "  Created: {$created} by {$createdBy}\n";

// Import history
$history = $data[1]['history'] ?? [];
setAppSetting('open_access_code_history', json_encode($history));
echo "Imported " . count($history) . " history entries.\n";

echo "\nDone.\n";
