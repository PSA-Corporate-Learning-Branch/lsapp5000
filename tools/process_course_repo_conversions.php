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

// Use the shared connection ($db) — it registers the audit-trigger SQLite
// functions (audit_actor/audit_ip/audit_diff). The conversion writes to the
// audited `courses` table, so a bare PDO would fail with "no such function".
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/course_repo_convert_service.php';

$options = getopt('', ['limit:', 'heal-minutes:']);
$limit = isset($options['limit']) ? max(1, (int) $options['limit']) : 5;
// Reclaim jobs stuck 'running' this long (default 30 min). Pass --heal-minutes=0
// to immediately clear a wedged job left by a crashed worker.
$processOpts = [];
if (isset($options['heal-minutes'])) {
    $processOpts['stale_minutes'] = max(0, (int) $options['heal-minutes']);
}

$check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='course_repo_conversion_jobs'");
if (!$check->fetch()) {
    echo "[" . date('Y-m-d H:i:s') . "] ERROR: course_repo_conversion_jobs table missing. "
        . "Run: php tools/migrate_course_repo_conversions.php\n";
    exit(1);
}

// Always run: processCourseRepoConversions() first reclaims jobs stuck 'running'
// (a crashed worker) — which can happen with zero 'pending' jobs — then processes
// any pending ones. Runs every minute, so stay quiet unless something happened.
$stats = processCourseRepoConversions($db, $limit, $processOpts);

if ($stats['done'] || $stats['error'] || $stats['healed']) {
    echo "[" . date('Y-m-d H:i:s') . "] Done. Converted: {$stats['done']}, Failed: {$stats['error']}, Reclaimed stuck: {$stats['healed']}\n";
    foreach ($stats['errors'] as $error) {
        echo "[" . date('Y-m-d H:i:s') . "] ERROR: $error\n";
    }
}
