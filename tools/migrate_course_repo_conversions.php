<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create the course_repo_conversion_jobs queue table and register
 * the 'course_repo_conversion' scheduled task.
 *
 * Run once:  php tools/migrate_course_repo_conversions.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "Creating course_repo_conversion_jobs table...\n";
$db->exec("
    CREATE TABLE IF NOT EXISTS course_repo_conversion_jobs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        course_id TEXT NOT NULL,
        repo_name TEXT NOT NULL,
        description TEXT,
        status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending', 'running', 'done', 'error')),
        message TEXT,
        repo_url TEXT,
        requested_by TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        started_at TEXT,
        finished_at TEXT
    )
");
$db->exec("CREATE INDEX IF NOT EXISTS idx_course_repo_conversion_jobs_status ON course_repo_conversion_jobs(status)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_course_repo_conversion_jobs_course ON course_repo_conversion_jobs(course_id)");

echo "Registering 'course_repo_conversion' scheduled task...\n";
$stmt = $db->prepare("
    INSERT OR IGNORE INTO scheduled_tasks (key, label, command, schedule, platform, sort_order)
    VALUES (?, ?, ?, ?, ?, ?)
");
$stmt->execute([
    'course_repo_conversion',
    'Course Repo Conversion',
    'tools/process_course_repo_conversions.php',
    '* * * * *',
    'any',
    20,
]);

echo "\nMigration complete.\n";
