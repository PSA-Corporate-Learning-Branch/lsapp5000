<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: replace courses_links.created_by (IDIR text) with
 * created_by_id INTEGER FK to people(id).
 *
 * Tracking: #83 (database normalization cleanup). Parallel to what
 * courses_notes already did in an earlier phase. Deferred from PR #144
 * (courses junction snake_case) to keep that PR's blast radius small.
 *
 * Why nullable (not NOT NULL like courses_notes.created_by_id): some
 * legacy rows have non-IDIR markers in created_by (e.g. "csv-import",
 * "migration") that won't resolve to a person_id. Those rows are kept
 * with NULL created_by_id rather than dropped.
 *
 * Steps:
 *   1. ADD COLUMN created_by_id INTEGER REFERENCES people(id)
 *   2. Backfill from people via LOWER(idir) match
 *   3. Report unresolved rows (kept; created_by_id stays NULL)
 *   4. Drop the created_by text column
 *   5. Drop+recreate audit triggers with created_by_id in JSON payload
 *   6. Add idx_courses_links_created_by_id
 *
 * Run once: php tools/migrate_courses_links_created_by_id.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

$cols = array_column(
    $db->query("PRAGMA table_info(courses_links)")->fetchAll(PDO::FETCH_ASSOC),
    'name'
);
if (in_array('created_by_id', $cols, true) && !in_array('created_by', $cols, true)) {
    echo "courses_links.created_by_id already exists and created_by dropped; migration appears complete.\n";
    exit(0);
}

if (!in_array('created_by_id', $cols, true)) {
    echo "Adding courses_links.created_by_id INTEGER...\n";
    $db->exec("ALTER TABLE courses_links ADD COLUMN created_by_id INTEGER REFERENCES people(id)");
}

echo "Backfilling created_by_id from people via LOWER(idir)...\n";
$db->exec("
    UPDATE courses_links
    SET created_by_id = (SELECT p.id FROM people p WHERE LOWER(p.idir) = LOWER(courses_links.created_by))
    WHERE created_by_id IS NULL AND created_by IS NOT NULL
");

$total = (int)$db->query("SELECT COUNT(*) FROM courses_links")->fetchColumn();
$linked = (int)$db->query("SELECT COUNT(*) FROM courses_links WHERE created_by_id IS NOT NULL")->fetchColumn();
$unresolved = (int)$db->query("
    SELECT COUNT(*) FROM courses_links
    WHERE created_by_id IS NULL AND created_by IS NOT NULL AND created_by != ''
")->fetchColumn();
echo "  total: $total, linked to person: $linked, unresolved (will be NULL): $unresolved\n";

if ($unresolved > 0) {
    $samples = $db->query("
        SELECT DISTINCT created_by FROM courses_links
        WHERE created_by_id IS NULL AND created_by IS NOT NULL AND created_by != ''
        LIMIT 10
    ")->fetchAll(PDO::FETCH_COLUMN);
    echo "  sample unresolved created_by values: " . implode(', ', array_map('json_encode', $samples)) . "\n";
}

echo "Dropping audit triggers on courses_links...\n";
foreach (['ins', 'upd', 'del'] as $verb) {
    $db->exec("DROP TRIGGER IF EXISTS audit_courses_links_{$verb}");
}

echo "Dropping courses_links.created_by column...\n";
$db->exec("ALTER TABLE courses_links DROP COLUMN created_by");

echo "Adding idx_courses_links_created_by_id...\n";
$db->exec("CREATE INDEX IF NOT EXISTS idx_courses_links_created_by_id ON courses_links(created_by_id)");

echo "Recreating audit triggers...\n";
$db->exec("
CREATE TRIGGER audit_courses_links_ins AFTER INSERT ON courses_links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_links.inserted', 'courses_links', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'course_id', NEW.course_id, 'url', NEW.url, 'title', NEW.title,
            'description', NEW.description, 'created_by_id', NEW.created_by_id));
END
");
$db->exec("
CREATE TRIGGER audit_courses_links_upd AFTER UPDATE ON courses_links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_links.updated', 'courses_links', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'course_id', OLD.course_id, 'url', OLD.url, 'title', OLD.title,
                'description', OLD.description, 'sort_order', OLD.sort_order,
                'created_by_id', OLD.created_by_id),
            json_object('id', NEW.id, 'course_id', NEW.course_id, 'url', NEW.url, 'title', NEW.title,
                'description', NEW.description, 'sort_order', NEW.sort_order,
                'created_by_id', NEW.created_by_id)));
END
");
$db->exec("
CREATE TRIGGER audit_courses_links_del AFTER DELETE ON courses_links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_links.deleted', 'courses_links', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'course_id', OLD.course_id, 'url', OLD.url, 'title', OLD.title,
            'description', OLD.description, 'created_by_id', OLD.created_by_id));
END
");

echo "\nMigration complete. Final columns:\n";
$names = array_column(
    $db->query("PRAGMA table_info(courses_links)")->fetchAll(PDO::FETCH_ASSOC),
    'name'
);
echo "  " . implode(', ', $names) . "\n";
