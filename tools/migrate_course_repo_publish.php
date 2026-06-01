<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: course repo publishing.
 *
 * Adds repo_publish_target / repo_published_at / repo_published_ref to courses
 * and recreates the three courses audit triggers (which list columns
 * explicitly) from the canonical definitions in database/schema.sql.
 *
 * Run once:  php tools/migrate_course_repo_publish.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$columns = $db->query("PRAGMA table_info(courses)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

$newColumns = [
    'repo_publish_target' => "ALTER TABLE courses ADD COLUMN repo_publish_target TEXT CHECK(repo_publish_target IN ('private', 'public'))",
    'repo_published_at'   => "ALTER TABLE courses ADD COLUMN repo_published_at TEXT",
    'repo_published_ref'  => "ALTER TABLE courses ADD COLUMN repo_published_ref TEXT",
];
foreach ($newColumns as $name => $sql) {
    if (!in_array($name, $columnNames, true)) {
        echo "Adding $name column to courses...\n";
        $db->exec($sql);
    } else {
        echo "$name already exists on courses.\n";
    }
}

// Recreate the three courses audit triggers from the canonical schema, so the
// new columns are captured. Extract the CREATE TRIGGER statements verbatim.
echo "Recreating courses audit triggers from schema.sql...\n";
$schema = file_get_contents(__DIR__ . '/../database/schema.sql');
if ($schema === false) {
    echo "Could not read database/schema.sql\n";
    exit(1);
}

foreach (['ins', 'upd', 'del'] as $kind) {
    $trigger = "audit_courses_$kind";
    if (!preg_match('/CREATE TRIGGER ' . $trigger . '\b.*?\nEND;/s', $schema, $m)) {
        echo "Could not locate $trigger in schema.sql\n";
        exit(1);
    }
    $db->exec("DROP TRIGGER IF EXISTS $trigger");
    $db->exec($m[0]);
    echo "  recreated $trigger\n";
}

echo "\nMigration complete.\n";
