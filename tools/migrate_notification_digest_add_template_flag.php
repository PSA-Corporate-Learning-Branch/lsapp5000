<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: add email_templates.allow_daily_digest, rebuild its audit
 * triggers to include the new column, expand email_log.status CHECK to
 * accept 'deferred', and seed the initial digest allowlist.
 *
 * Idempotent. Safe to re-run.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

// 1. Add the column if missing
$cols = $db->query("PRAGMA table_info(email_templates)")->fetchAll(PDO::FETCH_ASSOC);
$hasColumn = false;
foreach ($cols as $c) {
    if ($c['name'] === 'allow_daily_digest') {
        $hasColumn = true;
        break;
    }
}
if (!$hasColumn) {
    $db->exec("ALTER TABLE email_templates ADD COLUMN allow_daily_digest INTEGER NOT NULL DEFAULT 0");
    echo "  + added email_templates.allow_daily_digest\n";
} else {
    echo "  – email_templates.allow_daily_digest already present\n";
}

// 2. Rebuild email_templates audit triggers
$db->exec("DROP TRIGGER IF EXISTS audit_email_templates_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_email_templates_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_email_templates_del");

$db->exec(<<<'SQL'
CREATE TRIGGER audit_email_templates_ins AFTER INSERT ON email_templates BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('email_templates.inserted', 'email_templates', CAST(NEW.id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'slug', NEW.slug, 'event_trigger', NEW.event_trigger,
            'name', NEW.name, 'description', NEW.description, 'subject', NEW.subject,
            'recipient_type', NEW.recipient_type, 'from_email', NEW.from_email,
            'is_active', NEW.is_active, 'allow_daily_digest', NEW.allow_daily_digest));
END;
SQL);

$db->exec(<<<'SQL'
CREATE TRIGGER audit_email_templates_upd AFTER UPDATE ON email_templates BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('email_templates.updated', 'email_templates', CAST(NEW.id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'slug', OLD.slug, 'event_trigger', OLD.event_trigger,
                'name', OLD.name, 'description', OLD.description, 'subject', OLD.subject,
                'body_html', OLD.body_html, 'body_text', OLD.body_text,
                'recipient_type', OLD.recipient_type, 'from_email', OLD.from_email,
                'is_active', OLD.is_active, 'allow_daily_digest', OLD.allow_daily_digest),
            json_object('id', NEW.id, 'slug', NEW.slug, 'event_trigger', NEW.event_trigger,
                'name', NEW.name, 'description', NEW.description, 'subject', NEW.subject,
                'body_html', NEW.body_html, 'body_text', NEW.body_text,
                'recipient_type', NEW.recipient_type, 'from_email', NEW.from_email,
                'is_active', NEW.is_active, 'allow_daily_digest', NEW.allow_daily_digest)));
END;
SQL);

$db->exec(<<<'SQL'
CREATE TRIGGER audit_email_templates_del AFTER DELETE ON email_templates BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('email_templates.deleted', 'email_templates', CAST(OLD.id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'slug', OLD.slug, 'event_trigger', OLD.event_trigger,
            'name', OLD.name, 'description', OLD.description, 'subject', OLD.subject,
            'recipient_type', OLD.recipient_type, 'from_email', OLD.from_email,
            'is_active', OLD.is_active, 'allow_daily_digest', OLD.allow_daily_digest));
END;
SQL);
echo "  + rebuilt email_templates audit triggers\n";

// 3. Expand email_log.status CHECK to include 'deferred'.
// SQLite can't ALTER a CHECK constraint in place; rebuild the table.
$hasDeferred = false;
try {
    $db->exec("BEGIN");
    $db->exec("INSERT INTO email_log (status) VALUES ('deferred')");
    $db->exec("ROLLBACK");
    $hasDeferred = true;
} catch (\Throwable $e) {
    if ($db->inTransaction()) {
        $db->exec("ROLLBACK");
    }
}

if (!$hasDeferred) {
    $db->exec("BEGIN");
    $db->exec("ALTER TABLE email_log RENAME TO email_log_old");
    $db->exec(<<<'SQL'
CREATE TABLE email_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    template_id INTEGER,
    template_slug TEXT,
    event_trigger TEXT,
    recipients TEXT,
    subject TEXT,
    body_preview TEXT,
    status TEXT NOT NULL CHECK(status IN ('sent', 'failed', 'skipped', 'queued', 'deferred')),
    ches_tx_id TEXT,
    error_message TEXT,
    context_json TEXT,
    sent_by TEXT,
    sent_at DATETIME DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (template_id) REFERENCES email_templates(id)
)
SQL);
    $db->exec("INSERT INTO email_log SELECT * FROM email_log_old");
    $db->exec("DROP TABLE email_log_old");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_email_log_event ON email_log(event_trigger)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_email_log_status ON email_log(status)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_email_log_sent_at ON email_log(sent_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_email_log_template ON email_log(template_id)");
    $db->exec("COMMIT");
    echo "  + expanded email_log.status CHECK to include 'deferred'\n";
} else {
    echo "  – email_log.status already accepts 'deferred'\n";
}

// 4. Seed the initial allowlist
$stmt = $db->prepare("UPDATE email_templates SET allow_daily_digest = 1 WHERE slug = ?");
$seeded = 0;
foreach ([
    'course-change-comment',
    'course-change-progress',
    'course-change-closed',
    'course-updated-team-notify',
    'course-requested-team-notify',
] as $slug) {
    $stmt->execute([$slug]);
    if ($stmt->rowCount() > 0) {
        $seeded++;
        echo "  + marked $slug digest-eligible\n";
    }
}

echo "\nDone. Flagged $seeded template(s) as digest-eligible.\n";
