<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Enrich onboarding email templates and route admin
 * notifications to the "Learning Branch Onboarding" function.
 *
 * Run once:  php tools/migrate_onboarding_emails_v2.php
 *
 * Changes:
 *   1. Creates a "Learning Branch Onboarding" function (if it doesn't exist)
 *   2. Updates the 4 onboarding email templates with richer content:
 *      - LSApp description in user-facing emails
 *      - CLB overview in the welcome/activation email
 *   3. Switches admin notification templates from recipient_type='dynamic'
 *      to recipient_type='function' pointing to the new function
 *
 * After running, assign people to the "Learning Branch Onboarding" function
 * via the Function Map page so they receive onboarding notifications.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register audit helper functions required by triggers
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


// ── 1. Create the "Learning Branch Onboarding" function ─────────────

echo "Creating 'Learning Branch Onboarding' function...\n";

$stmt = $db->prepare("SELECT id FROM functions WHERE name = 'Learning Branch Onboarding' LIMIT 1");
$stmt->execute();
$existing = $stmt->fetch(PDO::FETCH_ASSOC);

if ($existing) {
    $functionId = $existing['id'];
    echo "  Already exists (ID: $functionId)\n";
} else {
    $stmt = $db->prepare("
        INSERT INTO functions (category, name, description)
        VALUES ('Onboarding', 'Learning Branch Onboarding', 'Receives notifications when new users request access or activate accounts in LSApp.')
    ");
    $stmt->execute();
    $functionId = $db->lastInsertId();
    echo "  Created (ID: $functionId)\n";
}


// ── 2. Update email templates ───────────────────────────────────────

echo "\nUpdating onboarding email templates...\n";

$lsappDescription = <<<'HTML'
<h3>What is LSApp?</h3>
<p>LSApp is the Corporate Learning Branch's course management system &mdash; the central tool for managing BC Public Service learning programs, tracking class schedules and enrolments, coordinating with learning partners, and supporting the branch's operational workflows.</p>
<p>With LSApp you can:</p>
<ul>
<li>Browse the course catalog and view upcoming classes</li>
<li>Track class enrolments and venue details</li>
<li>Manage people, teams, and organizational functions</li>
<li>Review learning resources against BCPS learning principles</li>
<li>Submit and track course change requests</li>
<li>Search across courses, people, and classes</li>
<li>Access analytics and reporting dashboards</li>
</ul>
HTML;

$lsappDescriptionText = <<<'TEXT'
What is LSApp?

LSApp is the Corporate Learning Branch's course management system — the central tool for managing BC Public Service learning programs, tracking class schedules and enrolments, coordinating with learning partners, and supporting the branch's operational workflows.

With LSApp you can:
- Browse the course catalog and view upcoming classes
- Track class enrolments and venue details
- Manage people, teams, and organizational functions
- Review learning resources against BCPS learning principles
- Submit and track course change requests
- Search across courses, people, and classes
- Access analytics and reporting dashboards
TEXT;

$clbDescription = <<<'HTML'
<h3>About the Corporate Learning Branch</h3>
<p>The Corporate Learning Branch (CLB) delivers and supports learning and development programs across the BC Public Service. The branch manages corporate learning strategy, develops and curates learning content, coordinates with learning partners and vendors, and oversees platforms like the LearningHUB.</p>
HTML;

$clbDescriptionText = <<<'TEXT'
About the Corporate Learning Branch

The Corporate Learning Branch (CLB) delivers and supports learning and development programs across the BC Public Service. The branch manages corporate learning strategy, develops and curates learning content, coordinates with learning partners and vendors, and oversees platforms like the LearningHUB.
TEXT;

$templates = [
    [
        'slug' => 'account-created-welcome',
        'event_trigger' => 'account.created',
        'name' => 'Account Activated — Welcome',
        'description' => 'Sent to the new user when their account is activated (auto-approved CL staff or manually approved). Includes LSApp and CLB descriptions.',
        'subject' => 'Welcome to LSApp — Your Account is Active',
        'body_html' => '<h2>Welcome to LSApp</h2>'
            . '<p>Hi {{user_name}},</p>'
            . '<p>Your account has been activated and you can start using LSApp right away:</p>'
            . '<p><a href="{{app_url}}">{{app_url}}</a></p>'
            . $lsappDescription
            . $clbDescription
            . '<p><strong>Your profile:</strong></p>'
            . '<ul>'
            . '<li>IDIR: {{user_idir}}</li>'
            . '<li>Title: {{user_title}}</li>'
            . '<li>Division: {{user_division}}</li>'
            . '<li>Branch: {{user_branch}}</li>'
            . '<li>Activation: {{creation_method}}</li>'
            . '</ul>'
            . '<p><a href="{{profile_url}}">View your profile</a></p>'
            . '<p>If you have any questions, reach out to the Corporate Learning team.</p>',
        'body_text' => "Welcome to LSApp\n\nHi {{user_name}},\n\n"
            . "Your account has been activated and you can start using LSApp right away:\n{{app_url}}\n\n"
            . $lsappDescriptionText . "\n\n"
            . $clbDescriptionText . "\n\n"
            . "Your profile:\n- IDIR: {{user_idir}}\n- Title: {{user_title}}\n- Division: {{user_division}}\n- Branch: {{user_branch}}\n- Activation: {{creation_method}}\n\n"
            . "View your profile: {{profile_url}}\n\n"
            . "If you have any questions, reach out to the Corporate Learning team.",
        'recipient_type' => 'submitter',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'account-created-admin-notify',
        'event_trigger' => 'account.created',
        'name' => 'Account Activated — Onboarding Notification',
        'description' => 'Notifies the Learning Branch Onboarding function when a new account is activated.',
        'subject' => 'New Account Activated: {{user_name}} ({{user_idir}})',
        'body_html' => '<h2>New Account Activated</h2>'
            . '<p>A new account has been activated in LSApp.</p>'
            . '<p><strong>Details:</strong></p>'
            . '<ul>'
            . '<li>Name: {{user_name}}</li>'
            . '<li>IDIR: {{user_idir}}</li>'
            . '<li>Email: {{user_email}}</li>'
            . '<li>Title: {{user_title}}</li>'
            . '<li>Division: {{user_division}}</li>'
            . '<li>Branch: {{user_branch}}</li>'
            . '<li>Method: {{creation_method}}</li>'
            . '</ul>'
            . '<p><a href="{{profile_url}}">View profile</a></p>',
        'body_text' => "New Account Activated\n\nA new account has been activated in LSApp.\n\n"
            . "Name: {{user_name}}\nIDIR: {{user_idir}}\nEmail: {{user_email}}\n"
            . "Title: {{user_title}}\nDivision: {{user_division}}\nBranch: {{user_branch}}\n"
            . "Method: {{creation_method}}\n\nView profile: {{profile_url}}",
        'recipient_type' => 'function',
        'recipient_function_id' => $functionId,
    ],
    [
        'slug' => 'account-requested-confirmation',
        'event_trigger' => 'account.requested',
        'name' => 'Access Requested — Confirmation',
        'description' => 'Confirms to a non-CL user that their access request has been submitted. Includes LSApp description.',
        'subject' => 'Your LSApp Access Request Has Been Received',
        'body_html' => '<h2>Access Request Received</h2>'
            . '<p>Hi {{user_name}},</p>'
            . '<p>Thank you for your interest in LSApp. Your access request has been submitted and a member of the Corporate Learning Branch will review it shortly. You will receive another email once your request has been approved.</p>'
            . $lsappDescription
            . '<p><strong>Your details:</strong></p>'
            . '<ul>'
            . '<li>IDIR: {{user_idir}}</li>'
            . '<li>Title: {{user_title}}</li>'
            . '<li>Division: {{user_division}}</li>'
            . '<li>Branch: {{user_branch}}</li>'
            . '</ul>'
            . '<p>If you have any questions in the meantime, please contact the Corporate Learning team.</p>',
        'body_text' => "Access Request Received\n\nHi {{user_name}},\n\n"
            . "Thank you for your interest in LSApp. Your access request has been submitted and a member of the Corporate Learning Branch will review it shortly. You will receive another email once your request has been approved.\n\n"
            . $lsappDescriptionText . "\n\n"
            . "Your details:\n- IDIR: {{user_idir}}\n- Title: {{user_title}}\n- Division: {{user_division}}\n- Branch: {{user_branch}}\n\n"
            . "If you have any questions in the meantime, please contact the Corporate Learning team.",
        'recipient_type' => 'submitter',
        'recipient_function_id' => null,
    ],
    [
        'slug' => 'account-requested-admin-notify',
        'event_trigger' => 'account.requested',
        'name' => 'Access Requested — Onboarding Notification',
        'description' => 'Notifies the Learning Branch Onboarding function when a new access request is submitted.',
        'subject' => 'New Access Request: {{user_name}} ({{user_idir}})',
        'body_html' => '<h2>New Access Request</h2>'
            . '<p>A new access request has been submitted for LSApp.</p>'
            . '<p><strong>Details:</strong></p>'
            . '<ul>'
            . '<li>Name: {{user_name}}</li>'
            . '<li>IDIR: {{user_idir}}</li>'
            . '<li>Email: {{user_email}}</li>'
            . '<li>Title: {{user_title}}</li>'
            . '<li>Division: {{user_division}}</li>'
            . '<li>Branch: {{user_branch}}</li>'
            . '</ul>'
            . '<p><a href="{{review_url}}">Review pending requests</a></p>',
        'body_text' => "New Access Request\n\nA new access request has been submitted for LSApp.\n\n"
            . "Name: {{user_name}}\nIDIR: {{user_idir}}\nEmail: {{user_email}}\n"
            . "Title: {{user_title}}\nDivision: {{user_division}}\nBranch: {{user_branch}}\n\n"
            . "Review pending requests: {{review_url}}",
        'recipient_type' => 'function',
        'recipient_function_id' => $functionId,
    ],
];

$stmt = $db->prepare("
    INSERT INTO email_templates
        (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, recipient_function_id, from_email)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Corporate.Learning.NoReply@gov.bc.ca')
    ON CONFLICT(slug) DO UPDATE SET
        name = excluded.name,
        description = excluded.description,
        subject = excluded.subject,
        body_html = excluded.body_html,
        body_text = excluded.body_text,
        recipient_type = excluded.recipient_type,
        recipient_function_id = excluded.recipient_function_id,
        updated_at = datetime('now', 'localtime')
");

foreach ($templates as $t) {
    $stmt->execute([
        $t['slug'], $t['event_trigger'], $t['name'], $t['description'],
        $t['subject'], $t['body_html'], $t['body_text'],
        $t['recipient_type'], $t['recipient_function_id'],
    ]);
    echo "  - {$t['slug']} ({$t['recipient_type']})\n";
}

echo "\nMigration complete.\n";
echo "\n** Remember to assign people to the 'Learning Branch Onboarding' function\n";
echo "   via the Function Map page so they receive onboarding notifications. **\n";
