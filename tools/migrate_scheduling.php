<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create tentative class scheduling tables.
 *
 * Run once:  php tools/migrate_scheduling.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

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

echo "Creating scheduling tables...\n";

$db->exec("
CREATE TABLE IF NOT EXISTS scheduling_terms (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    start_date TEXT NOT NULL,
    end_date TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'draft' CHECK(status IN ('draft', 'open', 'finalized', 'submitted')),
    notes TEXT,
    created_by TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT,
    FOREIGN KEY (created_by) REFERENCES people(IDIR)
)
");

$db->exec("
CREATE TABLE IF NOT EXISTS scheduling_classes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    term_id INTEGER NOT NULL,
    CourseID TEXT NOT NULL,
    start_date TEXT NOT NULL,
    start_time TEXT NOT NULL DEFAULT '09:00',
    end_time TEXT NOT NULL DEFAULT '12:00',
    time_slot INTEGER NOT NULL DEFAULT 1,
    delivery_method TEXT,
    dedicated TEXT DEFAULT 'ELM',
    venue_city TEXT,
    webinar_link TEXT,
    platform TEXT,
    min_enroll INTEGER,
    max_enroll INTEGER,
    notes TEXT,
    series_id TEXT,
    created_by TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT,
    FOREIGN KEY (term_id) REFERENCES scheduling_terms(id) ON DELETE CASCADE,
    FOREIGN KEY (CourseID) REFERENCES courses(CourseID)
)
");

$db->exec("
CREATE TABLE IF NOT EXISTS scheduling_assignments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    scheduling_class_id INTEGER NOT NULL,
    IDIR TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'facilitator' CHECK(role IN ('facilitator', 'tech', 'onboard')),
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending', 'confirmed', 'declined')),
    responded_at TEXT,
    response_note TEXT,
    tech_type TEXT CHECK(tech_type IS NULL OR tech_type IN ('full', 'start')),
    tech_hours REAL,
    assigned_by TEXT NOT NULL,
    assigned_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    UNIQUE(scheduling_class_id, IDIR, role),
    FOREIGN KEY (scheduling_class_id) REFERENCES scheduling_classes(id) ON DELETE CASCADE,
    FOREIGN KEY (IDIR) REFERENCES people(IDIR)
)
");

// Add tech columns if table existed before this migration version
foreach (['tech_type', 'tech_hours'] as $col) {
    try {
        $db->exec("ALTER TABLE scheduling_assignments ADD COLUMN $col " . ($col === 'tech_hours' ? 'REAL' : 'TEXT'));
        echo "Added $col column.\n";
    } catch (PDOException $e) {
        if (!str_contains($e->getMessage(), 'duplicate column')) {
            throw $e;
        }
    }
}

// Add series_id column if table existed before this migration version
try {
    $db->exec("ALTER TABLE scheduling_classes ADD COLUMN series_id TEXT");
    echo "Added series_id column.\n";
} catch (PDOException $e) {
    if (!str_contains($e->getMessage(), 'duplicate column')) {
        throw $e;
    }
}

echo "Creating indexes...\n";

$db->exec("CREATE INDEX IF NOT EXISTS idx_scheduling_classes_term ON scheduling_classes(term_id)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_scheduling_classes_date ON scheduling_classes(start_date)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_scheduling_classes_series ON scheduling_classes(series_id)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_scheduling_assignments_idir ON scheduling_assignments(IDIR)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_scheduling_assignments_class ON scheduling_assignments(scheduling_class_id)");

echo "Creating audit triggers...\n";

// Drop existing triggers first (safe to re-run)
foreach (['scheduling_terms', 'scheduling_classes'] as $table) {
    $db->exec("DROP TRIGGER IF EXISTS audit_{$table}_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_{$table}_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_{$table}_del");
}
$db->exec("DROP TRIGGER IF EXISTS audit_scheduling_assign_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_scheduling_assign_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_scheduling_assign_del");

$db->exec("
CREATE TRIGGER audit_scheduling_terms_ins AFTER INSERT ON scheduling_terms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_terms.inserted', 'scheduling_terms', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'start_date', NEW.start_date,
            'end_date', NEW.end_date, 'status', NEW.status, 'created_by', NEW.created_by));
END
");
$db->exec("
CREATE TRIGGER audit_scheduling_terms_upd AFTER UPDATE ON scheduling_terms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('scheduling_terms.updated', 'scheduling_terms', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'start_date', OLD.start_date,
                'end_date', OLD.end_date, 'status', OLD.status, 'notes', OLD.notes),
            json_object('id', NEW.id, 'name', NEW.name, 'start_date', NEW.start_date,
                'end_date', NEW.end_date, 'status', NEW.status, 'notes', NEW.notes)));
END
");
$db->exec("
CREATE TRIGGER audit_scheduling_terms_del AFTER DELETE ON scheduling_terms BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_terms.deleted', 'scheduling_terms', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name, 'status', OLD.status));
END
");

$db->exec("
CREATE TRIGGER audit_scheduling_classes_ins AFTER INSERT ON scheduling_classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_classes.inserted', 'scheduling_classes', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'term_id', NEW.term_id, 'CourseID', NEW.CourseID,
            'start_date', NEW.start_date, 'start_time', NEW.start_time, 'end_time', NEW.end_time,
            'time_slot', NEW.time_slot, 'platform', NEW.platform, 'created_by', NEW.created_by));
END
");
$db->exec("
CREATE TRIGGER audit_scheduling_classes_upd AFTER UPDATE ON scheduling_classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('scheduling_classes.updated', 'scheduling_classes', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'term_id', OLD.term_id, 'CourseID', OLD.CourseID,
                'start_date', OLD.start_date, 'start_time', OLD.start_time, 'end_time', OLD.end_time,
                'time_slot', OLD.time_slot, 'delivery_method', OLD.delivery_method,
                'dedicated', OLD.dedicated, 'venue_city', OLD.venue_city,
                'platform', OLD.platform, 'min_enroll', OLD.min_enroll, 'max_enroll', OLD.max_enroll,
                'notes', OLD.notes),
            json_object('id', NEW.id, 'term_id', NEW.term_id, 'CourseID', NEW.CourseID,
                'start_date', NEW.start_date, 'start_time', NEW.start_time, 'end_time', NEW.end_time,
                'time_slot', NEW.time_slot, 'delivery_method', NEW.delivery_method,
                'dedicated', NEW.dedicated, 'venue_city', NEW.venue_city,
                'platform', NEW.platform, 'min_enroll', NEW.min_enroll, 'max_enroll', NEW.max_enroll,
                'notes', NEW.notes)));
END
");
$db->exec("
CREATE TRIGGER audit_scheduling_classes_del AFTER DELETE ON scheduling_classes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_classes.deleted', 'scheduling_classes', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'term_id', OLD.term_id, 'CourseID', OLD.CourseID,
            'start_date', OLD.start_date, 'time_slot', OLD.time_slot));
END
");

$db->exec("
CREATE TRIGGER audit_scheduling_assign_ins AFTER INSERT ON scheduling_assignments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_assignments.inserted', 'scheduling_assignments', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'scheduling_class_id', NEW.scheduling_class_id,
            'IDIR', NEW.IDIR, 'role', NEW.role, 'status', NEW.status, 'assigned_by', NEW.assigned_by));
END
");
$db->exec("
CREATE TRIGGER audit_scheduling_assign_upd AFTER UPDATE ON scheduling_assignments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('scheduling_assignments.updated', 'scheduling_assignments', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'scheduling_class_id', OLD.scheduling_class_id,
                'IDIR', OLD.IDIR, 'role', OLD.role, 'status', OLD.status, 'response_note', OLD.response_note),
            json_object('id', NEW.id, 'scheduling_class_id', NEW.scheduling_class_id,
                'IDIR', NEW.IDIR, 'role', NEW.role, 'status', NEW.status, 'response_note', NEW.response_note)));
END
");
$db->exec("
CREATE TRIGGER audit_scheduling_assign_del AFTER DELETE ON scheduling_assignments BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('scheduling_assignments.deleted', 'scheduling_assignments', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'scheduling_class_id', OLD.scheduling_class_id,
            'IDIR', OLD.IDIR, 'role', OLD.role, 'status', OLD.status));
END
");

echo "Seeding email template...\n";

$db->exec("
INSERT OR IGNORE INTO email_templates
    (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email)
VALUES
    ('scheduling-term-opened', 'scheduling.term_opened',
     'Scheduling — Confirm Your Assignments',
     'Sent to facilitators when a scheduling term is opened for confirmation.',
     'Action Required: Confirm Your Class Schedule — {{term_name}}',
     '<h2>Schedule Confirmation Needed</h2><p>The scheduling term <strong>{{term_name}}</strong> has been opened for confirmation.</p><p>Please review your tentative class assignments and confirm or decline each one:</p><p><a href=\"{{schedule_url}}\">View My Assignments</a></p>',
     'Schedule Confirmation Needed\n\nThe scheduling term \"{{term_name}}\" has been opened for confirmation.\n\nPlease review your assignments:\n{{schedule_url}}',
     'dynamic', 'Corporate.Learning.NoReply@gov.bc.ca')
");

echo "Done. Scheduling tables created.\n";
