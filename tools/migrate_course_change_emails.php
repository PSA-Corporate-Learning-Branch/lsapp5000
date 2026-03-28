<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Seed email templates for course change request lifecycle events.
 *
 * Run once:  php tools/migrate_course_change_emails.php
 *
 * Creates templates for: created (pool + assignee + confirmation),
 * assigned, progress, comment, closed.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

echo "Course Change Email Templates Migration\n";
echo str_repeat('-', 40) . "\n";

// Find the "Course Update Developer Pool" function ID
$poolFunctionId = null;
try {
    $stmt = $db->prepare("SELECT id FROM functions WHERE name LIKE '%Course Update%Developer%' OR name LIKE '%Developer Pool%' LIMIT 1");
    $stmt->execute();
    $poolFunctionId = $stmt->fetchColumn();
    if ($poolFunctionId) {
        echo "Found Developer Pool function: id=$poolFunctionId\n";
    } else {
        echo "WARNING: 'Course Update Developer Pool' function not found. Pool template will fall back to superusers.\n";
    }
} catch (PDOException) {
    echo "WARNING: Could not query functions table.\n";
}

$viewUrl = '{{view_url}}';

$templates = [
    [
        'slug' => 'course-change-created-pool',
        'event_trigger' => 'course.change.created',
        'name' => 'Course Change Created — Developer Pool',
        'description' => 'Notifies the developer pool when a new course change request is created.',
        'subject' => 'New Course Change Request: {{course_name}} ({{category}})',
        'body_html' => "<h2>New Course Change Request</h2><p>A new <strong>{{category}}</strong> request has been created for <strong>{{course_name}}</strong>.</p><p><strong>Scope:</strong> {{scope}}<br><strong>Created by:</strong> {{creator_name}}</p><p>{{description_preview}}</p><p><a href=\"$viewUrl\">View Request {{changeid}}</a></p>",
        'body_text' => "New Course Change Request\n\nCategory: {{category}}\nCourse: {{course_name}}\nScope: {{scope}}\nCreated by: {{creator_name}}\n\n{{description_preview}}\n\nView: $viewUrl",
        'recipient_type' => $poolFunctionId ? 'function' : 'superusers',
        'recipient_function_id' => $poolFunctionId,
    ],
    [
        'slug' => 'course-change-created-assignee',
        'event_trigger' => 'course.change.created',
        'name' => 'Course Change Created — Assignee Notification',
        'description' => 'Notifies the assigned person when a course change request is created and assigned to them.',
        'subject' => 'Course Change Assigned to You: {{course_name}} ({{category}})',
        'body_html' => "<h2>Course Change Request Assigned to You</h2><p>A <strong>{{category}}</strong> request for <strong>{{course_name}}</strong> has been assigned to you by {{creator_name}}.</p><p><strong>Scope:</strong> {{scope}}</p><p>{{description_preview}}</p><p><a href=\"$viewUrl\">View Request {{changeid}}</a></p>",
        'body_text' => "Course Change Request Assigned to You\n\nCategory: {{category}}\nCourse: {{course_name}}\nScope: {{scope}}\nAssigned by: {{creator_name}}\n\n{{description_preview}}\n\nView: $viewUrl",
        'recipient_type' => 'dynamic',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'course-change-created-confirmation',
        'event_trigger' => 'course.change.created',
        'name' => 'Course Change Created — Submitter Confirmation',
        'description' => 'Confirms receipt of a course change request to the person who created it.',
        'subject' => 'Your Course Change Request Has Been Created: {{changeid}}',
        'body_html' => "<h2>Change Request Created</h2><p>Your <strong>{{category}}</strong> request for <strong>{{course_name}}</strong> has been submitted.</p><p><strong>Request ID:</strong> {{changeid}}<br><strong>Scope:</strong> {{scope}}</p><p><a href=\"$viewUrl\">View your request</a></p>",
        'body_text' => "Change Request Created\n\nYour {{category}} request for {{course_name}} has been submitted.\n\nRequest ID: {{changeid}}\nScope: {{scope}}\n\nView: $viewUrl",
        'recipient_type' => 'submitter',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'course-change-assigned',
        'event_trigger' => 'course.change.assigned',
        'name' => 'Course Change Assigned',
        'description' => 'Notifies a person when a course change request is assigned or reassigned to them.',
        'subject' => 'Course Change Assigned to You: {{course_name}} ({{changeid}})',
        'body_html' => "<h2>Course Change Request Assigned</h2><p>Request <strong>{{changeid}}</strong> for <strong>{{course_name}}</strong> has been assigned to you.</p><p><strong>Category:</strong> {{category}}<br><strong>Scope:</strong> {{scope}}</p><p><a href=\"$viewUrl\">View Request</a></p>",
        'body_text' => "Course Change Request Assigned\n\nRequest {{changeid}} for {{course_name}} has been assigned to you.\n\nCategory: {{category}}\nScope: {{scope}}\n\nView: $viewUrl",
        'recipient_type' => 'dynamic',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'course-change-progress',
        'event_trigger' => 'course.change.progress',
        'name' => 'Course Change Progress Update',
        'description' => 'Notifies involved parties when a course change request progress is updated.',
        'subject' => 'Course Change Update: {{course_name}} — {{progress}}',
        'body_html' => "<h2>Change Request Status Update</h2><p>Request <strong>{{changeid}}</strong> for <strong>{{course_name}}</strong> has been updated.</p><p><strong>New status:</strong> {{progress}}</p><p><a href=\"$viewUrl\">View Request</a></p>",
        'body_text' => "Change Request Status Update\n\nRequest {{changeid}} for {{course_name}} is now: {{progress}}\n\nView: $viewUrl",
        'recipient_type' => 'dynamic',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'course-change-comment',
        'event_trigger' => 'course.change.comment',
        'name' => 'Course Change Comment Added',
        'description' => 'Notifies involved parties when a comment is added to a course change request.',
        'subject' => 'New Comment on Course Change: {{course_name}} ({{changeid}})',
        'body_html' => "<h2>New Comment</h2><p><strong>{{commenter_name}}</strong> commented on request <strong>{{changeid}}</strong> for <strong>{{course_name}}</strong>:</p><blockquote>{{comment_preview}}</blockquote><p><a href=\"$viewUrl\">View Full Discussion</a></p>",
        'body_text' => "New Comment on Course Change Request\n\n{{commenter_name}} commented on {{changeid}} for {{course_name}}:\n\n{{comment_preview}}\n\nView: $viewUrl",
        'recipient_type' => 'dynamic',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'course-change-closed',
        'event_trigger' => 'course.change.closed',
        'name' => 'Course Change Closed',
        'description' => 'Notifies the creator when their course change request is closed.',
        'subject' => 'Course Change Request Closed: {{course_name}} ({{changeid}})',
        'body_html' => "<h2>Change Request Closed</h2><p>Request <strong>{{changeid}}</strong> for <strong>{{course_name}}</strong> has been closed.</p><p><a href=\"$viewUrl\">View Request</a></p>",
        'body_text' => "Change Request Closed\n\nRequest {{changeid}} for {{course_name}} has been closed.\n\nView: $viewUrl",
        'recipient_type' => 'dynamic',
        'recipient_function_id' => null,
    ],
];

$insertStmt = $db->prepare("
    INSERT OR IGNORE INTO email_templates (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, recipient_function_id, from_email)
    VALUES (:slug, :trigger, :name, :desc, :subject, :html, :text, :type, :func_id, 'Corporate.Learning.NoReply@gov.bc.ca')
");

$inserted = 0;
foreach ($templates as $tpl) {
    $insertStmt->execute([
        ':slug' => $tpl['slug'],
        ':trigger' => $tpl['event_trigger'],
        ':name' => $tpl['name'],
        ':desc' => $tpl['description'],
        ':subject' => $tpl['subject'],
        ':html' => $tpl['body_html'],
        ':text' => $tpl['body_text'],
        ':type' => $tpl['recipient_type'],
        ':func_id' => $tpl['recipient_function_id'],
    ]);
    if ($insertStmt->rowCount() > 0) {
        echo "  Created: {$tpl['slug']}\n";
        $inserted++;
    } else {
        echo "  Exists:  {$tpl['slug']}\n";
    }
}

echo "\n$inserted new template(s) created.\n";
echo "Migration complete.\n";
