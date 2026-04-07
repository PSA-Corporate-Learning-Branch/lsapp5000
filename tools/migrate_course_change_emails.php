<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Seed email templates for course requests and course change requests.
 *
 * Events covered:
 *   course.requested        — new course service request submitted
 *   course.requested.team   — notify assigned team members of a new course request
 *   course.change.created   — course change request created
 *   course.change.comment   — new comment on a course change request
 *   course.change.assigned  — course change request claimed/assigned
 *   course.change.progress  — course change request progress updated
 *   course.change.closed    — course change request closed
 *
 * Run once:  php tools/migrate_course_change_emails.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    if ($oldJson === null || $newJson === null) {
        return null;
    }
    $old = json_decode($oldJson, true) ?? [];
    $new = json_decode($newJson, true) ?? [];
    $diff = [];
    foreach ($old as $key => $val) {
        $newVal = $new[$key] ?? null;
        if ((string)($val ?? '') !== (string)($newVal ?? '')) {
            $diff[$key] = ['old' => $val, 'new' => $newVal];
        }
    }
    foreach ($new as $key => $val) {
        if (!array_key_exists($key, $old)) {
            $diff[$key] = ['old' => null, 'new' => $val];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

echo "Seeding course request and course change email templates...\n";

$templates = [
    // ── Course Request ─────────────────────────────────────
    [
        'slug' => 'course-requested-confirmation',
        'event_trigger' => 'course.requested',
        'name' => 'Course Requested — Confirmation',
        'description' => 'Confirms to the requester that their new course request has been submitted.',
        'subject' => 'Course Request Submitted: {{course_name}}',
        'body_html' => '<h2>Course Request Submitted</h2><p>Your new course request for <strong>{{course_name}}</strong> has been submitted successfully.</p><p>A member of the Corporate Learning team will review your request. You can view the course details at any time:</p><p><a href="{{course_url}}">View Course</a></p>',
        'body_text' => "Course Request Submitted\n\nYour new course request for \"{{course_name}}\" has been submitted successfully.\n\nA member of the Corporate Learning team will review your request.\n\nView course: {{course_url}}",
        'recipient_type' => 'submitter',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'course-requested-admin-notify',
        'event_trigger' => 'course.requested',
        'name' => 'Course Requested — Admin Notification',
        'description' => 'Notifies admins when a new course request is submitted.',
        'subject' => 'New Course Request: {{course_name}}',
        'body_html' => '<h2>New Course Request</h2><p><strong>{{requested_by}}</strong> has submitted a new course request.</p><p><strong>Course:</strong> {{course_name}}</p><p><a href="{{course_url}}">Review this course</a></p>',
        'body_text' => "New Course Request\n\nRequested by: {{requested_by}}\nCourse: {{course_name}}\n\nReview: {{course_url}}",
        'recipient_type' => 'superusers',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'course-requested-team-notify',
        'event_trigger' => 'course.requested.team',
        'name' => 'Course Requested — Team Notification',
        'description' => 'Notifies assigned team members when they are added to a new course request.',
        'subject' => 'You have been added to a new course: {{course_name}}',
        'body_html' => '<h2>New Course Team Assignment</h2><p>You have been added to the team for a new course request: <strong>{{course_name}}</strong>.</p><p>Requested by: {{requested_by}}</p><p><a href="{{course_url}}">View Course</a></p>',
        'body_text' => "New Course Team Assignment\n\nYou have been added to the team for a new course request: \"{{course_name}}\".\n\nRequested by: {{requested_by}}\n\nView course: {{course_url}}",
        'recipient_type' => 'dynamic',
        'recipient_function_id' => null,
    ],

    // ── Course Change Request ──────────────────────────────
    [
        'slug' => 'course-change-created-confirmation',
        'event_trigger' => 'course.change.created',
        'name' => 'Change Request Created — Confirmation',
        'description' => 'Confirms to the creator that their course change request has been submitted.',
        'subject' => 'Change Request Submitted: {{course_name}} — {{category}}',
        'body_html' => '<h2>Change Request Submitted</h2><p>Your change request for <strong>{{course_name}}</strong> has been submitted.</p><p><strong>Category:</strong> {{category}}<br><strong>Scope:</strong> {{scope}}<br><strong>Assigned to:</strong> {{assignee_name}}</p><p>{{description_preview}}</p><p><a href="{{view_url}}">View Change Request</a></p>',
        'body_text' => "Change Request Submitted\n\nCourse: {{course_name}}\nCategory: {{category}}\nScope: {{scope}}\nAssigned to: {{assignee_name}}\n\n{{description_preview}}\n\nView: {{view_url}}",
        'recipient_type' => 'submitter',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'course-change-created-pool',
        'event_trigger' => 'course.change.created',
        'name' => 'Course Change Created — Developer Pool',
        'description' => 'Notifies the developer pool when a new course change request is created.',
        'subject' => 'New Course Change Request: {{course_name}} ({{category}})',
        'body_html' => '<h2>New Course Change Request</h2><p>A new <strong>{{category}}</strong> request has been created for <strong>{{course_name}}</strong>.</p><p><strong>Scope:</strong> {{scope}}<br><strong>Created by:</strong> {{creator_name}}</p><p>{{description_preview}}</p><p><a href="{{view_url}}">View Change Request</a></p>',
        'body_text' => "New Course Change Request\n\nCategory: {{category}}\nCourse: {{course_name}}\nScope: {{scope}}\nCreated by: {{creator_name}}\n\n{{description_preview}}\n\nView: {{view_url}}",
        'recipient_type' => 'function',
        'recipient_function_id' => 27,
    ],
    [
        'slug' => 'course-change-created-assignee',
        'event_trigger' => 'course.change.created',
        'name' => 'Course Change Created — Assignee Notification',
        'description' => 'Notifies the assigned person when a course change request is created and assigned to them.',
        'subject' => 'Course Change Assigned to You: {{course_name}} ({{category}})',
        'body_html' => '<h2>Course Change Request Assigned to You</h2><p>A <strong>{{category}}</strong> request for <strong>{{course_name}}</strong> has been assigned to you by {{creator_name}}.</p><p><strong>Scope:</strong> {{scope}}</p><p>{{description_preview}}</p><p><a href="{{view_url}}">View Change Request</a></p>',
        'body_text' => "Course Change Request Assigned to You\n\nCategory: {{category}}\nCourse: {{course_name}}\nScope: {{scope}}\nAssigned by: {{creator_name}}\n\n{{description_preview}}\n\nView: {{view_url}}",
        'recipient_type' => 'dynamic',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'course-change-comment',
        'event_trigger' => 'course.change.comment',
        'name' => 'Change Request — New Comment',
        'description' => 'Notifies stakeholders when a new comment is added to a course change request.',
        'subject' => 'New Comment on Change Request: {{course_name}} — {{category}}',
        'body_html' => '<h2>New Comment</h2><p><strong>{{commenter_name}}</strong> commented on the change request for <strong>{{course_name}}</strong> ({{category}}):</p><blockquote>{{comment_preview}}</blockquote><p><a href="{{view_url}}">View Change Request</a></p>',
        'body_text' => "New Comment\n\n{{commenter_name}} commented on the change request for \"{{course_name}}\" ({{category}}):\n\n\"{{comment_preview}}\"\n\nView: {{view_url}}",
        'recipient_type' => 'dynamic',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'course-change-assigned',
        'event_trigger' => 'course.change.assigned',
        'name' => 'Change Request — Assigned',
        'description' => 'Notifies the assignee when a course change request is claimed or assigned to them.',
        'subject' => 'Change Request Assigned to You: {{course_name}} — {{category}}',
        'body_html' => '<h2>Change Request Assigned</h2><p>A change request for <strong>{{course_name}}</strong> has been assigned to you.</p><p><strong>Category:</strong> {{category}}<br><strong>Scope:</strong> {{scope}}</p><p><a href="{{view_url}}">View Change Request</a></p>',
        'body_text' => "Change Request Assigned\n\nA change request for \"{{course_name}}\" has been assigned to you.\n\nCategory: {{category}}\nScope: {{scope}}\n\nView: {{view_url}}",
        'recipient_type' => 'dynamic',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'course-change-progress',
        'event_trigger' => 'course.change.progress',
        'name' => 'Change Request — Progress Updated',
        'description' => 'Notifies stakeholders when a course change request progress is updated.',
        'subject' => 'Change Request Updated: {{course_name}} — {{progress}}',
        'body_html' => '<h2>Change Request Updated</h2><p>The change request for <strong>{{course_name}}</strong> ({{category}}) has been updated to <strong>{{progress}}</strong>.</p><p><a href="{{view_url}}">View Change Request</a></p>',
        'body_text' => "Change Request Updated\n\nCourse: {{course_name}}\nCategory: {{category}}\nProgress: {{progress}}\n\nView: {{view_url}}",
        'recipient_type' => 'dynamic',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'course-change-closed',
        'event_trigger' => 'course.change.closed',
        'name' => 'Change Request — Closed',
        'description' => 'Notifies stakeholders when a course change request is closed.',
        'subject' => 'Change Request Closed: {{course_name}} — {{category}}',
        'body_html' => '<h2>Change Request Closed</h2><p>The change request for <strong>{{course_name}}</strong> ({{category}}) has been closed.</p><p><a href="{{view_url}}">View Change Request</a></p>',
        'body_text' => "Change Request Closed\n\nCourse: {{course_name}}\nCategory: {{category}}\n\nView: {{view_url}}",
        'recipient_type' => 'dynamic',
        'recipient_function_id' => null,
    ],
];

$stmt = $db->prepare("
    INSERT OR IGNORE INTO email_templates
        (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, recipient_function_id, from_email)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Corporate.Learning.NoReply@gov.bc.ca')
");

foreach ($templates as $t) {
    $stmt->execute([
        $t['slug'], $t['event_trigger'], $t['name'], $t['description'],
        $t['subject'], $t['body_html'], $t['body_text'], $t['recipient_type'],
        $t['recipient_function_id'],
    ]);
    echo "  - {$t['slug']}\n";
}

echo "\nMigration complete.\n";
