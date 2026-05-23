<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: rename camelCase `creqID` PK to `id` on classes_changes and
 * classes_notes.
 *
 * Tracking: #83 (database normalization cleanup). Final small Phase E
 * cleanup — the earlier classes-junction migration (PR #135) intentionally
 * left these PKs camelCase to limit blast radius; this finishes the job.
 *
 * Both columns are TEXT (PHP-generated timestamp slugs like
 * "20190709-121608" and "agajdus-20190404-164715"), not INTEGER
 * AUTOINCREMENT, so this is a straight ALTER TABLE RENAME COLUMN.
 *
 * Audit triggers are dropped and recreated with `id` in the JSON payload.
 * Historical audit_log rows retain `creqID` keys.
 *
 * Run once: php tools/migrate_rename_creqid_to_id.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

// Idempotency check
$cols = array_column(
    $db->query("PRAGMA table_info(classes_changes)")->fetchAll(PDO::FETCH_ASSOC),
    'name'
);
if (in_array('id', $cols, true) && !in_array('creqID', $cols, true)) {
    echo "classes_changes.id already exists; migration appears complete.\n";
    exit(0);
}

echo "Dropping audit triggers on classes_changes, classes_notes...\n";
foreach (['classes_changes', 'classes_notes'] as $t) {
    foreach (['ins', 'upd', 'del'] as $verb) {
        $db->exec("DROP TRIGGER IF EXISTS audit_{$t}_{$verb}");
    }
}

echo "Renaming creqID -> id on classes_changes...\n";
$db->exec('ALTER TABLE classes_changes RENAME COLUMN "creqID" TO "id"');

echo "Renaming creqID -> id on classes_notes...\n";
$db->exec('ALTER TABLE classes_notes RENAME COLUMN "creqID" TO "id"');

echo "Recreating audit triggers (snake_case JSON keys)...\n";

// classes_changes
$db->exec("
CREATE TRIGGER audit_classes_changes_ins AFTER INSERT ON classes_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_changes.inserted', 'classes_changes', NEW.id, 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'class_id', NEW.class_id, 'course_name', NEW.course_name,
            'start_date', NEW.start_date, 'city', NEW.city, 'date_requested', NEW.date_requested,
            'requested_by_person_id', NEW.requested_by_person_id, 'status', NEW.status,
            'completed_by_person_id', NEW.completed_by_person_id, 'completed_date', NEW.completed_date,
            'request', NEW.request, 'request_type', NEW.request_type, 'response', NEW.response,
            'scheduled', NEW.scheduled));
END
");
$db->exec("
CREATE TRIGGER audit_classes_changes_upd AFTER UPDATE ON classes_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('classes_changes.updated', 'classes_changes', NEW.id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'class_id', OLD.class_id, 'course_name', OLD.course_name,
                'start_date', OLD.start_date, 'city', OLD.city, 'date_requested', OLD.date_requested,
                'requested_by_person_id', OLD.requested_by_person_id, 'status', OLD.status,
                'completed_by_person_id', OLD.completed_by_person_id, 'completed_date', OLD.completed_date,
                'request', OLD.request, 'request_type', OLD.request_type, 'response', OLD.response,
                'scheduled', OLD.scheduled),
            json_object('id', NEW.id, 'class_id', NEW.class_id, 'course_name', NEW.course_name,
                'start_date', NEW.start_date, 'city', NEW.city, 'date_requested', NEW.date_requested,
                'requested_by_person_id', NEW.requested_by_person_id, 'status', NEW.status,
                'completed_by_person_id', NEW.completed_by_person_id, 'completed_date', NEW.completed_date,
                'request', NEW.request, 'request_type', NEW.request_type, 'response', NEW.response,
                'scheduled', NEW.scheduled)));
END
");
$db->exec("
CREATE TRIGGER audit_classes_changes_del AFTER DELETE ON classes_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_changes.deleted', 'classes_changes', OLD.id, 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'class_id', OLD.class_id, 'course_name', OLD.course_name,
            'start_date', OLD.start_date, 'city', OLD.city, 'date_requested', OLD.date_requested,
            'requested_by_person_id', OLD.requested_by_person_id, 'status', OLD.status,
            'completed_by_person_id', OLD.completed_by_person_id, 'completed_date', OLD.completed_date,
            'request', OLD.request, 'request_type', OLD.request_type, 'response', OLD.response,
            'scheduled', OLD.scheduled));
END
");

// classes_notes
$db->exec("
CREATE TRIGGER audit_classes_notes_ins AFTER INSERT ON classes_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_notes.inserted', 'classes_notes', NEW.id, 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'class_id', NEW.class_id, 'date', NEW.date,
            'noted_by_person_id', NEW.noted_by_person_id, 'note', NEW.note));
END
");
$db->exec("
CREATE TRIGGER audit_classes_notes_upd AFTER UPDATE ON classes_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('classes_notes.updated', 'classes_notes', NEW.id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'class_id', OLD.class_id, 'date', OLD.date,
                'noted_by_person_id', OLD.noted_by_person_id, 'note', OLD.note),
            json_object('id', NEW.id, 'class_id', NEW.class_id, 'date', NEW.date,
                'noted_by_person_id', NEW.noted_by_person_id, 'note', NEW.note)));
END
");
$db->exec("
CREATE TRIGGER audit_classes_notes_del AFTER DELETE ON classes_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_notes.deleted', 'classes_notes', OLD.id, 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'class_id', OLD.class_id, 'date', OLD.date,
            'noted_by_person_id', OLD.noted_by_person_id, 'note', OLD.note));
END
");

echo "\nMigration complete. Verification:\n";
foreach (['classes_changes', 'classes_notes'] as $t) {
    $names = array_column(
        $db->query("PRAGMA table_info($t)")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
    echo "  $t columns: " . implode(', ', $names) . "\n";
}
