<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add missing columns discovered during CSV import audit.
 *
 * Run once:  php tools/migrate_class_completion.php
 *
 * Adds:
 *   classes.Attendance  — post-completion attendance tracking
 *   classes.Survey      — post-completion survey tracking
 *   courses.CHEFSFormID — CHEFS form identifier from legacy data
 *   courses.modifiedby  — legacy modification user tracking
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Classes columns
$classColumns = array_column($db->query("PRAGMA table_info(classes)")->fetchAll(PDO::FETCH_ASSOC), 'name');

foreach (['Attendance', 'Survey'] as $col) {
    if (!in_array($col, $classColumns)) {
        echo "Adding classes.$col...\n";
        $db->exec("ALTER TABLE classes ADD COLUMN $col TEXT");
    } else {
        echo "classes.$col already exists.\n";
    }
}

// Courses columns
$courseColumns = array_column($db->query("PRAGMA table_info(courses)")->fetchAll(PDO::FETCH_ASSOC), 'name');

foreach (['CHEFSFormID', 'modifiedby'] as $col) {
    if (!in_array($col, $courseColumns)) {
        echo "Adding courses.$col...\n";
        $db->exec("ALTER TABLE courses ADD COLUMN $col TEXT");
    } else {
        echo "courses.$col already exists.\n";
    }
}

echo "\nMigration complete.\n";
