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

// Finalize (job status) + notify (email) run on a fresh connection, separate from
// the one the orchestrator uses for the slow GitHub calls + course-link write. On
// this Windows PDO/SQLite build a sustained lock during that write can leave the
// main connection degraded enough to throw SQLITE_MISUSE on the next write; a
// clean connection keeps the status + notification writes from cascading.
$processOpts['finalize_db_factory'] = static function (): PDO {
    $conn = new PDO('sqlite:' . DATABASE_PATH);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $conn->exec('PRAGMA foreign_keys = ON');
    $conn->exec('PRAGMA journal_mode = WAL');
    $conn->exec('PRAGMA busy_timeout = 30000');
    // notifyCourseRepoConversion() → triggerEmailEvent() repairs seeded rows in the
    // audited `email_templates` table, so this connection needs the same audit UDFs
    // the shared connection registers — otherwise that write throws "no such
    // function: audit_actor".
    $conn->sqliteCreateFunction('audit_actor', static fn (): string => 'cli', 0);
    $conn->sqliteCreateFunction('audit_ip', static fn (): string => 'cli', 0);
    $conn->sqliteCreateFunction('audit_diff', static function (?string $oldJson, ?string $newJson): ?string {
        if ($oldJson === null || $newJson === null) {
            return null;
        }
        $old = json_decode($oldJson, true) ?? [];
        $new = json_decode($newJson, true) ?? [];
        $diff = [];
        foreach ($old as $key => $val) {
            if ((string)($val ?? '') !== (string)($new[$key] ?? '')) {
                $diff[$key] = ['old' => $val, 'new' => $new[$key] ?? null];
            }
        }
        foreach ($new as $key => $val) {
            if (!array_key_exists($key, $old)) {
                $diff[$key] = ['old' => null, 'new' => $val];
            }
        }
        return $diff ? json_encode($diff) : null;
    }, 2);
    return $conn;
};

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
