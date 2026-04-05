<?php

/**
 * Migration: Create surveys database schema.
 *
 * Creates the surveys.db SQLite database with tables for survey
 * configurations, responses, and sync history.
 *
 * Usage: php tools/migrate_surveys.php
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/surveys_db.php';

echo "=== Surveys Database Migration ===\n\n";

$db = getSurveysDb();

// Surveys table
$db->exec("CREATE TABLE IF NOT EXISTS surveys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    form_id TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL DEFAULT '',
    description TEXT NOT NULL DEFAULT '',
    slug TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'pending'
        CHECK(status IN ('pending', 'active', 'inactive')),
    course_id TEXT,
    form_secret_encrypted TEXT,
    published_version INTEGER,
    published_version_id TEXT,
    questions_json TEXT,
    last_chefs_updated_at TEXT,
    last_responses_synced_at TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
)");
echo "Created table: surveys\n";

// Responses table
$db->exec("CREATE TABLE IF NOT EXISTS responses (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    survey_id INTEGER NOT NULL REFERENCES surveys(id) ON DELETE CASCADE,
    submission_id TEXT NOT NULL,
    confirmation_id TEXT,
    class_code TEXT,
    course_code TEXT,
    submitted_at TEXT NOT NULL,
    response_json TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    UNIQUE(survey_id, submission_id)
)");
echo "Created table: responses\n";

// Responses indexes
$db->exec("CREATE INDEX IF NOT EXISTS idx_responses_survey ON responses(survey_id)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_responses_class ON responses(class_code)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_responses_submitted ON responses(submitted_at)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_responses_survey_class ON responses(survey_id, class_code)");
echo "Created indexes on responses\n";

// Sync runs table
$db->exec("CREATE TABLE IF NOT EXISTS sync_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    survey_id INTEGER REFERENCES surveys(id),
    sync_type TEXT NOT NULL DEFAULT 'manual',
    started_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    completed_at TEXT,
    responses_added INTEGER DEFAULT 0,
    responses_total INTEGER DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'running',
    error_message TEXT,
    triggered_by TEXT
)");
echo "Created table: sync_runs\n";

echo "\nMigration complete. Database: " . SURVEYS_DB_PATH . "\n";
