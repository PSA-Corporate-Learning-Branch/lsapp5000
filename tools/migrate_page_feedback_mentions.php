<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

/**
 * Add the page_feedback_comment_mentions table, audit triggers, the
 * page-feedback-mention email template, and the daily-digest allowlist
 * entry to existing databases. Idempotent — safe to rerun.
 */
function migratePageFeedbackMentions(PDO $db): void
{
    $db->exec("
        CREATE TABLE IF NOT EXISTS page_feedback_comment_mentions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            comment_id INTEGER NOT NULL,
            mentioned_idir TEXT NOT NULL,
            notified_at TEXT,
            skip_reason TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            UNIQUE (comment_id, mentioned_idir),
            FOREIGN KEY (comment_id) REFERENCES page_feedback_comments(id) ON DELETE CASCADE
        )
    ");
    $db->exec("
        CREATE INDEX IF NOT EXISTS idx_page_feedback_comment_mentions_idir
            ON page_feedback_comment_mentions(mentioned_idir)
    ");

    // Drop/recreate triggers — schema.sql is the source of truth.
    foreach (['ins', 'upd', 'del'] as $op) {
        $db->exec("DROP TRIGGER IF EXISTS audit_page_feedback_comment_mentions_$op");
    }

    $db->exec("
        CREATE TRIGGER audit_page_feedback_comment_mentions_ins AFTER INSERT ON page_feedback_comment_mentions BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('page_feedback_comment_mentions.inserted', 'page_feedback_comment_mentions', CAST(NEW.id AS TEXT), 'insert',
                audit_actor(), audit_ip(),
                json_object(
                    'id', NEW.id, 'comment_id', NEW.comment_id, 'mentioned_idir', NEW.mentioned_idir,
                    'notified_at', NEW.notified_at, 'skip_reason', NEW.skip_reason
                ));
        END
    ");
    $db->exec("
        CREATE TRIGGER audit_page_feedback_comment_mentions_upd AFTER UPDATE ON page_feedback_comment_mentions BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
            VALUES ('page_feedback_comment_mentions.updated', 'page_feedback_comment_mentions', CAST(NEW.id AS TEXT), 'update',
                audit_actor(), audit_ip(),
                audit_diff(
                    json_object(
                        'comment_id', OLD.comment_id, 'mentioned_idir', OLD.mentioned_idir,
                        'notified_at', OLD.notified_at, 'skip_reason', OLD.skip_reason
                    ),
                    json_object(
                        'comment_id', NEW.comment_id, 'mentioned_idir', NEW.mentioned_idir,
                        'notified_at', NEW.notified_at, 'skip_reason', NEW.skip_reason
                    )));
        END
    ");
    $db->exec("
        CREATE TRIGGER audit_page_feedback_comment_mentions_del AFTER DELETE ON page_feedback_comment_mentions BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('page_feedback_comment_mentions.deleted', 'page_feedback_comment_mentions', CAST(OLD.id AS TEXT), 'delete',
                audit_actor(), audit_ip(),
                json_object(
                    'id', OLD.id, 'comment_id', OLD.comment_id, 'mentioned_idir', OLD.mentioned_idir
                ));
        END
    ");

    $stmt = $db->prepare("
        INSERT OR IGNORE INTO email_templates
            (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email)
        VALUES
            (
                'page-feedback-mention',
                'page_feedback.mentioned',
                'Page Feedback — Mention Notification',
                'Notifies a person when they are @mentioned in a page feedback comment.',
                '{{commenter_name}} mentioned you in feedback: {{feedback_title}}',
                '<h2>You were mentioned in feedback</h2><p>Hi {{mentioned_name}},</p><p><strong>{{commenter_name}}</strong> mentioned you in a feedback thread on <em>{{feedback_title}}</em>.</p><p>Their comment:</p><blockquote>{{comment_preview}}</blockquote><p><a href=\"{{view_url}}\">View the feedback thread</a></p>',
                'You were mentioned in feedback\n\nHi {{mentioned_name}},\n\n{{commenter_name}} mentioned you in a feedback thread on \"{{feedback_title}}\".\n\nTheir comment:\n\n\"{{comment_preview}}\"\n\nView: {{view_url}}',
                'dynamic',
                'Corporate.Learning.NoReply@gov.bc.ca'
            )
    ");
    $stmt->execute();

    $db->exec("UPDATE email_templates SET allow_daily_digest = 1 WHERE slug = 'page-feedback-mention'");
}

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    require_once __DIR__ . '/../includes/db_connection.php';
    migratePageFeedbackMentions($db);
    echo "page_feedback_comment_mentions table + page-feedback-mention template installed.\n";
}
