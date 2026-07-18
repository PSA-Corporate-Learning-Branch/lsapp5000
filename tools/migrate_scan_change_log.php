<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration (#282): per-file scan change log + File System Audits notification.
 *
 * Content inventory DB:
 *   - Creates the scan_changes table (+ indexes) and adds scan_runs.notified_at
 *     by running the engine's self-healing contentScanEnsureSchema(). The scanner
 *     would do this on its next invocation anyway; running it here makes the
 *     deploy explicit and immediate.
 *
 * Main DB:
 *   - Find-or-creates the "File System Audits" function group (category:
 *     Technology Support). Assign members on /function-map.php.
 *   - Seeds the content-scan-changes email template if missing (new installs get
 *     it dormant from database/schema.sql), then wires recipient_function_id to
 *     the function and activates it — only when not already wired, so a later
 *     deliberate deactivation survives a re-run.
 *
 * Idempotent: safe to re-run.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_scan_service.php';

// ----- Content inventory DB: scan_changes + scan_runs.notified_at -----

$contentDb = getContentInventoryDb();
contentScanEnsureSchema($contentDb);
$hasTable = (bool)$contentDb->query("SELECT name FROM sqlite_master WHERE type='table' AND name='scan_changes'")->fetchColumn();
echo $hasTable ? "Content DB: scan_changes table present.\n" : "Content DB: FAILED to create scan_changes.\n";
if (!$hasTable) {
    exit(1);
}

// ----- Main DB: function group + email template -----

$db = new PDO('sqlite:' . DATABASE_PATH);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// functions and email_templates carry audit triggers — register the functions
// they call before any write, or the trigger fires "no such function".
$db->sqliteCreateFunction('audit_actor', fn () => 'migrate_scan_change_log', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', fn (?string $oldJson, ?string $newJson): ?string => null, 2);

$functionName = 'File System Audits';
$stmt = $db->prepare("SELECT id FROM functions WHERE name = ?");
$stmt->execute([$functionName]);
$functionId = $stmt->fetchColumn();
if ($functionId === false) {
    $db->prepare("INSERT INTO functions (category, name, description) VALUES (?, ?, ?)")
       ->execute([
           'Technology Support',
           $functionName,
           'Receives the content inventory filesystem change summary (files added/updated/removed per scan). Assign the people who should get these reports.',
       ]);
    $functionId = (int)$db->lastInsertId();
    echo "Main DB: created function group '{$functionName}' (id {$functionId}). Assign members on /function-map.php.\n";
} else {
    $functionId = (int)$functionId;
    echo "Main DB: function group '{$functionName}' already present (id {$functionId}).\n";
}

$slug = 'content-scan-changes';
$exists = (int)$db->query("SELECT COUNT(*) FROM email_templates WHERE slug = " . $db->quote($slug))->fetchColumn();
if ($exists === 0) {
    $db->prepare("
        INSERT INTO email_templates
            (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, recipient_function_id, from_email, is_active)
        VALUES
            (:slug, :event_trigger, :name, :description, :subject, :body_html, :body_text, 'function', NULL, :from_email, 0)
    ")->execute([
        ':slug' => $slug,
        ':event_trigger' => 'content.scan_changes',
        ':name' => 'Content Scan — Filesystem Changes',
        ':description' => 'Summary of filesystem changes (added/updated/removed files) recorded by a completed content inventory scan. Sent to the File System Audits function group; dormant until a function group is wired and the template is set Active.',
        ':subject' => 'Content inventory: {{total_count}} filesystem change(s) — {{source_label}}',
        ':body_html' => '<h2>Filesystem changes detected</h2><p>The {{run_date}} content scan of <strong>{{source_label}}</strong> recorded <strong>{{added_count}} added</strong>, <strong>{{updated_count}} updated</strong>, and <strong>{{removed_count}} removed</strong> file(s).</p>{{top_folders_html}}<p><a href="{{report_url}}">View the full change report</a></p>',
        ':body_text' => "Filesystem changes detected\n\nThe {{run_date}} content scan of {{source_label}} recorded {{added_count}} added, {{updated_count}} updated, and {{removed_count}} removed file(s).\n\n{{top_folders_text}}\nView the full change report: {{report_url}}",
        ':from_email' => 'Corporate.Learning.NoReply@gov.bc.ca',
    ]);
    echo "Main DB: seeded email template '{$slug}'.\n";
}

// Allow daily-digest bundling for opted-in recipients (matches the schema seed).
$db->prepare("UPDATE email_templates SET allow_daily_digest = 1 WHERE slug = ? AND allow_daily_digest = 0")->execute([$slug]);

// Wire + activate only when never wired, so re-runs cannot undo an admin's
// deliberate later change.
$wired = $db->prepare("UPDATE email_templates SET recipient_function_id = ?, is_active = 1 WHERE slug = ? AND recipient_function_id IS NULL");
$wired->execute([$functionId, $slug]);
echo $wired->rowCount() > 0
    ? "Main DB: template '{$slug}' wired to function {$functionId} and activated.\n"
    : "Main DB: template '{$slug}' already wired — left as-is.\n";

echo "Done. Reminder: the group has no members until people are assigned on /function-map.php.\n";
