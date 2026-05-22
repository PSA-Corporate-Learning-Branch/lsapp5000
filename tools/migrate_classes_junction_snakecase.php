<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase E.3 migration: snake_case the three classes junction/audit tables,
 * and convert their IDIR-TEXT person columns to FKs against people(id).
 *
 * Tracking: #83 (database normalization cleanup) — see
 * docs/assessments/overall-technical/database-normalization-review-addendum-2026-05-19.md
 *
 * Tables migrated:
 *   classes_changes — service-request log:
 *       ClassID -> class_id, CourseName -> course_name, StartDate -> start_date,
 *       City -> city, DateRequested -> date_requested, Status -> status,
 *       CompletedDate -> completed_date, Request -> request,
 *       RequestType -> request_type, Response -> response, Scheduled -> scheduled,
 *       RequestedBy (text IDIR) -> requested_by_person_id (FK to people.id),
 *       CompletedBy (text IDIR) -> completed_by_person_id (FK to people.id).
 *       creqID stays (PHP-generated text PK).
 *
 *   classes_notes — class-level notes:
 *       ClassID -> class_id, Date -> date, Note -> note,
 *       NotedBy (text IDIR) -> noted_by_person_id (FK to people.id).
 *       creqID stays.
 *
 *   classes_people — facilitator/assigned junction:
 *       ClassID -> class_id, Role -> role, Date -> date.
 *       person_id and ended_at already snake_case.
 *
 * SQLite >=3.25 RENAME COLUMN is used where the column type doesn't change.
 * The three IDIR-text -> FK conversions go through ADD COLUMN / UPDATE /
 * DROP COLUMN (>=3.35). We're on 3.43+. The composite PRIMARY KEY on
 * classes_people is updated automatically by RENAME COLUMN.
 *
 * Audit triggers and indexes are dropped before column work and recreated
 * with snake_case names/JSON keys at the end. Historical audit_log rows
 * written before this migration retain PascalCase JSON keys.
 *
 * Run once: php tools/migrate_classes_junction_snakecase.php
 */

require_once __DIR__ . '/../includes/db_connection.php';

// ---------------------------------------------------------------------------
// Idempotency: bail if the migration already ran.
// ---------------------------------------------------------------------------
$alreadyMigrated = $db->query(
    "SELECT 1 FROM pragma_table_info('classes_people') WHERE name='class_id'"
)->fetchColumn();
if ($alreadyMigrated) {
    echo "classes_people.class_id already exists; migration appears complete.\n";
    exit(0);
}

$db->beginTransaction();

try {
    echo "Dropping audit triggers on classes_changes, classes_notes, classes_people...\n";
    foreach (
        [
        'audit_classes_changes_ins', 'audit_classes_changes_upd', 'audit_classes_changes_del',
        'audit_classes_notes_ins', 'audit_classes_notes_upd', 'audit_classes_notes_del',
        'audit_classes_people_ins', 'audit_classes_people_upd', 'audit_classes_people_del',
        ] as $trig
    ) {
        $db->exec("DROP TRIGGER IF EXISTS $trig");
    }

    echo "Dropping classes_people / classes_changes / classes_notes indexes...\n";
    foreach (
        [
        'idx_classes_people_active', 'idx_classes_people_person_id', 'idx_classes_people_classid',
        'idx_classes_changes_classid', 'idx_classes_notes_classid',
        ] as $idx
    ) {
        $db->exec("DROP INDEX IF EXISTS $idx");
    }

    // -----------------------------------------------------------------------
    // classes_changes: rename + 2 FK conversions
    // -----------------------------------------------------------------------
    echo "Migrating classes_changes...\n";
    foreach (
        [
        'ClassID' => 'class_id',
        'CourseName' => 'course_name',
        'StartDate' => 'start_date',
        'City' => 'city',
        'DateRequested' => 'date_requested',
        'Status' => 'status',
        'CompletedDate' => 'completed_date',
        'Request' => 'request',
        'RequestType' => 'request_type',
        'Response' => 'response',
        'Scheduled' => 'scheduled',
        ] as $old => $new
    ) {
        $db->exec("ALTER TABLE classes_changes RENAME COLUMN \"$old\" TO \"$new\"");
    }
    $db->exec("ALTER TABLE classes_changes ADD COLUMN requested_by_person_id INTEGER REFERENCES people(id)");
    $db->exec("ALTER TABLE classes_changes ADD COLUMN completed_by_person_id INTEGER REFERENCES people(id)");
    $rbCount = $db->exec(
        "UPDATE classes_changes"
        . " SET requested_by_person_id = (SELECT id FROM people WHERE IDIR = RequestedBy COLLATE NOCASE)"
        . " WHERE RequestedBy IS NOT NULL AND RequestedBy != ''"
    );
    $cbCount = $db->exec(
        "UPDATE classes_changes"
        . " SET completed_by_person_id = (SELECT id FROM people WHERE IDIR = CompletedBy COLLATE NOCASE)"
        . " WHERE CompletedBy IS NOT NULL AND CompletedBy != ''"
    );
    echo "  RequestedBy backfilled: $rbCount rows\n";
    echo "  CompletedBy backfilled: $cbCount rows\n";
    $db->exec("ALTER TABLE classes_changes DROP COLUMN RequestedBy");
    $db->exec("ALTER TABLE classes_changes DROP COLUMN CompletedBy");

    // -----------------------------------------------------------------------
    // classes_notes: rename + 1 FK conversion
    // -----------------------------------------------------------------------
    echo "Migrating classes_notes...\n";
    foreach (
        [
        'ClassID' => 'class_id',
        'Date' => 'date',
        'Note' => 'note',
        ] as $old => $new
    ) {
        $db->exec("ALTER TABLE classes_notes RENAME COLUMN \"$old\" TO \"$new\"");
    }
    $db->exec("ALTER TABLE classes_notes ADD COLUMN noted_by_person_id INTEGER REFERENCES people(id)");
    $nbCount = $db->exec(
        "UPDATE classes_notes"
        . " SET noted_by_person_id = (SELECT id FROM people WHERE IDIR = NotedBy COLLATE NOCASE)"
        . " WHERE NotedBy IS NOT NULL AND NotedBy != ''"
    );
    echo "  NotedBy backfilled: $nbCount rows\n";
    $db->exec("ALTER TABLE classes_notes DROP COLUMN NotedBy");

    // -----------------------------------------------------------------------
    // classes_people: rename only (composite PK is auto-rewritten)
    // -----------------------------------------------------------------------
    echo "Migrating classes_people...\n";
    foreach (
        [
        'ClassID' => 'class_id',
        'Role' => 'role',
        'Date' => 'date',
        ] as $old => $new
    ) {
        $db->exec("ALTER TABLE classes_people RENAME COLUMN \"$old\" TO \"$new\"");
    }

    // -----------------------------------------------------------------------
    // Recreate indexes
    // -----------------------------------------------------------------------
    echo "Recreating indexes...\n";
    $db->exec("CREATE INDEX idx_classes_people_active ON classes_people(class_id, role) WHERE ended_at IS NULL");
    $db->exec("CREATE INDEX idx_classes_people_person_id ON classes_people(person_id)");
    $db->exec("CREATE INDEX idx_classes_people_classid ON classes_people(class_id)");
    $db->exec("CREATE INDEX idx_classes_changes_classid ON classes_changes(class_id)");
    $db->exec("CREATE INDEX idx_classes_notes_classid ON classes_notes(class_id)");

    // -----------------------------------------------------------------------
    // Recreate audit triggers with snake_case columns + JSON keys
    // -----------------------------------------------------------------------
    echo "Recreating audit triggers with snake_case JSON keys...\n";
    recreateClassesJunctionAuditTriggers($db);

    $db->commit();
    echo "\nDone.\n";
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}

function recreateClassesJunctionAuditTriggers(PDO $db): void
{
    // classes_changes
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_changes_ins AFTER INSERT ON classes_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_changes.inserted', 'classes_changes', NEW.creqID, 'insert', audit_actor(), audit_ip(),
        json_object('creqID', NEW.creqID, 'class_id', NEW.class_id, 'course_name', NEW.course_name,
            'start_date', NEW.start_date, 'city', NEW.city, 'date_requested', NEW.date_requested,
            'requested_by_person_id', NEW.requested_by_person_id, 'status', NEW.status,
            'completed_by_person_id', NEW.completed_by_person_id, 'completed_date', NEW.completed_date,
            'request', NEW.request, 'request_type', NEW.request_type, 'response', NEW.response,
            'scheduled', NEW.scheduled));
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_changes_upd AFTER UPDATE ON classes_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('classes_changes.updated', 'classes_changes', NEW.creqID, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('creqID', OLD.creqID, 'class_id', OLD.class_id, 'course_name', OLD.course_name,
                'start_date', OLD.start_date, 'city', OLD.city, 'date_requested', OLD.date_requested,
                'requested_by_person_id', OLD.requested_by_person_id, 'status', OLD.status,
                'completed_by_person_id', OLD.completed_by_person_id, 'completed_date', OLD.completed_date,
                'request', OLD.request, 'request_type', OLD.request_type, 'response', OLD.response,
                'scheduled', OLD.scheduled),
            json_object('creqID', NEW.creqID, 'class_id', NEW.class_id, 'course_name', NEW.course_name,
                'start_date', NEW.start_date, 'city', NEW.city, 'date_requested', NEW.date_requested,
                'requested_by_person_id', NEW.requested_by_person_id, 'status', NEW.status,
                'completed_by_person_id', NEW.completed_by_person_id, 'completed_date', NEW.completed_date,
                'request', NEW.request, 'request_type', NEW.request_type, 'response', NEW.response,
                'scheduled', NEW.scheduled)));
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_changes_del AFTER DELETE ON classes_changes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_changes.deleted', 'classes_changes', OLD.creqID, 'delete', audit_actor(), audit_ip(),
        json_object('creqID', OLD.creqID, 'class_id', OLD.class_id, 'course_name', OLD.course_name,
            'start_date', OLD.start_date, 'city', OLD.city, 'date_requested', OLD.date_requested,
            'requested_by_person_id', OLD.requested_by_person_id, 'status', OLD.status,
            'completed_by_person_id', OLD.completed_by_person_id, 'completed_date', OLD.completed_date,
            'request', OLD.request, 'request_type', OLD.request_type, 'response', OLD.response,
            'scheduled', OLD.scheduled));
END
SQL);

    // classes_notes
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_notes_ins AFTER INSERT ON classes_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_notes.inserted', 'classes_notes', NEW.creqID, 'insert', audit_actor(), audit_ip(),
        json_object('creqID', NEW.creqID, 'class_id', NEW.class_id, 'date', NEW.date,
            'noted_by_person_id', NEW.noted_by_person_id, 'note', NEW.note));
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_notes_upd AFTER UPDATE ON classes_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('classes_notes.updated', 'classes_notes', NEW.creqID, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('creqID', OLD.creqID, 'class_id', OLD.class_id, 'date', OLD.date,
                'noted_by_person_id', OLD.noted_by_person_id, 'note', OLD.note),
            json_object('creqID', NEW.creqID, 'class_id', NEW.class_id, 'date', NEW.date,
                'noted_by_person_id', NEW.noted_by_person_id, 'note', NEW.note)));
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_notes_del AFTER DELETE ON classes_notes BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_notes.deleted', 'classes_notes', OLD.creqID, 'delete', audit_actor(), audit_ip(),
        json_object('creqID', OLD.creqID, 'class_id', OLD.class_id, 'date', OLD.date,
            'noted_by_person_id', OLD.noted_by_person_id, 'note', OLD.note));
END
SQL);

    // classes_people (composite PK)
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_people_ins AFTER INSERT ON classes_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_people.inserted', 'classes_people', NEW.class_id || ':' || CAST(NEW.person_id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object('class_id', NEW.class_id, 'role', NEW.role, 'person_id', NEW.person_id,
            'date', NEW.date, 'ended_at', NEW.ended_at));
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_people_upd AFTER UPDATE ON classes_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('classes_people.updated', 'classes_people', NEW.class_id || ':' || CAST(NEW.person_id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('class_id', OLD.class_id, 'role', OLD.role, 'person_id', OLD.person_id,
                'date', OLD.date, 'ended_at', OLD.ended_at),
            json_object('class_id', NEW.class_id, 'role', NEW.role, 'person_id', NEW.person_id,
                'date', NEW.date, 'ended_at', NEW.ended_at)));
END
SQL);
    $db->exec(<<<'SQL'
CREATE TRIGGER audit_classes_people_del AFTER DELETE ON classes_people BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('classes_people.deleted', 'classes_people', OLD.class_id || ':' || CAST(OLD.person_id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object('class_id', OLD.class_id, 'role', OLD.role, 'person_id', OLD.person_id,
            'date', OLD.date, 'ended_at', OLD.ended_at));
END
SQL);
}
