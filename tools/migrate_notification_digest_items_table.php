<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: create notification_digest_items table and indexes.
 *
 * Idempotent. Safe to re-run.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

$db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS notification_digest_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    person_idir TEXT NOT NULL,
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
    FOREIGN KEY (person_idir) REFERENCES people(IDIR),
    FOREIGN KEY (template_id) REFERENCES email_templates(id)
)
SQL);

$db->exec("CREATE INDEX IF NOT EXISTS idx_notification_digest_items_pending
    ON notification_digest_items(status, digest_date, person_idir)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_notification_digest_items_person
    ON notification_digest_items(person_idir, digest_date)");

echo "  + notification_digest_items table and indexes ready\n";
echo "\nDone.\n";
