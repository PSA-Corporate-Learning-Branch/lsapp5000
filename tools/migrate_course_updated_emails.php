<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: add email templates for course.updated event.
 *
 * Three templates:
 * 1. course-updated-team-notify  — dynamic recipients (course steward + developer)
 * 2. course-updated-confirmation — submitter (person who made the edit)
 * 3. course-updated-telemetry    — function (Telemetry Monitoring, id=36)
 *
 * Usage: php tools/migrate_course_updated_emails.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

$templates = [
    [
        'slug' => 'course-updated-team-notify',
        'event_trigger' => 'course.updated',
        'name' => 'Course Updated — Team Notification',
        'description' => 'Notifies the course steward and developer when a course is edited.',
        'subject' => 'Course Updated: {{course_name}}',
        'body_html' => '<h2>Course Updated</h2><p><strong>{{course_name}}</strong> has been updated by {{modified_by_name}}.</p><p><a href="{{course_url}}">View course</a></p>',
        'body_text' => "Course Updated\n\nCourse: {{course_name}}\nUpdated by: {{modified_by_name}}\n\nView: {{course_url}}",
        'recipient_type' => 'dynamic',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'course-updated-confirmation',
        'event_trigger' => 'course.updated',
        'name' => 'Course Updated — Editor Confirmation',
        'description' => 'Confirms to the person who edited a course that the changes were saved.',
        'subject' => 'Course Updated: {{course_name}}',
        'body_html' => '<h2>Course Updated</h2><p>Your changes to <strong>{{course_name}}</strong> have been saved.</p><p><a href="{{course_url}}">View course</a></p>',
        'body_text' => "Course Updated\n\nYour changes to {{course_name}} have been saved.\n\nView: {{course_url}}",
        'recipient_type' => 'submitter',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'course-updated-telemetry',
        'event_trigger' => 'course.updated',
        'name' => 'Course Updated — Telemetry Monitoring',
        'description' => 'Notifies the Telemetry Monitoring function when a course is edited.',
        'subject' => 'Course Updated: {{course_name}}',
        'body_html' => '<h2>Course Updated</h2><p><strong>{{course_name}}</strong> has been updated by {{modified_by_name}}.</p><p><a href="{{course_url}}">View course</a></p>',
        'body_text' => "Course Updated\n\nCourse: {{course_name}}\nUpdated by: {{modified_by_name}}\n\nView: {{course_url}}",
        'recipient_type' => 'function',
        'recipient_function_id' => 36,
    ],
];

$stmt = $db->prepare("
    INSERT OR IGNORE INTO email_templates
        (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, recipient_function_id, from_email)
    VALUES
        (:slug, :event_trigger, :name, :description, :subject, :body_html, :body_text, :recipient_type, :recipient_function_id, 'Corporate.Learning.NoReply@gov.bc.ca')
");

$count = 0;
foreach ($templates as $t) {
    $stmt->execute([
        ':slug' => $t['slug'],
        ':event_trigger' => $t['event_trigger'],
        ':name' => $t['name'],
        ':description' => $t['description'],
        ':subject' => $t['subject'],
        ':body_html' => $t['body_html'],
        ':body_text' => $t['body_text'],
        ':recipient_type' => $t['recipient_type'],
        ':recipient_function_id' => $t['recipient_function_id'],
    ]);
    if ($db->lastInsertId()) {
        $count++;
        echo "  ✓ {$t['slug']}\n";
    } else {
        echo "  – {$t['slug']} (already exists)\n";
    }
}

echo "\nDone. Inserted $count template(s).\n";
