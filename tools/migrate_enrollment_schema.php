<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create enrollment, completion, cohort, SCORM, and facilitator tables.
 *
 * Adds 9 tables adapted from KeplerLMS for learning delivery tracking:
 *   enrollments, completions, cohorts, cohort_sessions, cohort_enrollments,
 *   session_attendance, cohort_completions, scorm_data, facilitators.
 *
 * Run once:  php tools/migrate_enrollment_schema.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register audit helper functions required by triggers
$db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    if ($oldJson === null || $newJson === null) {
        return null;
    }
    $old = json_decode($oldJson, true) ?? [];
    $new = json_decode($newJson, true) ?? [];
    $diff = [];
    foreach ($old as $key => $val) {
        $newVal = $new[$key] ?? null;
        if ((string)($val ?? '') !== (string)($newVal ?? '')) {
            $diff[$key] = ['old' => $val, 'new' => $newVal];
        }
    }
    foreach ($new as $key => $val) {
        if (!array_key_exists($key, $old)) {
            $diff[$key] = ['old' => null, 'new' => $val];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

$tables = $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);

// ── 0. learners ────────────────────────────────────────────────────────

if (!in_array('learners', $tables)) {
    echo "Creating learners table...\n";
    $db->exec("
        CREATE TABLE learners (
            guid TEXT PRIMARY KEY,
            idir TEXT UNIQUE,
            email TEXT,
            first_name TEXT,
            last_name TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
        )
    ");
    $db->exec("CREATE INDEX idx_learners_idir ON learners(idir)");
    $db->exec("CREATE INDEX idx_learners_email ON learners(email)");
} else {
    echo "learners table already exists.\n";
}

// ── 1. enrollments ──────────────────────────────────────────────────────

if (!in_array('enrollments', $tables)) {
    echo "Creating enrollments table...\n";
    $db->exec("
        CREATE TABLE enrollments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            learner_guid TEXT NOT NULL,
            course_id TEXT NOT NULL,
            elm_enrolment_id INTEGER,
            class_code TEXT,
            status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'suspended', 'completed')),
            enrolled_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            FOREIGN KEY (learner_guid) REFERENCES learners(guid),
            FOREIGN KEY (course_id) REFERENCES courses(CourseID),
            UNIQUE(learner_guid, course_id)
        )
    ");
    $db->exec("CREATE INDEX idx_enrollments_learner ON enrollments(learner_guid)");
    $db->exec("CREATE INDEX idx_enrollments_course ON enrollments(course_id)");
    $db->exec("CREATE INDEX idx_enrollments_status ON enrollments(status)");
} else {
    echo "enrollments table already exists.\n";
}

// ── 2. completions ──────────────────────────────────────────────────────

if (!in_array('completions', $tables)) {
    echo "Creating completions table...\n";
    $db->exec("
        CREATE TABLE completions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            enrollment_id INTEGER NOT NULL,
            completed_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            posted_to_elm INTEGER DEFAULT 0,
            posted_at TEXT,
            post_response TEXT,
            FOREIGN KEY (enrollment_id) REFERENCES enrollments(id),
            UNIQUE(enrollment_id)
        )
    ");
} else {
    echo "completions table already exists.\n";
}

// ── 3. cohorts ──────────────────────────────────────────────────────────

if (!in_array('cohorts', $tables)) {
    echo "Creating cohorts table...\n";
    $db->exec("
        CREATE TABLE cohorts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            course_id TEXT NOT NULL,
            name TEXT NOT NULL,
            elm_course_id TEXT,
            completion_mode TEXT DEFAULT 'attendance' CHECK (completion_mode IN ('content', 'attendance', 'hybrid')),
            sessions_required INTEGER,
            auto_complete INTEGER DEFAULT 1,
            excused_counts INTEGER DEFAULT 1,
            facilitator_name TEXT,
            facilitator_email TEXT,
            start_date TEXT,
            end_date TEXT,
            notes TEXT,
            active INTEGER DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            updated_at TEXT,
            FOREIGN KEY (course_id) REFERENCES courses(CourseID)
        )
    ");
    $db->exec("CREATE INDEX idx_cohorts_course ON cohorts(course_id)");
    $db->exec("CREATE INDEX idx_cohorts_elm_course_id ON cohorts(elm_course_id)");
} else {
    echo "cohorts table already exists.\n";
}

// ── 4. cohort_sessions ──────────────────────────────────────────────────

if (!in_array('cohort_sessions', $tables)) {
    echo "Creating cohort_sessions table...\n";
    $db->exec("
        CREATE TABLE cohort_sessions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            cohort_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            session_number INTEGER NOT NULL,
            session_date TEXT,
            duration_minutes INTEGER,
            location TEXT,
            meeting_link TEXT,
            materials TEXT,
            notes TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            FOREIGN KEY (cohort_id) REFERENCES cohorts(id)
        )
    ");
    $db->exec("CREATE INDEX idx_cohort_sessions_cohort ON cohort_sessions(cohort_id)");
    $db->exec("CREATE INDEX idx_cohort_sessions_date ON cohort_sessions(session_date)");
} else {
    echo "cohort_sessions table already exists.\n";
}

// ── 5. cohort_enrollments ───────────────────────────────────────────────

if (!in_array('cohort_enrollments', $tables)) {
    echo "Creating cohort_enrollments table...\n";
    $db->exec("
        CREATE TABLE cohort_enrollments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            cohort_id INTEGER NOT NULL,
            learner_guid TEXT NOT NULL,
            elm_enrolment_id TEXT,
            status TEXT DEFAULT 'active' CHECK (status IN ('active', 'completed', 'withdrawn')),
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            updated_at TEXT,
            FOREIGN KEY (cohort_id) REFERENCES cohorts(id),
            FOREIGN KEY (learner_guid) REFERENCES learners(guid),
            UNIQUE(cohort_id, learner_guid)
        )
    ");
    $db->exec("CREATE INDEX idx_cohort_enrollments_cohort ON cohort_enrollments(cohort_id)");
    $db->exec("CREATE INDEX idx_cohort_enrollments_learner ON cohort_enrollments(learner_guid)");
} else {
    echo "cohort_enrollments table already exists.\n";
}

// ── 6. session_attendance ───────────────────────────────────────────────

if (!in_array('session_attendance', $tables)) {
    echo "Creating session_attendance table...\n";
    $db->exec("
        CREATE TABLE session_attendance (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            session_id INTEGER NOT NULL,
            learner_guid TEXT NOT NULL,
            status TEXT DEFAULT 'unmarked' CHECK (status IN ('unmarked', 'present', 'absent', 'excused')),
            marked_by TEXT,
            marked_at TEXT,
            notes TEXT,
            FOREIGN KEY (session_id) REFERENCES cohort_sessions(id),
            FOREIGN KEY (learner_guid) REFERENCES learners(guid),
            UNIQUE(session_id, learner_guid)
        )
    ");
    $db->exec("CREATE INDEX idx_session_attendance_session ON session_attendance(session_id)");
    $db->exec("CREATE INDEX idx_session_attendance_learner ON session_attendance(learner_guid)");
} else {
    echo "session_attendance table already exists.\n";
}

// ── 7. cohort_completions ───────────────────────────────────────────────

if (!in_array('cohort_completions', $tables)) {
    echo "Creating cohort_completions table...\n";
    $db->exec("
        CREATE TABLE cohort_completions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            cohort_enrollment_id INTEGER NOT NULL UNIQUE,
            completed_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            completion_type TEXT NOT NULL CHECK (completion_type IN ('content', 'attendance', 'hybrid', 'admin')),
            completed_by TEXT,
            sessions_total INTEGER,
            sessions_attended INTEGER,
            sessions_required INTEGER,
            content_completed_at TEXT,
            posted_to_elm INTEGER DEFAULT 0,
            posted_at TEXT,
            post_response TEXT,
            notes TEXT,
            FOREIGN KEY (cohort_enrollment_id) REFERENCES cohort_enrollments(id)
        )
    ");
} else {
    echo "cohort_completions table already exists.\n";
}

// ── 8. scorm_data ───────────────────────────────────────────────────────

if (!in_array('scorm_data', $tables)) {
    echo "Creating scorm_data table...\n";
    $db->exec("
        CREATE TABLE scorm_data (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            enrollment_id INTEGER NOT NULL,
            lesson_status TEXT,
            lesson_location TEXT,
            score_raw REAL,
            score_min REAL,
            score_max REAL,
            total_time TEXT,
            suspend_data TEXT,
            entry TEXT,
            exit_status TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            FOREIGN KEY (enrollment_id) REFERENCES enrollments(id),
            UNIQUE(enrollment_id)
        )
    ");
    $db->exec("CREATE INDEX idx_scorm_data_enrollment ON scorm_data(enrollment_id)");
} else {
    echo "scorm_data table already exists.\n";
}

// ── 9. facilitators ─────────────────────────────────────────────────────

if (!in_array('facilitators', $tables)) {
    echo "Creating facilitators table...\n";
    $db->exec("
        CREATE TABLE facilitators (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            learner_guid TEXT NOT NULL,
            cohort_id INTEGER NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            created_by TEXT,
            FOREIGN KEY (learner_guid) REFERENCES learners(guid),
            FOREIGN KEY (cohort_id) REFERENCES cohorts(id),
            UNIQUE(learner_guid, cohort_id)
        )
    ");
    $db->exec("CREATE INDEX idx_facilitators_learner ON facilitators(learner_guid)");
    $db->exec("CREATE INDEX idx_facilitators_cohort ON facilitators(cohort_id)");
} else {
    echo "facilitators table already exists.\n";
}

// ── Audit triggers ──────────────────────────────────────────────────────
echo "\nCreating audit triggers...\n";

$triggers = $db->query("SELECT name FROM sqlite_master WHERE type='trigger'")->fetchAll(PDO::FETCH_COLUMN);

// Helper: only create trigger if it doesn't exist
function createTrigger(PDO $db, string $name, array $existing, string $sql): void
{
    if (in_array($name, $existing)) {
        return;
    }
    $db->exec($sql);
}

// -- learners --
createTrigger($db, 'audit_learners_ins', $triggers, "
CREATE TRIGGER audit_learners_ins AFTER INSERT ON learners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('learners.inserted', 'learners', NEW.guid, 'insert', audit_actor(), audit_ip(),
        json_object('guid', NEW.guid, 'idir', NEW.idir, 'email', NEW.email,
            'first_name', NEW.first_name, 'last_name', NEW.last_name));
END
");
createTrigger($db, 'audit_learners_upd', $triggers, "
CREATE TRIGGER audit_learners_upd AFTER UPDATE ON learners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('learners.updated', 'learners', NEW.guid, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('guid', OLD.guid, 'idir', OLD.idir, 'email', OLD.email,
                'first_name', OLD.first_name, 'last_name', OLD.last_name, 'updated_at', OLD.updated_at),
            json_object('guid', NEW.guid, 'idir', NEW.idir, 'email', NEW.email,
                'first_name', NEW.first_name, 'last_name', NEW.last_name, 'updated_at', NEW.updated_at)));
END
");
createTrigger($db, 'audit_learners_del', $triggers, "
CREATE TRIGGER audit_learners_del AFTER DELETE ON learners BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('learners.deleted', 'learners', OLD.guid, 'delete', audit_actor(), audit_ip(),
        json_object('guid', OLD.guid, 'idir', OLD.idir, 'email', OLD.email,
            'first_name', OLD.first_name, 'last_name', OLD.last_name));
END
");

// -- enrollments --
createTrigger($db, 'audit_enrollments_ins', $triggers, "
CREATE TRIGGER audit_enrollments_ins AFTER INSERT ON enrollments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('enrollments.inserted', 'enrollments', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'learner_guid', NEW.learner_guid, 'course_id', NEW.course_id,
            'elm_enrolment_id', NEW.elm_enrolment_id, 'class_code', NEW.class_code, 'status', NEW.status));
END
");
createTrigger($db, 'audit_enrollments_upd', $triggers, "
CREATE TRIGGER audit_enrollments_upd AFTER UPDATE ON enrollments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('enrollments.updated', 'enrollments', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'learner_guid', OLD.learner_guid, 'course_id', OLD.course_id,
                'elm_enrolment_id', OLD.elm_enrolment_id, 'class_code', OLD.class_code, 'status', OLD.status,
                'updated_at', OLD.updated_at),
            json_object('id', NEW.id, 'learner_guid', NEW.learner_guid, 'course_id', NEW.course_id,
                'elm_enrolment_id', NEW.elm_enrolment_id, 'class_code', NEW.class_code, 'status', NEW.status,
                'updated_at', NEW.updated_at)));
END
");
createTrigger($db, 'audit_enrollments_del', $triggers, "
CREATE TRIGGER audit_enrollments_del AFTER DELETE ON enrollments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('enrollments.deleted', 'enrollments', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'learner_guid', OLD.learner_guid, 'course_id', OLD.course_id,
            'elm_enrolment_id', OLD.elm_enrolment_id, 'class_code', OLD.class_code, 'status', OLD.status));
END
");

// -- completions --
createTrigger($db, 'audit_completions_ins', $triggers, "
CREATE TRIGGER audit_completions_ins AFTER INSERT ON completions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('completions.inserted', 'completions', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'enrollment_id', NEW.enrollment_id, 'completed_at', NEW.completed_at,
            'posted_to_elm', NEW.posted_to_elm));
END
");
createTrigger($db, 'audit_completions_upd', $triggers, "
CREATE TRIGGER audit_completions_upd AFTER UPDATE ON completions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('completions.updated', 'completions', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'enrollment_id', OLD.enrollment_id, 'completed_at', OLD.completed_at,
                'posted_to_elm', OLD.posted_to_elm, 'posted_at', OLD.posted_at, 'post_response', OLD.post_response),
            json_object('id', NEW.id, 'enrollment_id', NEW.enrollment_id, 'completed_at', NEW.completed_at,
                'posted_to_elm', NEW.posted_to_elm, 'posted_at', NEW.posted_at, 'post_response', NEW.post_response)));
END
");
createTrigger($db, 'audit_completions_del', $triggers, "
CREATE TRIGGER audit_completions_del AFTER DELETE ON completions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('completions.deleted', 'completions', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'enrollment_id', OLD.enrollment_id, 'completed_at', OLD.completed_at,
            'posted_to_elm', OLD.posted_to_elm));
END
");

// -- cohorts --
createTrigger($db, 'audit_cohorts_ins', $triggers, "
CREATE TRIGGER audit_cohorts_ins AFTER INSERT ON cohorts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohorts.inserted', 'cohorts', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'course_id', NEW.course_id, 'name', NEW.name,
            'elm_course_id', NEW.elm_course_id, 'completion_mode', NEW.completion_mode,
            'sessions_required', NEW.sessions_required, 'active', NEW.active));
END
");
createTrigger($db, 'audit_cohorts_upd', $triggers, "
CREATE TRIGGER audit_cohorts_upd AFTER UPDATE ON cohorts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('cohorts.updated', 'cohorts', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'course_id', OLD.course_id, 'name', OLD.name,
                'elm_course_id', OLD.elm_course_id, 'completion_mode', OLD.completion_mode,
                'sessions_required', OLD.sessions_required, 'auto_complete', OLD.auto_complete,
                'excused_counts', OLD.excused_counts, 'facilitator_name', OLD.facilitator_name,
                'facilitator_email', OLD.facilitator_email, 'start_date', OLD.start_date,
                'end_date', OLD.end_date, 'notes', OLD.notes, 'active', OLD.active,
                'updated_at', OLD.updated_at),
            json_object('id', NEW.id, 'course_id', NEW.course_id, 'name', NEW.name,
                'elm_course_id', NEW.elm_course_id, 'completion_mode', NEW.completion_mode,
                'sessions_required', NEW.sessions_required, 'auto_complete', NEW.auto_complete,
                'excused_counts', NEW.excused_counts, 'facilitator_name', NEW.facilitator_name,
                'facilitator_email', NEW.facilitator_email, 'start_date', NEW.start_date,
                'end_date', NEW.end_date, 'notes', NEW.notes, 'active', NEW.active,
                'updated_at', NEW.updated_at)));
END
");
createTrigger($db, 'audit_cohorts_del', $triggers, "
CREATE TRIGGER audit_cohorts_del AFTER DELETE ON cohorts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohorts.deleted', 'cohorts', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'course_id', OLD.course_id, 'name', OLD.name,
            'elm_course_id', OLD.elm_course_id, 'active', OLD.active));
END
");

// -- cohort_sessions --
createTrigger($db, 'audit_cohort_sessions_ins', $triggers, "
CREATE TRIGGER audit_cohort_sessions_ins AFTER INSERT ON cohort_sessions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohort_sessions.inserted', 'cohort_sessions', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'cohort_id', NEW.cohort_id, 'name', NEW.name,
            'session_number', NEW.session_number, 'session_date', NEW.session_date,
            'duration_minutes', NEW.duration_minutes, 'location', NEW.location,
            'meeting_link', NEW.meeting_link));
END
");
createTrigger($db, 'audit_cohort_sessions_upd', $triggers, "
CREATE TRIGGER audit_cohort_sessions_upd AFTER UPDATE ON cohort_sessions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('cohort_sessions.updated', 'cohort_sessions', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'cohort_id', OLD.cohort_id, 'name', OLD.name,
                'session_number', OLD.session_number, 'session_date', OLD.session_date,
                'duration_minutes', OLD.duration_minutes, 'location', OLD.location,
                'meeting_link', OLD.meeting_link, 'materials', OLD.materials, 'notes', OLD.notes),
            json_object('id', NEW.id, 'cohort_id', NEW.cohort_id, 'name', NEW.name,
                'session_number', NEW.session_number, 'session_date', NEW.session_date,
                'duration_minutes', NEW.duration_minutes, 'location', NEW.location,
                'meeting_link', NEW.meeting_link, 'materials', NEW.materials, 'notes', NEW.notes)));
END
");
createTrigger($db, 'audit_cohort_sessions_del', $triggers, "
CREATE TRIGGER audit_cohort_sessions_del AFTER DELETE ON cohort_sessions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohort_sessions.deleted', 'cohort_sessions', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'cohort_id', OLD.cohort_id, 'name', OLD.name,
            'session_number', OLD.session_number, 'session_date', OLD.session_date));
END
");

// -- cohort_enrollments --
createTrigger($db, 'audit_cohort_enrollments_ins', $triggers, "
CREATE TRIGGER audit_cohort_enrollments_ins AFTER INSERT ON cohort_enrollments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohort_enrollments.inserted', 'cohort_enrollments', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'cohort_id', NEW.cohort_id, 'learner_guid', NEW.learner_guid,
            'elm_enrolment_id', NEW.elm_enrolment_id, 'status', NEW.status));
END
");
createTrigger($db, 'audit_cohort_enrollments_upd', $triggers, "
CREATE TRIGGER audit_cohort_enrollments_upd AFTER UPDATE ON cohort_enrollments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('cohort_enrollments.updated', 'cohort_enrollments', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'cohort_id', OLD.cohort_id, 'learner_guid', OLD.learner_guid,
                'elm_enrolment_id', OLD.elm_enrolment_id, 'status', OLD.status, 'updated_at', OLD.updated_at),
            json_object('id', NEW.id, 'cohort_id', NEW.cohort_id, 'learner_guid', NEW.learner_guid,
                'elm_enrolment_id', NEW.elm_enrolment_id, 'status', NEW.status, 'updated_at', NEW.updated_at)));
END
");
createTrigger($db, 'audit_cohort_enrollments_del', $triggers, "
CREATE TRIGGER audit_cohort_enrollments_del AFTER DELETE ON cohort_enrollments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohort_enrollments.deleted', 'cohort_enrollments', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'cohort_id', OLD.cohort_id, 'learner_guid', OLD.learner_guid,
            'elm_enrolment_id', OLD.elm_enrolment_id, 'status', OLD.status));
END
");

// -- session_attendance --
createTrigger($db, 'audit_session_attendance_ins', $triggers, "
CREATE TRIGGER audit_session_attendance_ins AFTER INSERT ON session_attendance BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('session_attendance.inserted', 'session_attendance', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'session_id', NEW.session_id, 'learner_guid', NEW.learner_guid,
            'status', NEW.status, 'marked_by', NEW.marked_by));
END
");
createTrigger($db, 'audit_session_attendance_upd', $triggers, "
CREATE TRIGGER audit_session_attendance_upd AFTER UPDATE ON session_attendance BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('session_attendance.updated', 'session_attendance', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'session_id', OLD.session_id, 'learner_guid', OLD.learner_guid,
                'status', OLD.status, 'marked_by', OLD.marked_by, 'marked_at', OLD.marked_at, 'notes', OLD.notes),
            json_object('id', NEW.id, 'session_id', NEW.session_id, 'learner_guid', NEW.learner_guid,
                'status', NEW.status, 'marked_by', NEW.marked_by, 'marked_at', NEW.marked_at, 'notes', NEW.notes)));
END
");
createTrigger($db, 'audit_session_attendance_del', $triggers, "
CREATE TRIGGER audit_session_attendance_del AFTER DELETE ON session_attendance BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('session_attendance.deleted', 'session_attendance', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'session_id', OLD.session_id, 'learner_guid', OLD.learner_guid,
            'status', OLD.status, 'marked_by', OLD.marked_by));
END
");

// -- cohort_completions --
createTrigger($db, 'audit_cohort_completions_ins', $triggers, "
CREATE TRIGGER audit_cohort_completions_ins AFTER INSERT ON cohort_completions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohort_completions.inserted', 'cohort_completions', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'cohort_enrollment_id', NEW.cohort_enrollment_id,
            'completed_at', NEW.completed_at, 'completion_type', NEW.completion_type,
            'completed_by', NEW.completed_by, 'posted_to_elm', NEW.posted_to_elm));
END
");
createTrigger($db, 'audit_cohort_completions_upd', $triggers, "
CREATE TRIGGER audit_cohort_completions_upd AFTER UPDATE ON cohort_completions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('cohort_completions.updated', 'cohort_completions', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'cohort_enrollment_id', OLD.cohort_enrollment_id,
                'completed_at', OLD.completed_at, 'completion_type', OLD.completion_type,
                'completed_by', OLD.completed_by, 'sessions_total', OLD.sessions_total,
                'sessions_attended', OLD.sessions_attended, 'sessions_required', OLD.sessions_required,
                'content_completed_at', OLD.content_completed_at, 'posted_to_elm', OLD.posted_to_elm,
                'posted_at', OLD.posted_at, 'notes', OLD.notes),
            json_object('id', NEW.id, 'cohort_enrollment_id', NEW.cohort_enrollment_id,
                'completed_at', NEW.completed_at, 'completion_type', NEW.completion_type,
                'completed_by', NEW.completed_by, 'sessions_total', NEW.sessions_total,
                'sessions_attended', NEW.sessions_attended, 'sessions_required', NEW.sessions_required,
                'content_completed_at', NEW.content_completed_at, 'posted_to_elm', NEW.posted_to_elm,
                'posted_at', NEW.posted_at, 'notes', NEW.notes)));
END
");
createTrigger($db, 'audit_cohort_completions_del', $triggers, "
CREATE TRIGGER audit_cohort_completions_del AFTER DELETE ON cohort_completions BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('cohort_completions.deleted', 'cohort_completions', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'cohort_enrollment_id', OLD.cohort_enrollment_id,
            'completed_at', OLD.completed_at, 'completion_type', OLD.completion_type,
            'posted_to_elm', OLD.posted_to_elm));
END
");

// -- scorm_data --
createTrigger($db, 'audit_scorm_data_ins', $triggers, "
CREATE TRIGGER audit_scorm_data_ins AFTER INSERT ON scorm_data BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scorm_data.inserted', 'scorm_data', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'enrollment_id', NEW.enrollment_id,
            'lesson_status', NEW.lesson_status, 'score_raw', NEW.score_raw));
END
");
createTrigger($db, 'audit_scorm_data_upd', $triggers, "
CREATE TRIGGER audit_scorm_data_upd AFTER UPDATE ON scorm_data BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('scorm_data.updated', 'scorm_data', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'enrollment_id', OLD.enrollment_id,
                'lesson_status', OLD.lesson_status, 'lesson_location', OLD.lesson_location,
                'score_raw', OLD.score_raw, 'score_min', OLD.score_min, 'score_max', OLD.score_max,
                'total_time', OLD.total_time, 'suspend_data', OLD.suspend_data,
                'entry', OLD.entry, 'exit_status', OLD.exit_status, 'updated_at', OLD.updated_at),
            json_object('id', NEW.id, 'enrollment_id', NEW.enrollment_id,
                'lesson_status', NEW.lesson_status, 'lesson_location', NEW.lesson_location,
                'score_raw', NEW.score_raw, 'score_min', NEW.score_min, 'score_max', NEW.score_max,
                'total_time', NEW.total_time, 'suspend_data', NEW.suspend_data,
                'entry', NEW.entry, 'exit_status', NEW.exit_status, 'updated_at', NEW.updated_at)));
END
");
createTrigger($db, 'audit_scorm_data_del', $triggers, "
CREATE TRIGGER audit_scorm_data_del AFTER DELETE ON scorm_data BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scorm_data.deleted', 'scorm_data', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'enrollment_id', OLD.enrollment_id,
            'lesson_status', OLD.lesson_status, 'score_raw', OLD.score_raw));
END
");

// -- facilitators --
createTrigger($db, 'audit_facilitators_ins', $triggers, "
CREATE TRIGGER audit_facilitators_ins AFTER INSERT ON facilitators BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('facilitators.inserted', 'facilitators', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'learner_guid', NEW.learner_guid, 'cohort_id', NEW.cohort_id,
            'created_by', NEW.created_by));
END
");
createTrigger($db, 'audit_facilitators_del', $triggers, "
CREATE TRIGGER audit_facilitators_del AFTER DELETE ON facilitators BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('facilitators.deleted', 'facilitators', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'learner_guid', OLD.learner_guid, 'cohort_id', OLD.cohort_id,
            'created_by', OLD.created_by));
END
");

echo "\nMigration complete.\n";
