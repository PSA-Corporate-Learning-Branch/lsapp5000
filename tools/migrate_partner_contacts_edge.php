<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: narrow partner_contacts to an edge table.
 *
 * Issue #453 phase 3b. Drops idir/name/email/title — a second copy of an
 * identity that lives on `people` — leaving (partner_id, person_id, role,
 * added_at, retired_at), and makes person_id NOT NULL.
 *
 * The duplicate columns were not merely untidy. LearningHUB authorization joins
 * through person_id, so a contact row could carry a complete-looking identity
 * and grant nothing at all; that is exactly how 48 contacts, including CIRMO's
 * administrator, were approved and then locked out. Removing the copy removes
 * the state where a row can look right and be wrong.
 *
 * A full table rebuild, because SQLite cannot drop a column constraint in place.
 *
 * PRECONDITION, enforced: every contact must already resolve to a person. The
 * backfill (tools/backfill_partner_contact_people.php) reports contacts the
 * demographic API cannot resolve rather than inventing rows for them, so those
 * may still be sitting unlinked. This refuses to run while any exist and names
 * them — deciding what to do with an unresolvable contact is a human's call,
 * not something a migration should guess at.
 *
 * Idempotent. Safe to re-run.
 *
 *   php tools/migrate_partner_contacts_edge.php            # report only
 *   php tools/migrate_partner_contacts_edge.php --apply
 */

require_once __DIR__ . '/../includes/config.php';

$apply = in_array('--apply', $argv ?? [], true);

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA foreign_keys = ON');

$db->sqliteCreateFunction('audit_actor', fn () => 'migrate_partner_contacts_edge', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    if ($oldJson === null || $newJson === null) {
        return null;
    }
    $old = json_decode($oldJson, true) ?? [];
    $new = json_decode($newJson, true) ?? [];
    $diff = [];
    foreach ($old as $key => $val) {
        if ((string)($val ?? '') !== (string)($new[$key] ?? '')) {
            $diff[$key] = ['old' => $val, 'new' => $new[$key] ?? null];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

$columns = array_column($db->query("PRAGMA table_info(partner_contacts)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!$columns) {
    fwrite(STDERR, "partner_contacts table not found. Aborting.\n");
    exit(1);
}

if (!in_array('idir', $columns, true) && !in_array('name', $columns, true)) {
    echo "partner_contacts is already narrowed. Nothing to do.\n";
    exit(0);
}

$total = (int)$db->query("SELECT COUNT(*) FROM partner_contacts")->fetchColumn();
$unlinked = $db->query(
    "SELECT id, partner_id, idir, name, email, retired_at
       FROM partner_contacts WHERE person_id IS NULL ORDER BY retired_at IS NULL DESC, id"
)->fetchAll(PDO::FETCH_ASSOC);

echo ($apply ? 'APPLY' : 'DRY-RUN') . " — narrow partner_contacts to an edge (#453 phase 3b)\n";
echo str_repeat('-', 66) . "\n";
echo "  contacts total : {$total}\n";
echo '  unlinked       : ' . count($unlinked) . "\n";

if ($unlinked) {
    echo "\nEvery contact must resolve to a person before person_id can be NOT NULL.\n";
    echo "These do not:\n\n";
    foreach ($unlinked as $row) {
        printf(
            "  id=%-5d partner=%-5s idir=%-12s %-28s %s\n",
            $row['id'],
            (string)$row['partner_id'],
            (string)($row['idir'] ?: '(none)'),
            (string)($row['name'] ?: '(no name)'),
            $row['retired_at'] ? 'RETIRED' : 'active'
        );
    }
    echo "\nResolve each one first — any of:\n";
    echo "  - run tools/backfill_partner_contact_people.php --apply (links what the directory can resolve)\n";
    echo "  - correct a wrong IDIR on the partners admin page, which now creates the person\n";
    echo "  - retire or delete a contact who is no longer real\n";
    echo "\nAborting: deciding what an unresolvable contact means is not a migration's call.\n";
    exit(1);
}

if (!$apply) {
    echo "\nAll contacts resolve to a person. Pass --apply to commit.\n";
    exit(0);
}

$db->beginTransaction();
try {
    echo "\nRebuilding partner_contacts...\n";

    $db->exec("DROP TRIGGER IF EXISTS audit_partner_contacts_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_partner_contacts_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_partner_contacts_del");

    $db->exec("
        CREATE TABLE partner_contacts_new (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            partner_id INTEGER,
            person_id INTEGER NOT NULL REFERENCES people(id),
            role TEXT,
            added_at TEXT,
            retired_at TEXT,
            FOREIGN KEY (partner_id) REFERENCES partners(id)
        )
    ");

    $db->exec("
        INSERT INTO partner_contacts_new (id, partner_id, person_id, role, added_at, retired_at)
        SELECT id, partner_id, person_id, role, added_at, retired_at FROM partner_contacts
    ");

    $db->exec("DROP TABLE partner_contacts");
    $db->exec("ALTER TABLE partner_contacts_new RENAME TO partner_contacts");

    $db->exec("CREATE INDEX IF NOT EXISTS idx_partner_contacts_person_id ON partner_contacts(person_id)");

    // One ACTIVE contact per person per partner. Partial so history does not
    // block a genuine return after someone is retired and re-added.
    $dupes = $db->query(
        "SELECT partner_id, person_id, COUNT(*) n
           FROM partner_contacts WHERE retired_at IS NULL
          GROUP BY partner_id, person_id HAVING COUNT(*) > 1"
    )->fetchAll(PDO::FETCH_ASSOC);
    if ($dupes) {
        $db->rollBack();
        fwrite(STDERR, "Duplicate active contacts block the unique index; nothing was changed:\n"
            . json_encode($dupes) . "\n");
        exit(1);
    }
    $db->exec(
        "CREATE UNIQUE INDEX IF NOT EXISTS uq_partner_contacts_active
            ON partner_contacts(partner_id, person_id) WHERE retired_at IS NULL"
    );

    // Recreated to match database/schema.sql, minus the dropped columns — the
    // triggers use explicit column lists, so a stale one would reference a
    // column that no longer exists.
    $db->exec("
CREATE TRIGGER audit_partner_contacts_ins AFTER INSERT ON partner_contacts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('partner_contacts.inserted', 'partner_contacts', CAST(NEW.id AS TEXT), 'insert',
        audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'partner_id', NEW.partner_id, 'person_id', NEW.person_id,
            'role', NEW.role, 'added_at', NEW.added_at, 'retired_at', NEW.retired_at));
END
    ");
    $db->exec("
CREATE TRIGGER audit_partner_contacts_upd AFTER UPDATE ON partner_contacts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('partner_contacts.updated', 'partner_contacts', CAST(NEW.id AS TEXT), 'update',
        audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'partner_id', OLD.partner_id, 'person_id', OLD.person_id,
                'role', OLD.role, 'added_at', OLD.added_at, 'retired_at', OLD.retired_at),
            json_object('id', NEW.id, 'partner_id', NEW.partner_id, 'person_id', NEW.person_id,
                'role', NEW.role, 'added_at', NEW.added_at, 'retired_at', NEW.retired_at)));
END
    ");
    $db->exec("
CREATE TRIGGER audit_partner_contacts_del AFTER DELETE ON partner_contacts BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('partner_contacts.deleted', 'partner_contacts', CAST(OLD.id AS TEXT), 'delete',
        audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'partner_id', OLD.partner_id, 'person_id', OLD.person_id,
            'role', OLD.role, 'added_at', OLD.added_at, 'retired_at', OLD.retired_at));
END
    ");

    // Scoped to the table this migration touches. A bare foreign_key_check walks
    // the whole database, and production carries pre-existing orphans elsewhere
    // (#462) — enough to roll back a correct migration.
    $violations = $db->query("PRAGMA foreign_key_check('partner_contacts')")->fetchAll(PDO::FETCH_ASSOC);
    if ($violations) {
        $db->rollBack();
        fwrite(STDERR, 'partner_contacts foreign key violations, rolled back: ' . json_encode($violations) . "\n");
        exit(1);
    }

    $db->commit();

    $after = (int)$db->query("SELECT COUNT(*) FROM partner_contacts")->fetchColumn();
    echo "  Rebuilt. Indexes and audit triggers recreated.\n";
    echo "\nMigration complete.\n";
    echo "  contacts before : {$total}\n";
    echo "  contacts after  : {$after}\n";
    if ($after !== $total) {
        echo "  WARNING: row count changed — investigate before trusting this.\n";
    }
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "Migration failed, nothing changed: " . $e->getMessage() . "\n");
    exit(1);
}
