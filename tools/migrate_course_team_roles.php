<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create course_team_roles table and normalize existing role values.
 *
 * Run once:  php tools/migrate_course_team_roles.php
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

$tables = $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);

if (!in_array('course_team_roles', $tables)) {
    echo "Creating course_team_roles table...\n";
    $db->exec("
        CREATE TABLE course_team_roles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            description TEXT,
            importance TEXT NOT NULL DEFAULT 'optional',
            sort_order INTEGER DEFAULT 0
        )
    ");

    // Seed default roles
    $roles = [
        ['Course Steward', 'Primary owner responsible for the course lifecycle, content accuracy, and stakeholder communication.', 'required', 0],
        ['Developer', 'Designs and builds course content, learning activities, and assessments.', 'recommended', 1],
        ['Facilitator', 'Delivers and facilitates learning sessions for participants.', 'optional', 2],
        ['Instructor', 'Subject matter instructor for classroom or virtual delivery.', 'optional', 3],
        ['Subject Matter Expert', 'Provides domain expertise for content development and review.', 'optional', 4],
        ['Program Lead', 'Oversees the broader program or curriculum the course belongs to.', 'optional', 5],
    ];

    $stmt = $db->prepare("INSERT INTO course_team_roles (name, description, importance, sort_order) VALUES (?, ?, ?, ?)");
    foreach ($roles as $role) {
        $stmt->execute($role);
    }
    echo "Seeded " . count($roles) . " default roles.\n";
} else {
    echo "course_team_roles table already exists.\n";
}

// Create audit triggers
echo "Creating audit triggers...\n";

$db->exec("DROP TRIGGER IF EXISTS audit_course_team_roles_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_course_team_roles_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_course_team_roles_del");

$db->exec("
CREATE TRIGGER audit_course_team_roles_ins AFTER INSERT ON course_team_roles BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('course_team_roles.inserted', 'course_team_roles', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'importance', NEW.importance, 'sort_order', NEW.sort_order));
END
");
$db->exec("
CREATE TRIGGER audit_course_team_roles_upd AFTER UPDATE ON course_team_roles BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('course_team_roles.updated', 'course_team_roles', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description, 'importance', OLD.importance, 'sort_order', OLD.sort_order),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'importance', NEW.importance, 'sort_order', NEW.sort_order)));
END
");
$db->exec("
CREATE TRIGGER audit_course_team_roles_del AFTER DELETE ON course_team_roles BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('course_team_roles.deleted', 'course_team_roles', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description, 'importance', OLD.importance, 'sort_order', OLD.sort_order));
END
");

// Normalize existing courses_people.Role values
echo "\nNormalizing existing role values...\n";

$normalizations = [
    'steward' => 'Course Steward',
    'dev' => 'Developer',
    'Course Steward' => 'Course Steward',
    'Developer' => 'Developer',
];

$updateStmt = $db->prepare("UPDATE courses_people SET Role = ? WHERE Role = ?");
foreach ($normalizations as $old => $new) {
    if ($old !== $new) {
        $updateStmt->execute([$new, $old]);
        $count = $updateStmt->rowCount();
        if ($count > 0) {
            echo "  '$old' -> '$new': $count rows\n";
        }
    }
}

echo "\nMigration complete.\n";
