<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add person_id INTEGER column to partner_contacts.
 *
 * Phase 2b of the people.id migration (issue #78). partner_contacts.idir
 * is a logical pointer (no declared FK, since not all partner contacts
 * are people in our staff table) but it IS actively joined to people in
 * partner_view.php and course.php. The new person_id column resolves
 * (case-insensitively) for contacts who are also staff; stays NULL for
 * external partners.
 *
 * Idempotent. Safe to re-run.
 *
 * Run once:  php tools/migrate_partner_contacts_person_id.php
 *
 * Prerequisite: tools/migrate_people_id_surrogate.php must have run.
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

$peopleCols = array_column($db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('id', $peopleCols, true)) {
    echo "people.id is missing — run tools/migrate_people_id_surrogate.php first.\n";
    exit(1);
}

$cols = array_column($db->query("PRAGMA table_info(partner_contacts)")->fetchAll(PDO::FETCH_ASSOC), 'name');

if (!in_array('person_id', $cols, true)) {
    echo "Adding person_id column...\n";
    $db->exec("ALTER TABLE partner_contacts ADD COLUMN person_id INTEGER REFERENCES people(id)");
} else {
    echo "person_id already exists.\n";
}

$nullCount = (int)$db->query("SELECT COUNT(*) FROM partner_contacts WHERE person_id IS NULL AND idir IS NOT NULL AND idir != ''")->fetchColumn();
if ($nullCount > 0) {
    echo "Backfilling person_id for $nullCount row(s) with non-empty idir...\n";
    $db->exec("
        UPDATE partner_contacts
        SET person_id = (SELECT p.id FROM people p WHERE LOWER(p.IDIR) = LOWER(partner_contacts.idir))
        WHERE person_id IS NULL AND idir IS NOT NULL AND idir != ''
    ");
} else {
    echo "All linkable partner_contacts rows already have person_id.\n";
}

$totalWithIdir = (int)$db->query("SELECT COUNT(*) FROM partner_contacts WHERE idir IS NOT NULL AND idir != ''")->fetchColumn();
$linked = (int)$db->query("SELECT COUNT(*) FROM partner_contacts WHERE person_id IS NOT NULL")->fetchColumn();
$unlinkableExternal = (int)$db->query("SELECT COUNT(*) FROM partner_contacts WHERE idir IS NULL OR idir = ''")->fetchColumn();
$staleIdir = $totalWithIdir - $linked;
if ($staleIdir > 0) {
    echo "  $staleIdir partner_contacts row(s) have an idir that does not match any people row.\n";
    $rows = $db->query("SELECT id, partner_id, name, idir FROM partner_contacts WHERE person_id IS NULL AND idir IS NOT NULL AND idir != '' LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        echo "    id={$r['id']} partner={$r['partner_id']} name={$r['name']} idir={$r['idir']}\n";
    }
    if ($staleIdir > 20) {
        echo "    ... and " . ($staleIdir - 20) . " more (showing first 20)\n";
    }
}

$indexes = array_column($db->query("PRAGMA index_list(partner_contacts)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('idx_partner_contacts_person_id', $indexes, true)) {
    echo "Creating idx_partner_contacts_person_id...\n";
    $db->exec("CREATE INDEX idx_partner_contacts_person_id ON partner_contacts(person_id)");
} else {
    echo "Index already exists.\n";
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
            'name', NEW.name, 'title', NEW.title, 'role', NEW.role, 'added_at', NEW.added_at));
END
");

$db->exec("
CREATE TRIGGER audit_partner_contacts_upd AFTER UPDATE ON partner_contacts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('partner_contacts.updated', 'partner_contacts', CAST(NEW.id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'partner_id', OLD.partner_id, 'idir', OLD.idir, 'person_id', OLD.person_id, 'email', OLD.email,
                'name', OLD.name, 'title', OLD.title, 'role', OLD.role, 'added_at', OLD.added_at),
            json_object('id', NEW.id, 'partner_id', NEW.partner_id, 'idir', NEW.idir, 'person_id', NEW.person_id, 'email', NEW.email,
                'name', NEW.name, 'title', NEW.title, 'role', NEW.role, 'added_at', NEW.added_at)));
END
");

$db->exec("
CREATE TRIGGER audit_partner_contacts_del AFTER DELETE ON partner_contacts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('partner_contacts.deleted', 'partner_contacts', CAST(OLD.id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'partner_id', OLD.partner_id, 'idir', OLD.idir, 'person_id', OLD.person_id, 'email', OLD.email,
            'name', OLD.name, 'title', OLD.title, 'role', OLD.role, 'added_at', OLD.added_at));
END
");

$total = (int)$db->query("SELECT COUNT(*) FROM partner_contacts")->fetchColumn();

echo "\nMigration complete.\n";
echo "  partner_contacts rows total : $total\n";
echo "  with non-empty idir         : $totalWithIdir\n";
echo "  linked to people via id     : $linked\n";
echo "  external (no idir)          : $unlinkableExternal\n";
