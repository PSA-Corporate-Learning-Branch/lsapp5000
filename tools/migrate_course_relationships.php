<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Typed many-to-many course-to-course relationships.
 *
 *   - relationship_types  CRUD-managed taxonomy (seed: Prerequisite [directional],
 *                         Series [symmetric]). `name` is the outgoing label,
 *                         `inverse_name` the far-side label (null for symmetric).
 *   - courses_related_courses  directed pairwise junction referencing the type.
 *   - audit triggers for both (kept byte-for-byte in sync with database/schema.sql
 *     and tests/setup.sql — see the CLAUDE.md audit-trigger rule).
 *
 * Safe to re-run: tables are created only when absent (sqlite_master check),
 * indexes use IF NOT EXISTS, the triggers are dropped and recreated each run,
 * and the seed runs only when relationship_types is empty. (The seed therefore
 * re-adds the two defaults if every type has since been deleted.)
 *
 * Usage: php tools/migrate_course_relationships.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

echo "=== Course Relationships Migration ===\n\n";

// 1. relationship_types ------------------------------------------------------
$hasTypes = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='relationship_types'")->fetchColumn();
if (!$hasTypes) {
    $db->exec(<<<'SQL'
    CREATE TABLE relationship_types (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE,
        inverse_name TEXT,
        description TEXT,
        slug TEXT,
        directionality TEXT NOT NULL DEFAULT 'directional' CHECK(directionality IN ('directional', 'symmetric')),
        display_order INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT (datetime('now', 'localtime'))
    )
    SQL);
    echo "Created relationship_types.\n";
} else {
    echo "relationship_types already present.\n";
}

// Seed only when the table is empty, so a re-run never duplicates rows. (If an
// admin has since deleted every type, this re-adds the two defaults.)
if ((int)$db->query("SELECT COUNT(*) FROM relationship_types")->fetchColumn() === 0) {
    $db->exec("INSERT INTO relationship_types (name, inverse_name, description, slug, directionality, display_order) VALUES
        ('Prerequisite', 'Prerequisite for', 'A course that should be completed before this one.', 'prerequisite', 'directional', 10),
        ('Series', NULL, 'Courses that belong to the same series.', 'series', 'symmetric', 20)");
    echo "Seeded Prerequisite + Series.\n";
} else {
    echo "relationship_types already seeded — skipping seed.\n";
}

// 2. courses_related_courses -------------------------------------------------
$hasJunction = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='courses_related_courses'")->fetchColumn();
if (!$hasJunction) {
    $db->exec(<<<'SQL'
    CREATE TABLE courses_related_courses (
        course_id TEXT NOT NULL,
        related_course_id TEXT NOT NULL,
        relationship_type_id INTEGER NOT NULL,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        PRIMARY KEY (course_id, related_course_id, relationship_type_id),
        FOREIGN KEY (course_id) REFERENCES courses(course_id) ON DELETE CASCADE,
        FOREIGN KEY (related_course_id) REFERENCES courses(course_id) ON DELETE CASCADE,
        FOREIGN KEY (relationship_type_id) REFERENCES relationship_types(id) ON DELETE CASCADE,
        CHECK (course_id <> related_course_id)
    )
    SQL);
    echo "Created courses_related_courses.\n";
} else {
    echo "courses_related_courses already present.\n";
}
$db->exec("CREATE INDEX IF NOT EXISTS idx_courses_related_courses_related ON courses_related_courses(related_course_id)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_courses_related_courses_type ON courses_related_courses(relationship_type_id)");
echo "Indexes ensured.\n";

// 3. Audit triggers (drop + recreate, matching schema.sql verbatim) ----------
echo "Rebuilding audit triggers...\n";
foreach ([
    'audit_relationship_types_ins',
    'audit_relationship_types_upd',
    'audit_relationship_types_del',
    'audit_courses_related_courses_ins',
    'audit_courses_related_courses_del',
] as $trigger) {
    $db->exec("DROP TRIGGER IF EXISTS $trigger");
}

$db->exec(<<<'SQL'
CREATE TRIGGER audit_relationship_types_ins AFTER INSERT ON relationship_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('relationship_types.inserted', 'relationship_types', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'inverse_name', NEW.inverse_name, 'description', NEW.description, 'slug', NEW.slug, 'directionality', NEW.directionality, 'display_order', NEW.display_order));
END
SQL);
$db->exec(<<<'SQL'
CREATE TRIGGER audit_relationship_types_upd AFTER UPDATE ON relationship_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('relationship_types.updated', 'relationship_types', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'inverse_name', OLD.inverse_name, 'description', OLD.description, 'slug', OLD.slug, 'directionality', OLD.directionality, 'display_order', OLD.display_order),
            json_object('id', NEW.id, 'name', NEW.name, 'inverse_name', NEW.inverse_name, 'description', NEW.description, 'slug', NEW.slug, 'directionality', NEW.directionality, 'display_order', NEW.display_order)));
END
SQL);
$db->exec(<<<'SQL'
CREATE TRIGGER audit_relationship_types_del AFTER DELETE ON relationship_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('relationship_types.deleted', 'relationship_types', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name));
END
SQL);
$db->exec(<<<'SQL'
CREATE TRIGGER audit_courses_related_courses_ins AFTER INSERT ON courses_related_courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_related_courses.inserted', 'courses', NEW.course_id, 'insert', audit_actor(), audit_ip(),
        json_object('course_id', NEW.course_id, 'related_course_id', NEW.related_course_id, 'relationship_type_id', NEW.relationship_type_id));
END
SQL);
$db->exec(<<<'SQL'
CREATE TRIGGER audit_courses_related_courses_del AFTER DELETE ON courses_related_courses BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_related_courses.deleted', 'courses', OLD.course_id, 'delete', audit_actor(), audit_ip(),
        json_object('course_id', OLD.course_id, 'related_course_id', OLD.related_course_id, 'relationship_type_id', OLD.relationship_type_id));
END
SQL);
echo "Triggers rebuilt.\n";

echo "\nMigration complete.\n";
