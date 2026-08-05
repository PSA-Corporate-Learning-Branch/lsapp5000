<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: ELM enrolment feed snapshot (issue #375).
 *
 * Creates the `elm_course_stats` landing table (+ indexes and the
 * `elm_course_stats_latest` view) on an existing database. The enrolment sync
 * lands the full GBC_CURRENT_COURSE_INFO export here every run — every offering
 * (external partner offerings included) and every enrollment-status bucket — so
 * the weekly partner-stats saved query can report data the classes table never
 * holds. Machine-written cache: no audit triggers.
 *
 * Idempotent (IF NOT EXISTS throughout). Safe to run multiple times.
 *
 * Usage:
 *   php tools/migrate_elm_course_stats.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

echo "=== ELM course stats snapshot migration (#375) ===\n\n";

$hadTable = (bool) $db->query(
    "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'elm_course_stats'"
)->fetchColumn();

$db->exec("
    CREATE TABLE IF NOT EXISTS elm_course_stats (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        sync_run_id INTEGER NOT NULL,
        captured_at TEXT NOT NULL,
        item_code TEXT NOT NULL,
        course_item_code TEXT,
        course_name TEXT,
        start_date TEXT,
        end_date TEXT,
        type TEXT,
        facility TEXT,
        city TEXT,
        class_status TEXT,
        min_enroll INTEGER,
        max_enroll INTEGER,
        enrolled INTEGER DEFAULT 0,
        reserved_seats INTEGER DEFAULT 0,
        pending_approval INTEGER DEFAULT 0,
        waitlisted INTEGER DEFAULT 0,
        dropped INTEGER DEFAULT 0,
        denied INTEGER DEFAULT 0,
        completed INTEGER DEFAULT 0,
        not_completed INTEGER DEFAULT 0,
        in_progress INTEGER DEFAULT 0,
        planned INTEGER DEFAULT 0,
        waived INTEGER DEFAULT 0,
        enroll_date TEXT,
        drop_date TEXT,
        reminder_date TEXT,
        last_waitlist_date TEXT,
        raw_json TEXT,
        FOREIGN KEY (sync_run_id) REFERENCES sync_runs(sync_id)
    )
");
echo $hadTable
    ? "  - table  elm_course_stats ... already present\n"
    : "  - table  elm_course_stats ... created\n";

$db->exec("CREATE INDEX IF NOT EXISTS idx_elm_course_stats_run ON elm_course_stats(sync_run_id)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_elm_course_stats_item ON elm_course_stats(item_code)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_elm_course_stats_course_item ON elm_course_stats(course_item_code)");
echo "  - indexes ... ensured\n";

$db->exec("
    CREATE VIEW IF NOT EXISTS elm_course_stats_latest AS
    SELECT s.*
    FROM elm_course_stats s
    WHERE s.sync_run_id = (
        SELECT MAX(sync_id) FROM sync_runs
        WHERE sync_type = 'enrolment' AND status = 'completed'
    )
");
echo "  - view   elm_course_stats_latest ... ensured\n";

echo "\nDone.\n";
