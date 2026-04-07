<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Seed email templates for partner course submission and approval.
 *
 * Run once:  php tools/migrate_partner_course_emails.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register custom SQLite functions required by audit triggers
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

echo "Seeding partner course email templates...\n";

$templates = [
    [
        'slug' => 'partner-course-submitted-confirmation',
        'event_trigger' => 'partner.course_submitted',
        'name' => 'Partner Course Submitted — Confirmation',
        'description' => 'Confirms receipt of a course submission to the partner contact who submitted it.',
        'subject' => 'Course Submitted for Review: {{course_name}}',
        'body_html' => '<h2>Course Submitted for Review</h2><p>Your course <strong>{{course_name}}</strong> has been submitted for review on behalf of <strong>{{partner_name}}</strong>.</p><p>Our team will review your submission and follow up as soon as possible. You can continue to edit the course details on your <a href="{{dashboard_url}}">Partner Dashboard</a> while it is under review.</p>',
        'body_text' => "Course Submitted for Review\n\nYour course \"{{course_name}}\" has been submitted for review on behalf of {{partner_name}}.\n\nOur team will review your submission and follow up as soon as possible.\n\nPartner Dashboard: {{dashboard_url}}",
        'recipient_type' => 'submitter',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'partner-course-submitted-team-notify',
        'event_trigger' => 'partner.course_submitted',
        'name' => 'Partner Course Submitted — Team Notification',
        'description' => 'Notifies the Partnership Management function group when a partner submits a course for review.',
        'subject' => 'New Partner Course Submission: {{course_name}} ({{partner_name}})',
        'body_html' => '<h2>New Partner Course Submission</h2><p><strong>{{partner_name}}</strong> has submitted a new course for review.</p><p><strong>Course:</strong> {{course_name}}</p><p><strong>Submitted by:</strong> {{submitter_name}}</p><p><a href="{{admin_url}}">Review this course</a></p>',
        'body_text' => "New Partner Course Submission\n\nPartner: {{partner_name}}\nCourse: {{course_name}}\nSubmitted by: {{submitter_name}}\n\nReview: {{admin_url}}",
        'recipient_type' => 'function',
        'recipient_function_id' => 35,
    ],
    [
        'slug' => 'partner-course-approved',
        'event_trigger' => 'partner.course_approved',
        'name' => 'Partner Course Approved — Partner Notification',
        'description' => 'Notifies partner contacts that their course has been approved and will be published.',
        'subject' => 'Course Approved: {{course_name}}',
        'body_html' => '<h2>Your Course Has Been Approved</h2><p>Great news! Your course <strong>{{course_name}}</strong> has been approved for the LearningHUB.</p><p>It will be published and available to BC Public Service employees within 24 hours.</p><p>You can manage your courses at any time from your <a href="{{dashboard_url}}">Partner Dashboard</a>.</p><p>Thank you for your contribution to learning in the BC Public Service!</p>',
        'body_text' => "Your Course Has Been Approved\n\nGreat news! Your course \"{{course_name}}\" has been approved for the LearningHUB.\n\nIt will be published and available to BC Public Service employees within 24 hours.\n\nPartner Dashboard: {{dashboard_url}}\n\nThank you for your contribution to learning in the BC Public Service!",
        'recipient_type' => 'dynamic',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'partner-course-published-team-notify',
        'event_trigger' => 'partner.course_approved',
        'name' => 'Partner Course Published — Team Notification',
        'description' => 'Notifies the Partnership Management function group when a partner course is approved/published.',
        'subject' => 'Partner Course Published: {{course_name}} ({{partner_name}})',
        'body_html' => '<h2>Partner Course Published</h2><p><strong>{{course_name}}</strong> from <strong>{{partner_name}}</strong> has been approved by {{approved_by}} and will be published to the LearningHUB.</p>',
        'body_text' => "Partner Course Published\n\nCourse: {{course_name}}\nPartner: {{partner_name}}\nApproved by: {{approved_by}}",
        'recipient_type' => 'function',
        'recipient_function_id' => 35,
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
