-- Sync Logging Schema
-- Add these tables to track synchronization runs and course changes

-- Sync Runs table - tracks each synchronization run
CREATE TABLE IF NOT EXISTS sync_runs (
    sync_id INTEGER PRIMARY KEY AUTOINCREMENT,
    started_at DATETIME NOT NULL,
    completed_at DATETIME,
    status TEXT NOT NULL DEFAULT 'running', -- 'running', 'completed', 'error'
    feed_courses_processed INTEGER DEFAULT 0,
    database_courses_checked INTEGER DEFAULT 0,
    new_courses INTEGER DEFAULT 0,
    updated_courses INTEGER DEFAULT 0,
    reactivated_courses INTEGER DEFAULT 0,
    unchanged_courses INTEGER DEFAULT 0,
    removed_from_hub INTEGER DEFAULT 0,
    error_message TEXT,
    log_file_path TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

-- Course Changes table - tracks individual field changes for courses
CREATE TABLE IF NOT EXISTS course_changes (
    change_id INTEGER PRIMARY KEY AUTOINCREMENT,
    sync_id INTEGER NOT NULL,
    course_id TEXT NOT NULL,
    elm_course_id TEXT,
    course_name TEXT,
    change_type TEXT NOT NULL, -- 'new', 'updated', 'reactivated', 'removed_from_hub', 'persisted_inactive'
    field_name TEXT, -- for updates: 'CourseName', 'CourseDescription', etc.
    old_value TEXT,
    new_value TEXT,
    change_reason TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (sync_id) REFERENCES sync_runs(sync_id),
    FOREIGN KEY (course_id) REFERENCES courses(course_id)
);

-- Index for better performance when querying changes by course
CREATE INDEX IF NOT EXISTS idx_course_changes_course_id ON course_changes(course_id);
CREATE INDEX IF NOT EXISTS idx_course_changes_sync_id ON course_changes(sync_id);
CREATE INDEX IF NOT EXISTS idx_course_changes_created_at ON course_changes(created_at);
CREATE INDEX IF NOT EXISTS idx_sync_runs_started_at ON sync_runs(started_at);