<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

/**
 * Seed the page_feedback.closed email template on existing databases and
 * add it to the daily-digest allowlist. Idempotent — safe to rerun.
 */
function migratePageFeedbackClosedEmail(PDO $db): void
{
    $stmt = $db->prepare("
        INSERT OR IGNORE INTO email_templates
            (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email)
        VALUES
            (
                'page-feedback-closed-submitter',
                'page_feedback.closed',
                'Page Feedback Closed — Submitter Notification',
                'Notifies the person who submitted a piece of page feedback that it has been closed.',
                'Your feedback was closed: {{feedback_title}}',
                '<h2>Your feedback was closed</h2><p>Hi {{submitter_name}},</p><p>Your feedback on <strong>{{page_title}}</strong> has been closed by {{closed_by}}.</p><blockquote>{{feedback_title}}</blockquote><p><a href=\"{{view_url}}\">View the feedback thread</a></p>',
                'Your feedback was closed\n\nHi {{submitter_name}},\n\nYour feedback on \"{{page_title}}\" has been closed by {{closed_by}}.\n\n\"{{feedback_title}}\"\n\nView: {{view_url}}',
                'submitter',
                'Corporate.Learning.NoReply@gov.bc.ca'
            )
    ");
    $stmt->execute();

    $db->exec("UPDATE email_templates SET allow_daily_digest = 1 WHERE slug = 'page-feedback-closed-submitter'");
}

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    require_once __DIR__ . '/../includes/db_connection.php';
    migratePageFeedbackClosedEmail($db);
    echo "page_feedback.closed email template seeded.\n";
}
