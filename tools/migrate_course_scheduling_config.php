<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: normalize course_scheduling_config.
 *
 * - Creates scheduling_frequencies lookup and seeds Weekly/Bi-weekly/Monthly.
 * - Creates course_scheduling_notes (historical parallel to courses_notes).
 * - Rebuilds course_scheduling_config with who_schedules_idir FK and frequency_id FK,
 *   dropping the old free-text who_schedules, frequency, and scheduling_notes columns.
 *   Existing non-empty scheduling_notes values are preserved by being moved into
 *   the new course_scheduling_notes table (created_by='migration').
 * - Adds audit triggers for all three tables.
 *
 * Idempotent: safe to re-run. Transactional.
 *
 * Usage:  php tools/migrate_course_scheduling_config.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register audit helper functions so triggers work in CLI context.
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

function tableExists(PDO $db, string $name): bool
{
    $stmt = $db->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name = ?");
    $stmt->execute([$name]);
    return (bool)$stmt->fetchColumn();
}

function tableColumns(PDO $db, string $name): array
{
    $cols = [];
    foreach ($db->query("PRAGMA table_info($name)") as $row) {
        $cols[] = $row['name'];
    }
    return $cols;
}

echo "== migrate_course_scheduling_config ==\n";

// FKs must be off for table rebuild.
$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

try {
    // 1. scheduling_frequencies lookup
    if (!tableExists($db, 'scheduling_frequencies')) {
        echo "Creating scheduling_frequencies...\n";
        $db->exec("
            CREATE TABLE scheduling_frequencies (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                label TEXT NOT NULL,
                recurrence_pattern TEXT NOT NULL
                    CHECK (recurrence_pattern IN ('daily','weekly','biweekly','monthly')),
                display_order INTEGER NOT NULL DEFAULT 0,
                is_active INTEGER NOT NULL DEFAULT 1,
                description TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                updated_at TEXT
            )
        ");

        $seed = $db->prepare("
            INSERT INTO scheduling_frequencies (slug, label, recurrence_pattern, display_order, description)
            VALUES (?, ?, ?, ?, ?)
        ");
        $seed->execute(['weekly',   'Weekly',    'weekly',   10, 'Once per week on the same weekday']);
        $seed->execute(['biweekly', 'Bi-weekly', 'biweekly', 20, 'Every other week on the same weekday']);
        $seed->execute(['monthly',  'Monthly',   'monthly',  30, 'Same week-of-month and weekday each month']);
    } else {
        echo "scheduling_frequencies already exists — skipping create.\n";
    }

    // 2. course_scheduling_notes
    if (!tableExists($db, 'course_scheduling_notes')) {
        echo "Creating course_scheduling_notes...\n";
        $db->exec("
            CREATE TABLE course_scheduling_notes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                CourseID TEXT NOT NULL,
                Note TEXT NOT NULL,
                created_by TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                updated_at TEXT,
                FOREIGN KEY (CourseID) REFERENCES courses(CourseID)
            )
        ");
        $db->exec("CREATE INDEX idx_course_scheduling_notes_courseid ON course_scheduling_notes(CourseID)");
    } else {
        echo "course_scheduling_notes already exists — skipping create.\n";
    }

    // 3. Rebuild course_scheduling_config if it still has the old shape.
    $needsRebuild = false;
    if (tableExists($db, 'course_scheduling_config')) {
        $cols = tableColumns($db, 'course_scheduling_config');
        if (in_array('who_schedules', $cols, true)
            || in_array('frequency', $cols, true)
            || in_array('scheduling_notes', $cols, true)
            || !in_array('who_schedules_idir', $cols, true)
            || !in_array('frequency_id', $cols, true)
        ) {
            $needsRebuild = true;
        }
    } else {
        $needsRebuild = true;
    }

    if ($needsRebuild) {
        echo "Rebuilding course_scheduling_config...\n";

        if (tableExists($db, 'course_scheduling_config')) {
            // Migrate legacy scheduling_notes into course_scheduling_notes.
            $cols = tableColumns($db, 'course_scheduling_config');
            if (in_array('scheduling_notes', $cols, true)) {
                $rows = $db->query("
                    SELECT CourseID, scheduling_notes FROM course_scheduling_config
                    WHERE scheduling_notes IS NOT NULL AND TRIM(scheduling_notes) <> ''
                ")->fetchAll(PDO::FETCH_ASSOC);

                if ($rows) {
                    $ins = $db->prepare("
                        INSERT INTO course_scheduling_notes (CourseID, Note, created_by)
                        VALUES (?, ?, 'migration')
                    ");
                    foreach ($rows as $r) {
                        $ins->execute([$r['CourseID'], $r['scheduling_notes']]);
                    }
                    echo "  migrated " . count($rows) . " legacy scheduling_notes value(s) into course_scheduling_notes\n";
                }
            }

            $db->exec("ALTER TABLE course_scheduling_config RENAME TO course_scheduling_config_old");
        }

        $db->exec("
            CREATE TABLE course_scheduling_config (
                CourseID TEXT PRIMARY KEY,
                who_schedules_idir TEXT,
                frequency_id INTEGER,
                webinar_platform TEXT,
                tech_support TEXT,
                facilitator_signup TEXT,
                updated_at TEXT,
                FOREIGN KEY (CourseID) REFERENCES courses(CourseID),
                FOREIGN KEY (who_schedules_idir) REFERENCES people(IDIR),
                FOREIGN KEY (frequency_id) REFERENCES scheduling_frequencies(id)
            )
        ");

        if (tableExists($db, 'course_scheduling_config_old')) {
            $oldCols = tableColumns($db, 'course_scheduling_config_old');
            $pick = function (string $name) use ($oldCols): string {
                return in_array($name, $oldCols, true) ? $name : 'NULL';
            };

            $copied = $db->exec("
                INSERT INTO course_scheduling_config
                    (CourseID, webinar_platform, tech_support, facilitator_signup, updated_at)
                SELECT CourseID,
                       " . $pick('webinar_platform') . ",
                       " . $pick('tech_support') . ",
                       " . $pick('facilitator_signup') . ",
                       " . $pick('updated_at') . "
                FROM course_scheduling_config_old
            ");
            echo "  carried over $copied config row(s)\n";

            $db->exec("DROP TABLE course_scheduling_config_old");
        }
    } else {
        echo "course_scheduling_config already has new shape — skipping rebuild.\n";
    }

    // 4. Audit triggers — drop any old versions and recreate so schema.sql and DB stay in lockstep.
    echo "Installing audit triggers...\n";

    $triggers = [
        'audit_scheduling_frequencies_ins', 'audit_scheduling_frequencies_upd', 'audit_scheduling_frequencies_del',
        'audit_course_scheduling_config_ins', 'audit_course_scheduling_config_upd', 'audit_course_scheduling_config_del',
        'audit_course_scheduling_notes_ins', 'audit_course_scheduling_notes_upd', 'audit_course_scheduling_notes_del',
    ];
    foreach ($triggers as $t) {
        $db->exec("DROP TRIGGER IF EXISTS $t");
    }

    $db->exec("
        CREATE TRIGGER audit_scheduling_frequencies_ins AFTER INSERT ON scheduling_frequencies BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('scheduling_frequencies.inserted', 'scheduling_frequencies', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
                json_object('id', NEW.id, 'slug', NEW.slug, 'label', NEW.label,
                    'recurrence_pattern', NEW.recurrence_pattern, 'display_order', NEW.display_order,
                    'is_active', NEW.is_active, 'description', NEW.description));
        END
    ");
    $db->exec("
        CREATE TRIGGER audit_scheduling_frequencies_upd AFTER UPDATE ON scheduling_frequencies BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
            VALUES ('scheduling_frequencies.updated', 'scheduling_frequencies', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
                audit_diff(
                    json_object('id', OLD.id, 'slug', OLD.slug, 'label', OLD.label,
                        'recurrence_pattern', OLD.recurrence_pattern, 'display_order', OLD.display_order,
                        'is_active', OLD.is_active, 'description', OLD.description),
                    json_object('id', NEW.id, 'slug', NEW.slug, 'label', NEW.label,
                        'recurrence_pattern', NEW.recurrence_pattern, 'display_order', NEW.display_order,
                        'is_active', NEW.is_active, 'description', NEW.description)));
        END
    ");
    $db->exec("
        CREATE TRIGGER audit_scheduling_frequencies_del AFTER DELETE ON scheduling_frequencies BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('scheduling_frequencies.deleted', 'scheduling_frequencies', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
                json_object('id', OLD.id, 'slug', OLD.slug, 'label', OLD.label,
                    'recurrence_pattern', OLD.recurrence_pattern));
        END
    ");

    $db->exec("
        CREATE TRIGGER audit_course_scheduling_config_ins AFTER INSERT ON course_scheduling_config BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('course_scheduling_config.inserted', 'course_scheduling_config', NEW.CourseID, 'insert', audit_actor(), audit_ip(),
                json_object('CourseID', NEW.CourseID, 'who_schedules_idir', NEW.who_schedules_idir,
                    'frequency_id', NEW.frequency_id, 'webinar_platform', NEW.webinar_platform,
                    'tech_support', NEW.tech_support, 'facilitator_signup', NEW.facilitator_signup));
        END
    ");
    $db->exec("
        CREATE TRIGGER audit_course_scheduling_config_upd AFTER UPDATE ON course_scheduling_config BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
            VALUES ('course_scheduling_config.updated', 'course_scheduling_config', NEW.CourseID, 'update', audit_actor(), audit_ip(),
                audit_diff(
                    json_object('CourseID', OLD.CourseID, 'who_schedules_idir', OLD.who_schedules_idir,
                        'frequency_id', OLD.frequency_id, 'webinar_platform', OLD.webinar_platform,
                        'tech_support', OLD.tech_support, 'facilitator_signup', OLD.facilitator_signup),
                    json_object('CourseID', NEW.CourseID, 'who_schedules_idir', NEW.who_schedules_idir,
                        'frequency_id', NEW.frequency_id, 'webinar_platform', NEW.webinar_platform,
                        'tech_support', NEW.tech_support, 'facilitator_signup', NEW.facilitator_signup)));
        END
    ");
    $db->exec("
        CREATE TRIGGER audit_course_scheduling_config_del AFTER DELETE ON course_scheduling_config BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('course_scheduling_config.deleted', 'course_scheduling_config', OLD.CourseID, 'delete', audit_actor(), audit_ip(),
                json_object('CourseID', OLD.CourseID, 'who_schedules_idir', OLD.who_schedules_idir,
                    'frequency_id', OLD.frequency_id, 'webinar_platform', OLD.webinar_platform,
                    'tech_support', OLD.tech_support, 'facilitator_signup', OLD.facilitator_signup));
        END
    ");

    $db->exec("
        CREATE TRIGGER audit_course_scheduling_notes_ins AFTER INSERT ON course_scheduling_notes BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('course_scheduling_notes.inserted', 'course_scheduling_notes', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
                json_object('id', NEW.id, 'CourseID', NEW.CourseID, 'Note', NEW.Note,
                    'created_by', NEW.created_by, 'created_at', NEW.created_at));
        END
    ");
    $db->exec("
        CREATE TRIGGER audit_course_scheduling_notes_upd AFTER UPDATE ON course_scheduling_notes BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
            VALUES ('course_scheduling_notes.updated', 'course_scheduling_notes', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
                audit_diff(
                    json_object('id', OLD.id, 'CourseID', OLD.CourseID, 'Note', OLD.Note,
                        'created_by', OLD.created_by, 'updated_at', OLD.updated_at),
                    json_object('id', NEW.id, 'CourseID', NEW.CourseID, 'Note', NEW.Note,
                        'created_by', NEW.created_by, 'updated_at', NEW.updated_at)));
        END
    ");
    $db->exec("
        CREATE TRIGGER audit_course_scheduling_notes_del AFTER DELETE ON course_scheduling_notes BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('course_scheduling_notes.deleted', 'course_scheduling_notes', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
                json_object('id', OLD.id, 'CourseID', OLD.CourseID, 'Note', OLD.Note,
                    'created_by', OLD.created_by, 'created_at', OLD.created_at));
        END
    ");

    // 5. FK integrity check — scoped to tables we touched so pre-existing
    // legacy violations elsewhere in the DB don't block the migration.
    foreach (['course_scheduling_config', 'course_scheduling_notes', 'scheduling_frequencies'] as $t) {
        $v = $db->query("PRAGMA foreign_key_check($t)")->fetchAll();
        if ($v) {
            throw new RuntimeException("Foreign key violations in $t after migration: " . json_encode($v));
        }
    }

    $db->commit();
    $db->exec('PRAGMA foreign_keys = ON');
    echo "Migration complete.\n";
} catch (\Throwable $e) {
    $db->rollBack();
    $db->exec('PRAGMA foreign_keys = ON');
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
