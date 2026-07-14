<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add retired_at TEXT column to partner_contacts (issue #68).
 *
 * Enables soft-retiring a partner contact instead of hard-deleting it.
 * retired_at IS NULL means active; a timestamp means retired. Retired
 * contacts are hidden from active listings (course.php, partner_view.php,
 * search.php, the LearningHUB partner dashboard, the curriculum dashboard,
 * and partner approval email recipients) but preserved for history and can
 * be restored from the partner admin edit view.
 *
 * Also refreshes the partner_contacts audit triggers so the new column is
 * captured in insert/update/delete audit rows.
 *
 * Idempotent. Safe to re-run.
 *
 * Run once:  php tools/migrate_partner_contacts_retire.php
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

$cols = array_column($db->query("PRAGMA table_info(partner_contacts)")->fetchAll(PDO::FETCH_ASSOC), 'name');

if (!in_array('retired_at', $cols, true)) {
    echo "Adding retired_at column...\n";
    $db->exec("ALTER TABLE partner_contacts ADD COLUMN retired_at TEXT");
} else {
    echo "retired_at already exists.\n";
}

echo "Updating partner_contacts audit triggers...\n";
$db->exec("DROP TRIGGER IF EXISTS audit_partner_contacts_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_partner_contacts_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_partner_contacts_del");

$db->exec("
CREATE TRIGGER audit_partner_contacts_ins AFTER INSERT ON partner_contacts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('partner_contacts.inserted', 'partner_contacts', CAST(NEW.id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'partner_id', NEW.partner_id, 'idir', NEW.idir, 'person_id', NEW.person_id, 'email', NEW.email,
            'name', NEW.name, 'title', NEW.title, 'role', NEW.role, 'added_at', NEW.added_at, 'retired_at', NEW.retired_at));
END
");

$db->exec("
CREATE TRIGGER audit_partner_contacts_upd AFTER UPDATE ON partner_contacts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('partner_contacts.updated', 'partner_contacts', CAST(NEW.id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'partner_id', OLD.partner_id, 'idir', OLD.idir, 'person_id', OLD.person_id, 'email', OLD.email,
                'name', OLD.name, 'title', OLD.title, 'role', OLD.role, 'added_at', OLD.added_at, 'retired_at', OLD.retired_at),
            json_object('id', NEW.id, 'partner_id', NEW.partner_id, 'idir', NEW.idir, 'person_id', NEW.person_id, 'email', NEW.email,
                'name', NEW.name, 'title', NEW.title, 'role', NEW.role, 'added_at', NEW.added_at, 'retired_at', NEW.retired_at)));
END
");

$db->exec("
CREATE TRIGGER audit_partner_contacts_del AFTER DELETE ON partner_contacts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('partner_contacts.deleted', 'partner_contacts', CAST(OLD.id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'partner_id', OLD.partner_id, 'idir', OLD.idir, 'person_id', OLD.person_id, 'email', OLD.email,
            'name', OLD.name, 'title', OLD.title, 'role', OLD.role, 'added_at', OLD.added_at, 'retired_at', OLD.retired_at));
END
");

$total = (int)$db->query("SELECT COUNT(*) FROM partner_contacts")->fetchColumn();
$retired = (int)$db->query("SELECT COUNT(*) FROM partner_contacts WHERE retired_at IS NOT NULL")->fetchColumn();

echo "\nMigration complete.\n";
echo "  partner_contacts rows total : $total\n";
echo "  currently retired           : $retired\n";
