<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Move "who schedules" from course_scheduling_config to
 * courses_people with Role='Scheduler'.
 *
 * Steps:
 *   1. Seed the Scheduler role in course_team_roles (idempotent).
 *   2. Migrate existing who_schedules_idir values into courses_people rows.
 *   3. Drop who_schedules_idir column from course_scheduling_config
 *      (SQLite: rebuild table).
 *   4. Rebuild audit triggers for course_scheduling_config.
 *
 * Run once:  php tools/migrate_scheduler_role.php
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

function tableColumns(PDO $db, string $table): array
{
    $cols = [];
    foreach ($db->query("PRAGMA table_info($table)") as $r) {
        $cols[] = $r['name'];
    }
    return $cols;
}

// 1. Seed Scheduler role
echo "Seeding Scheduler role in course_team_roles...\n";
$exists = $db->query("SELECT 1 FROM course_team_roles WHERE name = 'Scheduler'")->fetchColumn();
if (!$exists) {
    $maxOrder = (int)$db->query("SELECT COALESCE(MAX(sort_order), 0) FROM course_team_roles")->fetchColumn();
    $db->prepare(
        "INSERT INTO course_team_roles (name, description, importance, sort_order) VALUES (?, ?, ?, ?)"
    )->execute([
        'Scheduler',
        'Owns the scheduling process for a course. Responsible for term planning, session placement, and facilitator coordination.',
        'recommended',
        $maxOrder + 1,
    ]);
    echo "  Scheduler role created.\n";
} else {
    echo "  Already exists.\n";
}

// 2. Migrate who_schedules_idir data into courses_people
$cols = tableColumns($db, 'course_scheduling_config');
if (!in_array('who_schedules_idir', $cols, true)) {
    echo "Column who_schedules_idir already removed — skipping migration.\n";
} else {
    echo "Migrating who_schedules_idir data to courses_people...\n";
    $rows = $db->query(
        "SELECT CourseID, who_schedules_idir FROM course_scheduling_config WHERE who_schedules_idir IS NOT NULL AND who_schedules_idir != ''"
    )->fetchAll();

    $migrated = 0;
    $insertStmt = $db->prepare(
        "INSERT OR IGNORE INTO courses_people (CourseID, IDIR, Role, Date) VALUES (?, ?, 'Scheduler', date('now'))"
    );
    foreach ($rows as $row) {
        $insertStmt->execute([$row['CourseID'], $row['who_schedules_idir']]);
        if ($db->prepare("SELECT changes()")->execute() && $db->query("SELECT changes()")->fetchColumn() > 0) {
            $migrated++;
        }
        echo "  {$row['CourseID']}: {$row['who_schedules_idir']}\n";
    }
    echo "  $migrated scheduler assignments created from " . count($rows) . " config rows.\n";

    // 3. Rebuild table without who_schedules_idir
    echo "Rebuilding course_scheduling_config without who_schedules_idir...\n";
    $db->beginTransaction();
    try {
        $db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_config_ins");
        $db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_config_upd");
        $db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_config_del");

        $db->exec("ALTER TABLE course_scheduling_config RENAME TO course_scheduling_config_old");
        $db->exec("
            CREATE TABLE course_scheduling_config (
                CourseID TEXT PRIMARY KEY,
                frequency_id INTEGER,
                webinar_platform TEXT,
                tech_support TEXT,
                facilitator_signup TEXT,
                updated_at TEXT,
                FOREIGN KEY (CourseID) REFERENCES courses(CourseID),
                FOREIGN KEY (frequency_id) REFERENCES scheduling_frequencies(id)
            )
        ");
        $db->exec("
            INSERT INTO course_scheduling_config (CourseID, frequency_id, webinar_platform, tech_support, facilitator_signup, updated_at)
            SELECT CourseID, frequency_id, webinar_platform, tech_support, facilitator_signup, updated_at
            FROM course_scheduling_config_old
        ");
        $db->exec("DROP TABLE course_scheduling_config_old");
        $db->commit();
        echo "  Table rebuilt.\n";
    } catch (\Throwable $e) {
        $db->rollBack();
        echo "  ERROR: " . $e->getMessage() . "\n";
        exit(1);
    }
}

// 4. Rebuild audit triggers
echo "Rebuilding audit triggers for course_scheduling_config...\n";
$db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_config_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_config_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_course_scheduling_config_del");

$db->exec("
    CREATE TRIGGER audit_course_scheduling_config_ins AFTER INSERT ON course_scheduling_config BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('course_scheduling_config.inserted', 'course_scheduling_config', NEW.CourseID, 'insert', audit_actor(), audit_ip(),
            json_object('CourseID', NEW.CourseID,
                'frequency_id', NEW.frequency_id, 'webinar_platform', NEW.webinar_platform,
                'tech_support', NEW.tech_support, 'facilitator_signup', NEW.facilitator_signup));
    END
");
$db->exec("
    CREATE TRIGGER audit_course_scheduling_config_upd AFTER UPDATE ON course_scheduling_config BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        VALUES ('course_scheduling_config.updated', 'course_scheduling_config', NEW.CourseID, 'update', audit_actor(), audit_ip(),
            audit_diff(
                json_object('CourseID', OLD.CourseID,
                    'frequency_id', OLD.frequency_id, 'webinar_platform', OLD.webinar_platform,
                    'tech_support', OLD.tech_support, 'facilitator_signup', OLD.facilitator_signup),
                json_object('CourseID', NEW.CourseID,
                    'frequency_id', NEW.frequency_id, 'webinar_platform', NEW.webinar_platform,
                    'tech_support', NEW.tech_support, 'facilitator_signup', NEW.facilitator_signup)));
    END
");
$db->exec("
    CREATE TRIGGER audit_course_scheduling_config_del AFTER DELETE ON course_scheduling_config BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('course_scheduling_config.deleted', 'course_scheduling_config', OLD.CourseID, 'delete', audit_actor(), audit_ip(),
            json_object('CourseID', OLD.CourseID,
                'frequency_id', OLD.frequency_id, 'webinar_platform', OLD.webinar_platform,
                'tech_support', OLD.tech_support, 'facilitator_signup', OLD.facilitator_signup));
    END
");

echo "Done.\n";
