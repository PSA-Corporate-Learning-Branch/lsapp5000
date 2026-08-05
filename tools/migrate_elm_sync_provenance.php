<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: ELM sync course provenance + notifications (issue #317).
 *
 *   1. Ensures the `syncbot` person exists (display name "Sync Bot") — the
 *      request-provenance identity for courses the ELM sync creates.
 *   2. Backfills `requested` / `requested_by_person_id` onto existing
 *      sync-created courses (course_id LIKE 'ELM_%') that lack them; the
 *      requested timestamp is recovered from the course_id itself
 *      (ELM_YYYYMMDDHHMMSS_NNNN), falling back to modified_at.
 *   3. Find-or-creates the "New Partner ELM Course Monitor" and
 *      "Telemetry Monitoring" function groups.
 *   4. Seeds the two notification templates if missing and wires + activates
 *      them (recipient_function_id is only set when currently NULL, so an
 *      admin's later re-wiring survives re-runs).
 *
 * Assign people to the two function groups via function-map.php — emails go
 * to members with an email address.
 *
 * Safe to run multiple times.
 *
 * Usage:
 *   php tools/migrate_elm_sync_provenance.php
 *   php tools/migrate_elm_sync_provenance.php --dry-run
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../sync/includes/course_sync_service.php';

$options = getopt('', ['dry-run']);
$dryRun  = isset($options['dry-run']);

// people / functions / email_templates all carry audit triggers.
$db->sqliteCreateFunction('audit_actor', fn () => 'migrate-elm-sync-provenance', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', fn (?string $oldJson, ?string $newJson): ?string => null, 2);

echo "=== ELM sync provenance + notifications migration (#317) ===\n";
echo $dryRun ? "Mode: DRY RUN (no changes)\n\n" : "\n";

// ----- 1. syncbot person -----
$botStmt = $db->query("SELECT id, first_name, last_name FROM people WHERE idir = 'syncbot' COLLATE NOCASE LIMIT 1");
$bot = $botStmt->fetch(PDO::FETCH_ASSOC);
if ($bot === false) {
    echo $dryRun ? "  - syncbot person ... would create\n" : '';
    $botId = $dryRun ? null : resolveSyncBotPersonId($db);
    if (!$dryRun) {
        echo "  - syncbot person ... created (id $botId)\n";
    }
} else {
    $botId = (int)$bot['id'];
    $blankName = trim((string)$bot['first_name']) === '' && trim((string)$bot['last_name']) === '';
    if ($blankName && !$dryRun) {
        resolveSyncBotPersonId($db); // backfills the display name
        echo "  - syncbot person ... exists (id $botId), display name set to 'Sync Bot'\n";
    } else {
        echo "  - syncbot person ... exists (id $botId)" . ($blankName ? ', would set display name' : '') . "\n";
    }
}

// ----- 2. Backfill provenance on sync-created courses -----
$rows = $db->query("
    SELECT course_id, requested, requested_by_person_id, modified_at
    FROM courses
    WHERE course_id LIKE 'ELM\_%' ESCAPE '\'
      AND (requested IS NULL OR requested = '' OR requested_by_person_id IS NULL)
")->fetchAll(PDO::FETCH_ASSOC);

if ($rows === []) {
    echo "  - provenance backfill ... nothing to backfill\n";
} elseif ($dryRun) {
    echo '  - provenance backfill ... would update ' . count($rows) . " course(s)\n";
} else {
    $update = $db->prepare("
        UPDATE courses
        SET requested = COALESCE(NULLIF(requested, ''), :requested),
            requested_by_person_id = COALESCE(requested_by_person_id, :bot)
        WHERE course_id = :course_id
    ");
    foreach ($rows as $row) {
        // ELM_20260724095027_0001 → 2026-07-24 09:50:27
        $stamp = (string)substr((string)$row['course_id'], 4, 14);
        $parsed = DateTimeImmutable::createFromFormat('YmdHis', $stamp);
        $requested = $parsed !== false
            ? $parsed->format('Y-m-d H:i:s')
            : (string)($row['modified_at'] ?: date('Y-m-d H:i:s'));
        $update->execute([
            ':requested' => $requested,
            ':bot'       => $botId,
            ':course_id' => $row['course_id'],
        ]);
        echo "  - provenance backfill ... {$row['course_id']} → requested $requested, Sync Bot\n";
    }
}

// ----- 3. Function groups -----
$functionIds = [];
foreach ([
    'New Partner ELM Course Monitor' => 'Receives an email whenever the ELM course sync adds a brand-new course to the catalog (partner submissions arriving via the PSA Learning System feed). Assign the people who should review new arrivals.',
    'Telemetry Monitoring' => 'Receives the ELM course sync run summary on every run — if these emails stop arriving, the sync has stopped running. Assign the people watching system health.',
] as $name => $description) {
    $stmt = $db->prepare('SELECT id FROM functions WHERE name = ?');
    $stmt->execute([$name]);
    $id = $stmt->fetchColumn();
    if ($id !== false) {
        $functionIds[$name] = (int)$id;
        echo "  - function '$name' ... exists (id $id)\n";
    } elseif ($dryRun) {
        echo "  - function '$name' ... would create\n";
    } else {
        $db->prepare('INSERT INTO functions (category, name, description) VALUES (?, ?, ?)')
           ->execute(['Technology Support', $name, $description]);
        $functionIds[$name] = (int)$db->lastInsertId();
        echo "  - function '$name' ... created (id {$functionIds[$name]})\n";
    }
}

// ----- 4. Templates: seed if missing, wire, activate -----
$templates = [
    'elm-sync-new-course'  => 'New Partner ELM Course Monitor',
    'elm-sync-run-summary' => 'Telemetry Monitoring',
];

if (!$dryRun) {
    // Seed rows exactly as schema.sql does, for databases created before them.
    $schema = file_get_contents(__DIR__ . '/../database/schema.sql');
    if ($schema !== false) {
        $start = strpos($schema, '-- ELM course sync notifications (#317).');
        $end = $start !== false ? strpos($schema, '-- Initial daily-digest allowlist', $start) : false;
        if ($start !== false && $end !== false) {
            $db->exec(substr($schema, $start, $end - $start));
        }
    }
}

foreach ($templates as $slug => $functionName) {
    $stmt = $db->prepare('SELECT id, recipient_function_id, is_active FROM email_templates WHERE slug = ?');
    $stmt->execute([$slug]);
    $template = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($template === false) {
        echo "  - template '$slug' ... " . ($dryRun ? "would seed + wire to '$functionName' + activate\n" : "MISSING after seed — check schema.sql\n");
        continue;
    }
    if ($dryRun) {
        echo "  - template '$slug' ... would wire to '$functionName' and activate\n";
        continue;
    }
    $db->prepare("
        UPDATE email_templates
        SET recipient_function_id = COALESCE(recipient_function_id, :fid), is_active = 1
        WHERE slug = :slug
    ")->execute([':fid' => $functionIds[$functionName] ?? null, ':slug' => $slug]);
    echo "  - template '$slug' ... wired to '$functionName', active\n";
}

echo "\nNext: assign members to both function groups in function-map.php — emails\n";
echo "go to members with an email address on file.\n";
echo "\nDone.\n";
