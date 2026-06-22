<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: seed the `course-sync-duplicate-detected` email template
 * (event_trigger `course.sync.duplicate_detected`, recipient_type `superusers`)
 * used by the ELM course sync's name-collision alert.
 *
 * Idempotent: `email_templates.slug` is UNIQUE and this checks first, so
 * re-running is a no-op. New installs get the row from database/schema.sql;
 * existing DBs would also pick it up automatically via
 * repairDefaultEmailTemplates() on the next email event — this migration just
 * makes the production deploy explicit and deterministic.
 */

require_once __DIR__ . '/../includes/config.php';

$db = new PDO('sqlite:' . DATABASE_PATH);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// email_templates carries audit triggers — register the functions they call
// before any INSERT, or the trigger fires "no such function: audit_actor".
$db->sqliteCreateFunction('audit_actor', fn () => 'migrate_add_course_sync_duplicate_template', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', fn (?string $oldJson, ?string $newJson): ?string => null, 2);

$exists = (int) $db->query(
    "SELECT COUNT(*) FROM email_templates WHERE slug = 'course-sync-duplicate-detected'"
)->fetchColumn();

if ($exists > 0) {
    echo "Template 'course-sync-duplicate-detected' already present — nothing to do.\n";
    exit(0);
}

$stmt = $db->prepare("
    INSERT INTO email_templates
        (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email)
    VALUES
        (:slug, :event_trigger, :name, :description, :subject, :body_html, :body_text, :recipient_type, :from_email)
");

$stmt->execute([
    ':slug' => 'course-sync-duplicate-detected',
    ':event_trigger' => 'course.sync.duplicate_detected',
    ':name' => 'ELM Course Sync — Duplicate Detected',
    ':description' => 'Alerts superusers when the ELM course sync finds a feed course that matches an existing LSApp course by name but not by Item Code, so no duplicate is created.',
    ':subject' => 'ELM Course Sync — {{count}} potential duplicate(s) detected',
    ':body_html' => '<h2>ELM Course Sync — Potential Duplicates</h2><p>{{count}} course(s) in the ELM feed matched an existing LSApp course by name but not by Item Code, so they were <strong>not</strong> created as duplicates.</p>{{collision_table}}<p><strong>To resolve:</strong> confirm each pair is the same course, then paste the ELM Item Code into the matching LSApp course. The next sync will update it in place.</p><p>Sync completed: {{sync_time}}</p>',
    ':body_text' => "ELM Course Sync — Potential Duplicates\n\n{{count}} course(s) in the ELM feed matched an existing LSApp course by name but not by Item Code, so they were NOT created as duplicates.\n\n{{collision_list}}\nTo resolve: paste the ELM Item Code into the matching LSApp course; the next sync will update it in place.\n\nSync completed: {{sync_time}}",
    ':recipient_type' => 'superusers',
    ':from_email' => 'Corporate.Learning.NoReply@gov.bc.ca',
]);

echo "Seeded email template 'course-sync-duplicate-detected'.\n";
