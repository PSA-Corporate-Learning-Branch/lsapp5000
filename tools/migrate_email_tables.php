<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * Migration: Create email_templates and email_log tables + seed default templates.
 *
 * Run once:  php tools/migrate_email_tables.php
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

$db->exec('PRAGMA foreign_keys = ON');

echo "Creating app_settings table...\n";
$db->exec("CREATE TABLE IF NOT EXISTS app_settings (key TEXT PRIMARY KEY, value TEXT)");

echo "Creating email_templates table...\n";
$db->exec("
    CREATE TABLE IF NOT EXISTS email_templates (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        slug TEXT NOT NULL UNIQUE,
        event_trigger TEXT NOT NULL,
        name TEXT NOT NULL,
        description TEXT,
        subject TEXT NOT NULL,
        body_html TEXT,
        body_text TEXT,
        recipient_type TEXT NOT NULL CHECK(recipient_type IN ('function', 'submitter', 'dynamic')),
        recipient_function_id INTEGER,
        from_email TEXT DEFAULT 'LearningHUB.Notification@gov.bc.ca',
        is_active INTEGER DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (recipient_function_id) REFERENCES functions(id)
    )
");

echo "Creating email_log table...\n";
$db->exec("
    CREATE TABLE IF NOT EXISTS email_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        template_id INTEGER,
        template_slug TEXT,
        event_trigger TEXT,
        recipients TEXT,
        subject TEXT,
        body_preview TEXT,
        status TEXT NOT NULL CHECK(status IN ('sent', 'failed', 'skipped')),
        ches_tx_id TEXT,
        error_message TEXT,
        context_json TEXT,
        sent_by TEXT,
        sent_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (template_id) REFERENCES email_templates(id)
    )
");

echo "Creating indexes...\n";
$db->exec("CREATE INDEX IF NOT EXISTS idx_email_templates_event ON email_templates(event_trigger)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_email_templates_slug ON email_templates(slug)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_email_log_event ON email_log(event_trigger)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_email_log_status ON email_log(status)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_email_log_sent_at ON email_log(sent_at)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_email_log_template ON email_log(template_id)");

echo "Seeding default templates...\n";
$templates = [
    [
        'slug' => 'partner-request-team-notify',
        'event_trigger' => 'partner.requested',
        'name' => 'Partner Request — Team Notification',
        'description' => 'Notifies the partnership management team when a new partner request is submitted.',
        'subject' => 'New Learning Partner Request: {{partner_name}}',
        'body_html' => '<h2>New Learning Partner Request</h2><p>A new learning partner request has been submitted.</p><p><strong>Partner:</strong> {{partner_name}}</p><p><strong>Contact:</strong> {{contact_name}} ({{contact_email}})</p><p><a href="{{admin_url}}">Review this request</a></p>',
        'body_text' => "New Learning Partner Request\n\nPartner: {{partner_name}}\nContact: {{contact_name}} ({{contact_email}})\n\nReview: {{admin_url}}",
        'recipient_type' => 'function',
    ],
    [
        'slug' => 'partner-request-confirmation',
        'event_trigger' => 'partner.requested',
        'name' => 'Partner Request — Submitter Confirmation',
        'description' => 'Confirms receipt of a partner request to the person who submitted it.',
        'subject' => 'Your Learning Partner Request Has Been Received',
        'body_html' => '<h2>Thank You for Your Request</h2><p>We have received your request to become a Learning Partner for <strong>{{partner_name}}</strong>.</p><p>Our team will review your request and follow up with next steps.</p>',
        'body_text' => "Thank you for your request to become a Learning Partner for {{partner_name}}.\n\nOur team will review your request and follow up with next steps.",
        'recipient_type' => 'submitter',
    ],
    [
        'slug' => 'partner-approved-team-notify',
        'event_trigger' => 'partner.approved',
        'name' => 'Partner Approved — Team Notification',
        'description' => 'Notifies the partnership management team when a partner is approved.',
        'subject' => 'Learning Partner Approved: {{partner_name}}',
        'body_html' => '<h2>Partner Approved</h2><p><strong>{{partner_name}}</strong> has been approved as a Learning Partner by {{approved_by}}.</p><p><a href="{{dashboard_url}}">View partner details</a></p>',
        'body_text' => "Partner Approved: {{partner_name}}\nApproved by: {{approved_by}}\n\nView: {{dashboard_url}}",
        'recipient_type' => 'function',
    ],
    [
        'slug' => 'partner-approved-welcome',
        'event_trigger' => 'partner.approved',
        'name' => 'Partner Approved — Welcome Email',
        'description' => 'Sends a welcome email to the partner contacts after approval.',
        'subject' => 'Welcome to BC Public Service Learning Partners — {{partner_name}}',
        'body_html' => '<h2>Welcome to Learning Partners</h2><p>Congratulations! <strong>{{partner_name}}</strong> has been approved as a BC Public Service Learning Partner.</p><p>You can manage your courses and partnership details through the <a href="{{dashboard_url}}">Partner Dashboard</a>.</p>',
        'body_text' => "Welcome to Learning Partners!\n\n{{partner_name}} has been approved as a BC Public Service Learning Partner.\n\nPartner Dashboard: {{dashboard_url}}",
        'recipient_type' => 'dynamic',
    ],
];

$stmt = $db->prepare("
    INSERT OR IGNORE INTO email_templates
        (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'LearningHUB.Notification@gov.bc.ca')
");

foreach ($templates as $t) {
    $stmt->execute([
        $t['slug'], $t['event_trigger'], $t['name'], $t['description'],
        $t['subject'], $t['body_html'], $t['body_text'], $t['recipient_type'],
    ]);
    echo "  - {$t['slug']}\n";
}

echo "\nMigration complete.\n";
