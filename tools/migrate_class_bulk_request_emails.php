<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: seed the two `class.bulk_requested` email templates used by
 * class-bulk-insert.php when a requestor submits new class dates.
 *
 *   - class-bulk-requested-confirmation  (recipient: submitter, active)
 *   - class-bulk-requested-lst           (recipient: function, INACTIVE / dormant)
 *
 * The LST notification is seeded inactive with no function group. To enable it,
 * open Settings → Email Templates, edit "Class Dates Requested — Learning Support
 * Team", choose a function group, and set it Active — no code change required.
 *
 * Idempotent: `email_templates.slug` is UNIQUE and each row is guarded with
 * INSERT OR IGNORE + a pre-check, so re-running is a no-op. New installs get the
 * rows from database/schema.sql; the requestor confirmation also self-heals via
 * repairDefaultEmailTemplates() — this migration makes the deploy explicit and
 * also lays down the dormant LST row (which is intentionally not a default).
 */

require_once __DIR__ . '/../includes/config.php';

$db = new PDO('sqlite:' . DATABASE_PATH);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// email_templates carries audit triggers — register the functions they call
// before any INSERT, or the trigger fires "no such function: audit_actor".
$db->sqliteCreateFunction('audit_actor', fn () => 'migrate_class_bulk_request_emails', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', fn (?string $oldJson, ?string $newJson): ?string => null, 2);

$templates = [
    [
        'slug' => 'class-bulk-requested-confirmation',
        'event_trigger' => 'class.bulk_requested',
        'name' => 'Class Dates Requested — Requestor Confirmation',
        'description' => 'Confirms to the requestor that their new class date request(s) were received and will be processed by the Learning Support Team.',
        'subject' => 'Class date request received: {{course_name}}',
        'body_html' => '<h2>Class date request received</h2><p>Hi {{requestor_name}},</p><p>Thank you — your request for <strong>{{request_count}} class date(s)</strong> for <strong>{{course_name}}</strong> has been received.</p>{{request_summary}}<p>The Learning Support Team (LST) will review and process your request. No further action is needed from you right now. You can view the course at any time:</p><p><a href="{{course_url}}">View the course</a></p><p>Submitted: {{submitted_at}}</p>',
        'body_text' => "Class date request received\n\nHi {{requestor_name}},\n\nThank you — your request for {{request_count}} class date(s) for \"{{course_name}}\" has been received.\n\n{{request_list}}\nThe Learning Support Team (LST) will review and process your request. No further action is needed from you right now.\n\nView the course: {{course_url}}\n\nSubmitted: {{submitted_at}}",
        'recipient_type' => 'submitter',
        'recipient_function_id' => null,
        'is_active' => 1,
    ],
    [
        'slug' => 'class-bulk-requested-lst',
        'event_trigger' => 'class.bulk_requested',
        'name' => 'Class Dates Requested — Learning Support Team',
        'description' => 'Dormant notification to the Learning Support Team when class dates are requested. Inactive until a function group is selected and the template is set Active on the email templates settings page.',
        'subject' => 'New class date request: {{course_name}} ({{request_count}})',
        'body_html' => '<h2>New class date request</h2><p><strong>{{requestor_name}}</strong> has requested <strong>{{request_count}} class date(s)</strong> for <strong>{{course_name}}</strong>.</p>{{request_summary}}<p><a href="{{course_url}}">Open the course</a></p><p>Submitted: {{submitted_at}}</p>',
        'body_text' => "New class date request\n\n{{requestor_name}} has requested {{request_count}} class date(s) for \"{{course_name}}\".\n\n{{request_list}}\nOpen the course: {{course_url}}\n\nSubmitted: {{submitted_at}}",
        'recipient_type' => 'function',
        'recipient_function_id' => null,
        'is_active' => 0,
    ],
];

$insert = $db->prepare("
    INSERT OR IGNORE INTO email_templates
        (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, recipient_function_id, from_email, is_active)
    VALUES
        (:slug, :event_trigger, :name, :description, :subject, :body_html, :body_text, :recipient_type, :recipient_function_id, :from_email, :is_active)
");

$seeded = 0;
foreach ($templates as $tpl) {
    $exists = (int) $db->query(
        "SELECT COUNT(*) FROM email_templates WHERE slug = " . $db->quote($tpl['slug'])
    )->fetchColumn();
    if ($exists > 0) {
        echo "Template '{$tpl['slug']}' already present — skipping.\n";
        continue;
    }
    $insert->execute([
        ':slug' => $tpl['slug'],
        ':event_trigger' => $tpl['event_trigger'],
        ':name' => $tpl['name'],
        ':description' => $tpl['description'],
        ':subject' => $tpl['subject'],
        ':body_html' => $tpl['body_html'],
        ':body_text' => $tpl['body_text'],
        ':recipient_type' => $tpl['recipient_type'],
        ':recipient_function_id' => $tpl['recipient_function_id'],
        ':from_email' => 'Corporate.Learning.NoReply@gov.bc.ca',
        ':is_active' => $tpl['is_active'],
    ]);
    echo "Seeded email template '{$tpl['slug']}'.\n";
    $seeded++;
}

echo "Done. Seeded {$seeded} new template(s).\n";
