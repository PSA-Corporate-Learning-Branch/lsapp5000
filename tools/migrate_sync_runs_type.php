<?php

/**
 * Migration: Add sync_type and enrolment columns to sync_runs.
 *
 * Adds sync_type (course/enrolment) discriminator and classes_parsed/classes_updated
 * columns so the enrolment sync can record its runs alongside course sync runs.
 *
 * Usage: php tools/migrate_sync_runs_type.php
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Error: Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "=== sync_runs: add sync_type and enrolment columns ===\n\n";

$columns = $db->query("PRAGMA table_info(sync_runs)")->fetchAll(PDO::FETCH_COLUMN, 1);

$added = 0;

if (!in_array('sync_type', $columns, true)) {
    $db->exec("ALTER TABLE sync_runs ADD COLUMN sync_type TEXT NOT NULL DEFAULT 'course' CHECK(sync_type IN ('course', 'enrolment'))");
    echo "Added sync_type column.\n";
    $added++;
} else {
    echo "sync_type column already exists.\n";
}

if (!in_array('classes_parsed', $columns, true)) {
    $db->exec("ALTER TABLE sync_runs ADD COLUMN classes_parsed INTEGER DEFAULT 0");
    echo "Added classes_parsed column.\n";
    $added++;
} else {
    echo "classes_parsed column already exists.\n";
}

if (!in_array('classes_updated', $columns, true)) {
    $db->exec("ALTER TABLE sync_runs ADD COLUMN classes_updated INTEGER DEFAULT 0");
    echo "Added classes_updated column.\n";
    $added++;
} else {
    echo "classes_updated column already exists.\n";
}

echo "\nDone. $added column(s) added.\n";
