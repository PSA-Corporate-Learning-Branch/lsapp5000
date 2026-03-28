<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Seed email templates for onboarding events.
 *
 * Run once:  php tools/migrate_onboarding_email_templates.php
 *
 * Events:
 *   account.created   — fired when an account is auto-approved (Corporate Learning)
 *                        or manually approved from the People page
 *   account.requested — fired when a non-CL user submits an access request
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

echo "Seeding onboarding email templates...\n";

$templates = [
    [
        'slug' => 'account-created-welcome',
        'event_trigger' => 'account.created',
        'name' => 'Account Created — Welcome',
        'description' => 'Sent to the new user when their account is created (auto-approved or manually approved).',
        'subject' => 'Welcome to Kepler — Your Account is Active',
        'body_html' => '<h2>Welcome to Kepler</h2><p>Hi {{user_name}},</p><p>Your account has been created and is now active. You can access the application at:</p><p><a href="{{app_url}}">{{app_url}}</a></p><p><strong>Your details:</strong></p><ul><li>IDIR: {{user_idir}}</li><li>Title: {{user_title}}</li><li>Division: {{user_division}}</li><li>Branch: {{user_branch}}</li></ul><p>If you have any questions, please contact the Corporate Learning team.</p>',
        'body_text' => "Welcome to Kepler\n\nHi {{user_name}},\n\nYour account has been created and is now active.\n\nAccess the application at: {{app_url}}\n\nYour details:\n- IDIR: {{user_idir}}\n- Title: {{user_title}}\n- Division: {{user_division}}\n- Branch: {{user_branch}}\n\nIf you have any questions, please contact the Corporate Learning team.",
        'recipient_type' => 'submitter',
    ],
    [
        'slug' => 'account-created-admin-notify',
        'event_trigger' => 'account.created',
        'name' => 'Account Created — Admin Notification',
        'description' => 'Notifies the admin team when a new account is created.',
        'subject' => 'New Account Created: {{user_name}} ({{user_idir}})',
        'body_html' => '<h2>New Account Created</h2><p>A new account has been created in Kepler.</p><p><strong>Details:</strong></p><ul><li>Name: {{user_name}}</li><li>IDIR: {{user_idir}}</li><li>Email: {{user_email}}</li><li>Title: {{user_title}}</li><li>Division: {{user_division}}</li><li>Branch: {{user_branch}}</li><li>Method: {{creation_method}}</li></ul><p><a href="{{profile_url}}">View profile</a></p>',
        'body_text' => "New Account Created\n\nA new account has been created in Kepler.\n\nName: {{user_name}}\nIDIR: {{user_idir}}\nEmail: {{user_email}}\nTitle: {{user_title}}\nDivision: {{user_division}}\nBranch: {{user_branch}}\nMethod: {{creation_method}}\n\nView profile: {{profile_url}}",
        'recipient_type' => 'dynamic',
    ],
    [
        'slug' => 'account-requested-confirmation',
        'event_trigger' => 'account.requested',
        'name' => 'Access Requested — Confirmation',
        'description' => 'Confirms to the user that their access request has been submitted.',
        'subject' => 'Your Access Request Has Been Received',
        'body_html' => '<h2>Access Request Received</h2><p>Hi {{user_name}},</p><p>We have received your request to access Kepler. A team member will review your request and you will be notified once it has been approved.</p><p><strong>Your details:</strong></p><ul><li>IDIR: {{user_idir}}</li><li>Title: {{user_title}}</li><li>Division: {{user_division}}</li><li>Branch: {{user_branch}}</li></ul><p>If you have any questions, please contact the Corporate Learning team.</p>',
        'body_text' => "Access Request Received\n\nHi {{user_name}},\n\nWe have received your request to access Kepler. A team member will review your request and you will be notified once it has been approved.\n\nYour details:\n- IDIR: {{user_idir}}\n- Title: {{user_title}}\n- Division: {{user_division}}\n- Branch: {{user_branch}}\n\nIf you have any questions, please contact the Corporate Learning team.",
        'recipient_type' => 'submitter',
    ],
    [
        'slug' => 'account-requested-admin-notify',
        'event_trigger' => 'account.requested',
        'name' => 'Access Requested — Admin Notification',
        'description' => 'Notifies the admin team when a new access request is submitted.',
        'subject' => 'New Access Request: {{user_name}} ({{user_idir}})',
        'body_html' => '<h2>New Access Request</h2><p>A new access request has been submitted for Kepler.</p><p><strong>Details:</strong></p><ul><li>Name: {{user_name}}</li><li>IDIR: {{user_idir}}</li><li>Email: {{user_email}}</li><li>Title: {{user_title}}</li><li>Division: {{user_division}}</li><li>Branch: {{user_branch}}</li></ul><p><a href="{{review_url}}">Review pending requests</a></p>',
        'body_text' => "New Access Request\n\nA new access request has been submitted for Kepler.\n\nName: {{user_name}}\nIDIR: {{user_idir}}\nEmail: {{user_email}}\nTitle: {{user_title}}\nDivision: {{user_division}}\nBranch: {{user_branch}}\n\nReview pending requests: {{review_url}}",
        'recipient_type' => 'dynamic',
    ],
];

$stmt = $db->prepare("
    INSERT OR IGNORE INTO email_templates
        (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Corporate.Learning.NoReply@gov.bc.ca')
");

foreach ($templates as $t) {
    $stmt->execute([
        $t['slug'], $t['event_trigger'], $t['name'], $t['description'],
        $t['subject'], $t['body_html'], $t['body_text'], $t['recipient_type'],
    ]);
    echo "  - {$t['slug']}\n";
}

echo "\nMigration complete.\n";
