<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Phase 4 migration (issue #78): drop notification_digest_items.person_idir.
 *
 * Rebuilds the table to drop the legacy person_idir TEXT column, make
 * person_id NOT NULL, and replace the IDIR-keyed indexes with id-keyed
 * equivalents.
 *
 * No audit triggers exist on this table.
 *
 * Idempotent. Safe to re-run.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$cols = array_column($db->query("PRAGMA table_info(notification_digest_items)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('person_idir', $cols, true)) {
    echo "notification_digest_items.person_idir already dropped — nothing to do.\n";
    exit(0);
}
if (!in_array('person_id', $cols, true)) {
    echo "notification_digest_items.person_id missing — run migrate_notification_digest_items_person_id.php first.\n";
    exit(1);
}

$orphans = (int)$db->query(
    "SELECT COUNT(*) FROM notification_digest_items WHERE person_id IS NULL"
)->fetchColumn();
if ($orphans > 0) {
    echo "ABORT: $orphans notification_digest_items row(s) have NULL person_id.\n";
    echo "Run tools/phase4_preflight.php and resolve orphans first.\n";
    exit(1);
}

echo "Rebuilding notification_digest_items (drop person_idir, person_id NOT NULL)...\n";

$db->exec('PRAGMA foreign_keys = OFF');
$db->beginTransaction();

$db->exec("DROP INDEX IF EXISTS idx_notification_digest_items_pending");
$db->exec("DROP INDEX IF EXISTS idx_notification_digest_items_person");
$db->exec("DROP INDEX IF EXISTS idx_notification_digest_items_person_id");

$db->exec("
    CREATE TABLE notification_digest_items_new (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        person_id INTEGER NOT NULL REFERENCES people(id),
        recipient_email TEXT NOT NULL,
        template_id INTEGER,
        template_slug TEXT NOT NULL,
        event_trigger TEXT NOT NULL,
        source_subject TEXT NOT NULL,
        source_body_text TEXT,
        source_body_html TEXT,
        context_json TEXT,
        digest_date TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'pending'
            CHECK(status IN ('pending', 'batched', 'skipped', 'failed')),
        email_queue_id INTEGER,
        batched_at TEXT,
        last_error TEXT,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        FOREIGN KEY (template_id) REFERENCES email_templates(id)
    )
");

$db->exec("
    INSERT INTO notification_digest_items_new
        (id, person_id, recipient_email, template_id, template_slug, event_trigger,
         source_subject, source_body_text, source_body_html, context_json,
         digest_date, status, email_queue_id, batched_at, last_error, created_at)
    SELECT id, person_id, recipient_email, template_id, template_slug, event_trigger,
           source_subject, source_body_text, source_body_html, context_json,
           digest_date, status, email_queue_id, batched_at, last_error, created_at
    FROM notification_digest_items
");

$db->exec("DROP TABLE notification_digest_items");
$db->exec("ALTER TABLE notification_digest_items_new RENAME TO notification_digest_items");

$db->exec("CREATE INDEX idx_notification_digest_items_person_id ON notification_digest_items(person_id)");
$db->exec("CREATE INDEX idx_notification_digest_items_pending
           ON notification_digest_items(status, digest_date, person_id)");
$db->exec("CREATE INDEX idx_notification_digest_items_person
           ON notification_digest_items(person_id, digest_date)");

$db->commit();
$db->exec('PRAGMA foreign_keys = ON');

$total = (int)$db->query("SELECT COUNT(*) FROM notification_digest_items")->fetchColumn();
echo "  notification_digest_items rebuilt. Total rows: $total\n";
echo "Done.\n";
