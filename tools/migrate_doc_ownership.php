<?php

/**
 * Doc-page ownership (#330): create documentation_page_owners with its
 * INSERT/DELETE audit triggers, and seed the documentation-page-updated
 * email template (digest-eligible). Idempotent.
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Audit triggers on email_templates (and our new table) call these SQLite
// functions, which the app registers in db_connection.php. Register them here
// so seeding the template — an audited INSERT — doesn't fail.
$db->sqliteCreateFunction('audit_actor', static fn (): string => 'migrate-doc-ownership', 0);
$db->sqliteCreateFunction('audit_ip', static fn (): string => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', static fn (?string $o, ?string $n): ?string => null, 2);

$tableExists = $db->query(
    "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'documentation_page_owners'"
)->fetchColumn();

if ($tableExists === false) {
    echo "Creating documentation_page_owners table + audit triggers...\n";
    $db->beginTransaction();
    $db->exec("
        CREATE TABLE documentation_page_owners (
            doc_path TEXT PRIMARY KEY,
            person_id INTEGER NOT NULL REFERENCES people(id) ON DELETE CASCADE,
            claimed_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_documentation_page_owners_person ON documentation_page_owners(person_id)");
    $db->exec("
        CREATE TRIGGER audit_documentation_page_owners_ins AFTER INSERT ON documentation_page_owners BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('documentation_page_owners.inserted', 'documentation_page_owners', NEW.doc_path, 'insert',
                audit_actor(), audit_ip(),
                json_object('doc_path', NEW.doc_path, 'person_id', NEW.person_id));
        END;
    ");
    $db->exec("
        CREATE TRIGGER audit_documentation_page_owners_del AFTER DELETE ON documentation_page_owners BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('documentation_page_owners.deleted', 'documentation_page_owners', OLD.doc_path, 'delete',
                audit_actor(), audit_ip(),
                json_object('doc_path', OLD.doc_path, 'person_id', OLD.person_id));
        END;
    ");
    $db->commit();
} else {
    echo "documentation_page_owners already exists.\n";
}

// Seed the owner-notification email template (find-or-create, then ensure active + digest-eligible).
$hasTemplate = $db->query(
    "SELECT 1 FROM email_templates WHERE slug = 'documentation-page-updated'"
)->fetchColumn();

if ($hasTemplate === false) {
    echo "Seeding documentation-page-updated email template...\n";
    $stmt = $db->prepare(
        "INSERT INTO email_templates
            (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email, is_active, allow_daily_digest)
         VALUES (:slug, :event, :name, :desc, :subject, :html, :text, 'dynamic', :from, 1, 1)"
    );
    $stmt->execute([
        ':slug' => 'documentation-page-updated',
        ':event' => 'documentation.page_updated',
        ':name' => 'Documentation Page Updated — Owner Notification',
        ':desc' => 'Notifies the owner of a documentation page when someone else edits it in the hub.',
        ':subject' => 'Documentation updated: {{page_title}}',
        ':html' => '<h2>A page you own was updated</h2><p><strong>{{editor_name}}</strong> updated the documentation page you own, <strong>{{page_title}}</strong> (<code>{{page_path}}</code>), on {{updated_at}}.</p><p><a href="{{view_url}}">View the page</a> to review the change.</p>',
        ':text' => "A page you own was updated\n\n{{editor_name}} updated the documentation page you own, {{page_title}} ({{page_path}}), on {{updated_at}}.\n\nView the page: {{view_url}}",
        ':from' => 'Corporate.Learning.NoReply@gov.bc.ca',
    ]);
} else {
    echo "documentation-page-updated template already present.\n";
}

echo "Migration complete.\n";
