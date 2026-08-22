<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: fold partner contact requests into `access_requests`.
 *
 * Issue #453 phase 4 part 2. Partner contact requests lived in
 * storage/partner_contact_requests.json, approved by ARRAY INDEX (`req_index`
 * plus `array_splice`): two reviewers acting at once spliced the wrong row,
 * dismissed requests vanished without trace, and nothing was audited.
 *
 * This is a full table rebuild rather than an ALTER, because the old
 * `idir TEXT NOT NULL UNIQUE` has to go and SQLite cannot drop a constraint in
 * place. One row per person cannot express the new shape: a CLPA may administer
 * two partners, and a partner request must be able to coexist with that same
 * person's staff onboarding request.
 *
 * The replacement is a UNIQUE INDEX on (idir, kind, COALESCE(partner_id, 0)).
 * COALESCE is load-bearing: SQLite treats NULLs as distinct in a unique index,
 * so a plain UNIQUE(idir, kind, partner_id) would not constrain staff rows at
 * all — partner_id is NULL for every one of them — and onboarding.php reads its
 * single row with LIMIT 1.
 *
 * Pending entries in the JSON file are imported; the file is left on disk rather
 * than deleted, so a bad run can be re-read. Delete it by hand once the Requests
 * tab looks right.
 *
 * Idempotent. Safe to re-run.
 *
 *   php tools/migrate_access_requests_kind.php            # report only
 *   php tools/migrate_access_requests_kind.php --apply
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
// Without this a stale partner_id from the legacy file imports cleanly while
// pointing at a partner that no longer exists.
$db->exec('PRAGMA foreign_keys = ON');

$db->sqliteCreateFunction('audit_actor', fn () => 'migrate_access_requests_kind', 0);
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

$columns = array_column($db->query("PRAGMA table_info(access_requests)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!$columns) {
    fwrite(STDERR, "access_requests table not found. Aborting.\n");
    exit(1);
}

$alreadyMigrated = in_array('kind', $columns, true);

// Fail closed on the legacy file. `json_decode(...) ?: []` made malformed or
// unreadable JSON indistinguishable from a valid empty queue, so --apply could
// report "0 imported", succeed, and leave the deployed code no longer reading
// the file — losing every pending request with nothing to show for it.
$requestsFile = STORAGE_DIR . 'partner_contact_requests.json';
$pending = [];
if (file_exists($requestsFile)) {
    $raw = file_get_contents($requestsFile);
    if ($raw === false) {
        fwrite(STDERR, "Could not read {$requestsFile}. Aborting rather than importing nothing.\n");
        exit(1);
    }
    if (trim($raw) === '') {
        $pending = [];
    } else {
        $decoded = json_decode($raw, true);
        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            fwrite(STDERR, "{$requestsFile} is not valid JSON (" . json_last_error_msg() . "). Aborting.\n");
            exit(1);
        }
        if (!is_array($decoded)) {
            fwrite(STDERR, "{$requestsFile} does not contain a list of requests. Aborting.\n");
            exit(1);
        }
        $pending = $decoded;
    }
}

echo ($apply ? 'APPLY' : 'DRY-RUN') . " — access_requests fold (#453 phase 4)\n";
echo str_repeat('-', 60) . "\n";
echo '  table rebuild      : ' . ($alreadyMigrated ? 'already done' : 'required') . "\n";
echo '  existing rows      : ' . (int)$db->query("SELECT COUNT(*) FROM access_requests")->fetchColumn() . "\n";
echo '  JSON requests found: ' . count($pending) . "\n";

if (!$apply) {
    echo "\nDry run only — pass --apply to commit.\n";
    exit(0);
}

$db->beginTransaction();
try {
    if (!$alreadyMigrated) {
        echo "\nRebuilding access_requests...\n";

        $db->exec("DROP TRIGGER IF EXISTS audit_access_requests_ins");
        $db->exec("DROP TRIGGER IF EXISTS audit_access_requests_upd");
        $db->exec("DROP TRIGGER IF EXISTS audit_access_requests_del");

        $db->exec("
            CREATE TABLE access_requests_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                idir TEXT NOT NULL,
                kind TEXT NOT NULL DEFAULT 'staff'
                    CHECK(kind IN ('staff', 'partner_contact')),
                partner_id INTEGER REFERENCES partners(id),
                name TEXT,
                email TEXT,
                title TEXT,
                phone TEXT,
                department TEXT,
                division TEXT,
                branch TEXT,
                api_response_json TEXT,
                status TEXT NOT NULL DEFAULT 'Pending'
                    CHECK(status IN ('Pending', 'Approved', 'Denied')),
                reviewed_by TEXT,
                reviewed_at TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )
        ");

        // Every existing row is a staff onboarding request by definition — the
        // partner queue was never in this table.
        $db->exec("
            INSERT INTO access_requests_new
                (id, idir, kind, partner_id, name, email, title, phone, department,
                 division, branch, api_response_json, status, reviewed_by, reviewed_at, created_at)
            SELECT id, idir, 'staff', NULL, name, email, title, phone, department,
                   division, branch, api_response_json, status, reviewed_by, reviewed_at, created_at
              FROM access_requests
        ");

        $db->exec("DROP TABLE access_requests");
        $db->exec("ALTER TABLE access_requests_new RENAME TO access_requests");

        $db->exec("CREATE INDEX IF NOT EXISTS idx_access_requests_status ON access_requests(status)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_access_requests_idir ON access_requests(idir)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_access_requests_kind ON access_requests(kind, status)");
        $db->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS uq_access_requests_scope
                ON access_requests(idir COLLATE NOCASE, kind, COALESCE(partner_id, 0))"
        );

        // Recreated to match database/schema.sql, including the new columns —
        // the triggers use explicit column lists, so anything omitted here is
        // silently dropped from the audit trail.
        $db->exec("
CREATE TRIGGER audit_access_requests_ins AFTER INSERT ON access_requests BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('access_request.inserted', 'access_requests', NEW.id, 'insert', audit_actor(), audit_ip(),
        json_object('idir', NEW.idir, 'kind', NEW.kind, 'partner_id', NEW.partner_id,
            'name', NEW.name, 'email', NEW.email,
            'division', NEW.division, 'status', NEW.status));
END
        ");
        $db->exec("
CREATE TRIGGER audit_access_requests_upd AFTER UPDATE ON access_requests BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('access_request.updated', 'access_requests', NEW.id, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('idir', OLD.idir, 'kind', OLD.kind, 'partner_id', OLD.partner_id,
                'name', OLD.name, 'status', OLD.status,
                'reviewed_by', OLD.reviewed_by, 'reviewed_at', OLD.reviewed_at),
            json_object('idir', NEW.idir, 'kind', NEW.kind, 'partner_id', NEW.partner_id,
                'name', NEW.name, 'status', NEW.status,
                'reviewed_by', NEW.reviewed_by, 'reviewed_at', NEW.reviewed_at)));
END
        ");
        $db->exec("
CREATE TRIGGER audit_access_requests_del AFTER DELETE ON access_requests BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('access_request.deleted', 'access_requests', OLD.id, 'delete', audit_actor(), audit_ip(),
        json_object('idir', OLD.idir, 'kind', OLD.kind, 'partner_id', OLD.partner_id,
            'name', OLD.name, 'status', OLD.status));
END
        ");
        echo "  Rebuilt, indexes and audit triggers recreated.\n";
    }

    $imported = 0;
    $skipped = [];
    $insert = $db->prepare(
        "INSERT INTO access_requests (idir, kind, partner_id, name, email, title, status, created_at)
         VALUES (?, 'partner_contact', ?, ?, ?, ?, 'Pending', ?)"
    );
    $dupe = $db->prepare(
        "SELECT COUNT(*) FROM access_requests
          WHERE kind = 'partner_contact' AND partner_id = ? AND idir = ? COLLATE NOCASE"
    );
    $partnerExists = $db->prepare("SELECT COUNT(*) FROM partners WHERE id = ?");

    foreach ($pending as $req) {
        $idir = strtolower(trim((string)($req['idir'] ?? '')));
        $partnerId = (int)($req['partner_id'] ?? 0);
        $name = trim((string)($req['name'] ?? ''));

        if ($idir === '' || $partnerId === 0 || $name === '') {
            $skipped[] = ['reason' => 'missing idir, partner_id or name', 'row' => $req];
            continue;
        }

        $partnerExists->execute([$partnerId]);
        if ((int)$partnerExists->fetchColumn() === 0) {
            $skipped[] = ['reason' => "partner {$partnerId} does not exist", 'row' => $req];
            continue;
        }
        $dupe->execute([$partnerId, $idir]);
        if ((int)$dupe->fetchColumn() > 0) {
            continue;
        }

        $created = (string)($req['timestamp'] ?? '');
        $created = $created !== '' ? date('Y-m-d H:i:s', strtotime($created) ?: time()) : date('Y-m-d H:i:s');

        $insert->execute([
            $idir,
            $partnerId,
            $name,
            trim((string)($req['email'] ?? '')),
            trim((string)($req['title'] ?? '')),
            $created,
        ]);
        $imported++;
    }

    // Scoped to the table this migration touches, NOT the whole database. A bare
    // `PRAGMA foreign_key_check` walks every table, and production carries
    // pre-existing orphans in classes_people, classes_notes and
    // courses_hosting_platforms — unrelated to this change, but enough to roll
    // back a migration that is otherwise perfectly correct. Verified: the
    // unscoped form aborts on a copy of production.
    $violations = $db->query("PRAGMA foreign_key_check('access_requests')")->fetchAll(PDO::FETCH_ASSOC);
    if ($violations) {
        $db->rollBack();
        fwrite(STDERR, 'access_requests foreign key violations after migration, rolled back: '
            . json_encode($violations) . "\n");
        exit(1);
    }

    $db->commit();

    echo "\nMigration complete.\n";
    echo "  JSON requests imported: {$imported}\n";
    if ($skipped) {
        echo '  Skipped (incomplete)  : ' . count($skipped) . "\n";
        foreach ($skipped as $entry) {
            echo '    - ' . $entry['reason'] . ': ' . json_encode($entry['row']) . "\n";
        }
    }
    $counts = $db->query("SELECT kind, status, COUNT(*) n FROM access_requests GROUP BY kind, status")
        ->fetchAll(PDO::FETCH_ASSOC);
    foreach ($counts as $row) {
        printf("  %-16s %-10s %d\n", $row['kind'], $row['status'], $row['n']);
    }
    echo "\nThe JSON file is left in place. Delete it once the Requests tab looks right:\n";
    echo "  {$requestsFile}\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "Migration failed, nothing changed: " . $e->getMessage() . "\n");
    exit(1);
}
