<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create vacation/leave calendar tables.
 *
 * Run once:  php tools/migrate_vacation.php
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

echo "Creating vacation/leave tables...\n";

$db->exec("
CREATE TABLE IF NOT EXISTS leave_types (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    color TEXT NOT NULL DEFAULT '#0d6efd',
    counts_against_vacation INTEGER NOT NULL DEFAULT 0,
    active INTEGER NOT NULL DEFAULT 1,
    display_order INTEGER NOT NULL DEFAULT 0
)
");

$db->exec("
CREATE TABLE IF NOT EXISTS leave_entries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    person_idir TEXT NOT NULL,
    leave_type_id INTEGER NOT NULL,
    start_date TEXT NOT NULL,
    end_date TEXT NOT NULL,
    start_portion TEXT NOT NULL DEFAULT 'full'
        CHECK(start_portion IN ('full', 'am', 'pm')),
    end_portion TEXT NOT NULL DEFAULT 'full'
        CHECK(end_portion IN ('full', 'am', 'pm')),
    notes TEXT,
    source TEXT NOT NULL DEFAULT 'manual'
        CHECK(source IN ('manual', 'import')),
    created_by TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT,
    FOREIGN KEY (person_idir) REFERENCES people(IDIR),
    FOREIGN KEY (leave_type_id) REFERENCES leave_types(id),
    FOREIGN KEY (created_by) REFERENCES people(IDIR)
)
");

$db->exec("
CREATE TABLE IF NOT EXISTS holiday_calendar (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    date TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    active INTEGER NOT NULL DEFAULT 1
)
");

echo "Creating indexes...\n";

$db->exec("CREATE INDEX IF NOT EXISTS idx_leave_entries_person ON leave_entries(person_idir)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_leave_entries_dates ON leave_entries(start_date, end_date)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_leave_entries_type ON leave_entries(leave_type_id)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_holiday_calendar_date ON holiday_calendar(date)");

echo "Seeding leave types...\n";

$db->exec("
INSERT OR IGNORE INTO leave_types (code, name, color, counts_against_vacation, display_order) VALUES
    ('VAC',    'Vacation',                    '#0d6efd', 1, 1),
    ('EDO',    'EDO / Flex Day',              '#6f42c1', 0, 2),
    ('ETO',    'Earned Time Off',             '#20c997', 0, 3),
    ('OTH',    'Other Leave',                 '#6c757d', 0, 4),
    ('SUP',    'Supplemental Leave',          '#fd7e14', 0, 5),
    ('BILL66', 'Bill 66',                     '#e83e8c', 0, 6),
    ('MPA',    'Maternity/Parental/Adoption', '#dc3545', 0, 7),
    ('LWOP',   'Leave Without Pay',           '#495057', 0, 8)
");

echo "Seeding BC stat holidays (2025-2027)...\n";

$db->exec("
INSERT OR IGNORE INTO holiday_calendar (date, name) VALUES
    ('2025-01-01', 'New Year''s Day'),
    ('2025-02-17', 'Family Day'),
    ('2025-04-18', 'Good Friday'),
    ('2025-05-19', 'Victoria Day'),
    ('2025-07-01', 'Canada Day'),
    ('2025-08-04', 'BC Day'),
    ('2025-09-01', 'Labour Day'),
    ('2025-09-30', 'National Day for Truth and Reconciliation'),
    ('2025-10-13', 'Thanksgiving'),
    ('2025-11-11', 'Remembrance Day'),
    ('2025-12-25', 'Christmas Day'),
    ('2025-12-26', 'Boxing Day'),
    ('2026-01-01', 'New Year''s Day'),
    ('2026-02-16', 'Family Day'),
    ('2026-04-03', 'Good Friday'),
    ('2026-05-18', 'Victoria Day'),
    ('2026-07-01', 'Canada Day'),
    ('2026-08-03', 'BC Day'),
    ('2026-09-07', 'Labour Day'),
    ('2026-09-30', 'National Day for Truth and Reconciliation'),
    ('2026-10-12', 'Thanksgiving'),
    ('2026-11-11', 'Remembrance Day'),
    ('2026-12-25', 'Christmas Day'),
    ('2026-12-26', 'Boxing Day'),
    ('2027-01-01', 'New Year''s Day'),
    ('2027-02-15', 'Family Day'),
    ('2027-03-26', 'Good Friday'),
    ('2027-05-24', 'Victoria Day'),
    ('2027-07-01', 'Canada Day'),
    ('2027-08-02', 'BC Day'),
    ('2027-09-06', 'Labour Day'),
    ('2027-09-30', 'National Day for Truth and Reconciliation'),
    ('2027-10-11', 'Thanksgiving'),
    ('2027-11-11', 'Remembrance Day'),
    ('2027-12-25', 'Christmas Day'),
    ('2027-12-26', 'Boxing Day')
");

echo "Creating audit triggers...\n";

// Drop existing triggers first (safe to re-run)
foreach (['leave_types', 'leave_entries', 'holiday_calendar'] as $table) {
    $db->exec("DROP TRIGGER IF EXISTS audit_{$table}_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_{$table}_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_{$table}_del");
}

$db->exec("
CREATE TRIGGER audit_leave_types_ins AFTER INSERT ON leave_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('leave_types.inserted', 'leave_types', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'code', NEW.code, 'name', NEW.name, 'color', NEW.color,
            'counts_against_vacation', NEW.counts_against_vacation, 'active', NEW.active));
END
");
$db->exec("
CREATE TRIGGER audit_leave_types_upd AFTER UPDATE ON leave_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('leave_types.updated', 'leave_types', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'code', OLD.code, 'name', OLD.name, 'color', OLD.color,
                'counts_against_vacation', OLD.counts_against_vacation, 'active', OLD.active, 'display_order', OLD.display_order),
            json_object('id', NEW.id, 'code', NEW.code, 'name', NEW.name, 'color', NEW.color,
                'counts_against_vacation', NEW.counts_against_vacation, 'active', NEW.active, 'display_order', NEW.display_order)));
END
");
$db->exec("
CREATE TRIGGER audit_leave_types_del AFTER DELETE ON leave_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('leave_types.deleted', 'leave_types', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'code', OLD.code, 'name', OLD.name));
END
");

$db->exec("
CREATE TRIGGER audit_leave_entries_ins AFTER INSERT ON leave_entries BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('leave_entries.inserted', 'leave_entries', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'person_idir', NEW.person_idir, 'leave_type_id', NEW.leave_type_id,
            'start_date', NEW.start_date, 'end_date', NEW.end_date,
            'start_portion', NEW.start_portion, 'end_portion', NEW.end_portion,
            'source', NEW.source, 'created_by', NEW.created_by));
END
");
$db->exec("
CREATE TRIGGER audit_leave_entries_upd AFTER UPDATE ON leave_entries BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('leave_entries.updated', 'leave_entries', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'person_idir', OLD.person_idir, 'leave_type_id', OLD.leave_type_id,
                'start_date', OLD.start_date, 'end_date', OLD.end_date,
                'start_portion', OLD.start_portion, 'end_portion', OLD.end_portion,
                'notes', OLD.notes, 'source', OLD.source),
            json_object('id', NEW.id, 'person_idir', NEW.person_idir, 'leave_type_id', NEW.leave_type_id,
                'start_date', NEW.start_date, 'end_date', NEW.end_date,
                'start_portion', NEW.start_portion, 'end_portion', NEW.end_portion,
                'notes', NEW.notes, 'source', NEW.source)));
END
");
$db->exec("
CREATE TRIGGER audit_leave_entries_del AFTER DELETE ON leave_entries BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('leave_entries.deleted', 'leave_entries', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'person_idir', OLD.person_idir, 'leave_type_id', OLD.leave_type_id,
            'start_date', OLD.start_date, 'end_date', OLD.end_date));
END
");

$db->exec("
CREATE TRIGGER audit_holiday_calendar_ins AFTER INSERT ON holiday_calendar BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('holiday_calendar.inserted', 'holiday_calendar', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'date', NEW.date, 'name', NEW.name, 'active', NEW.active));
END
");
$db->exec("
CREATE TRIGGER audit_holiday_calendar_upd AFTER UPDATE ON holiday_calendar BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('holiday_calendar.updated', 'holiday_calendar', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'date', OLD.date, 'name', OLD.name, 'active', OLD.active),
            json_object('id', NEW.id, 'date', NEW.date, 'name', NEW.name, 'active', NEW.active)));
END
");
$db->exec("
CREATE TRIGGER audit_holiday_calendar_del AFTER DELETE ON holiday_calendar BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('holiday_calendar.deleted', 'holiday_calendar', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'date', OLD.date, 'name', OLD.name));
END
");

echo "Done. Vacation/leave tables created.\n";
