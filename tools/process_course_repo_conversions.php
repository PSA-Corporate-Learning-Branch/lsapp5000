#!/usr/bin/env php
<?php

/**
 * Course Repo Conversion Worker
 *
 * Processes queued "convert legacy content folder to GitHub repo" jobs. The
 * course page enqueues a job (instant); this worker — run by the unified task
 * scheduler every minute — packages the folder and creates the repo, which can
 * take minutes and so cannot run inside a web request.
 *
 * Usage:
 *   php tools/process_course_repo_conversions.php            # process pending jobs
 *   php tools/process_course_repo_conversions.php --limit=3  # cap jobs per run
 *
 * Cron/scheduler: registered as 'course_repo_conversion' (every minute).
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/course_repo_convert_service.php';

$options = getopt('', ['limit:']);
$limit = isset($options['limit']) ? max(1, (int) $options['limit']) : 5;

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "[" . date('Y-m-d H:i:s') . "] ERROR: Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA journal_mode = WAL');
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('PRAGMA busy_timeout = 10000');

$check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='course_repo_conversion_jobs'");
if (!$check->fetch()) {
    echo "[" . date('Y-m-d H:i:s') . "] ERROR: course_repo_conversion_jobs table missing. "
        . "Run: php tools/migrate_course_repo_conversions.php\n";
    exit(1);
}

// Always run: processCourseRepoConversions() first reclaims jobs stuck 'running'
// (a crashed worker) — which can happen with zero 'pending' jobs — then processes
// any pending ones. Runs every minute, so stay quiet unless something happened.
$stats = processCourseRepoConversions($db, $limit);

if ($stats['done'] || $stats['error'] || $stats['healed']) {
    echo "[" . date('Y-m-d H:i:s') . "] Done. Converted: {$stats['done']}, Failed: {$stats['error']}, Reclaimed stuck: {$stats['healed']}\n";
    foreach ($stats['errors'] as $error) {
        echo "[" . date('Y-m-d H:i:s') . "] ERROR: $error\n";
    }
}
