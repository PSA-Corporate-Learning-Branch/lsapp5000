<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: ELM enrolment sync heartbeat (issue #318).
 *
 * Seeds the `elm-enrolment-sync-heartbeat` template if missing, wires it to
 * the "Telemetry Monitoring" function group (find-or-create by name — shared
 * with the course sync heartbeat from #317), and activates it. From then on
 * every enrolment sync run emails the group; silence means the sync stopped.
 *
 * Safe to run multiple times. recipient_function_id is only set when
 * currently NULL, so an admin's re-wiring survives re-runs.
 *
 * Usage:
 *   php tools/migrate_enrolment_sync_heartbeat.php
 *   php tools/migrate_enrolment_sync_heartbeat.php --dry-run
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

$options = getopt('', ['dry-run']);
$dryRun  = isset($options['dry-run']);

$db->sqliteCreateFunction('audit_actor', fn () => 'migrate-enrolment-sync-heartbeat', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', fn (?string $oldJson, ?string $newJson): ?string => null, 2);

echo "=== Enrolment sync heartbeat migration (#318) ===\n";
echo $dryRun ? "Mode: DRY RUN (no changes)\n\n" : "\n";

// ----- Telemetry Monitoring function group -----
$functionName = 'Telemetry Monitoring';
$stmt = $db->prepare('SELECT id FROM functions WHERE name = ?');
$stmt->execute([$functionName]);
$functionId = $stmt->fetchColumn();
if ($functionId !== false) {
    echo "  - function '$functionName' ... exists (id $functionId)\n";
} elseif ($dryRun) {
    echo "  - function '$functionName' ... would create\n";
} else {
    $db->prepare('INSERT INTO functions (category, name, description) VALUES (?, ?, ?)')
       ->execute([
           'Technology Support',
           $functionName,
           'Receives the ELM sync run summaries on every run — if these emails stop arriving, the syncs have stopped running. Assign the people watching system health.',
       ]);
    $functionId = (int)$db->lastInsertId();
    echo "  - function '$functionName' ... created (id $functionId)\n";
}

// ----- Template: seed if missing (from schema.sql, no drift), wire, activate -----
if (!$dryRun) {
    $schema = file_get_contents(__DIR__ . '/../database/schema.sql');
    if ($schema !== false) {
        $start = strpos($schema, '-- ELM course sync notifications (#317).');
        $end = $start !== false ? strpos($schema, '-- Initial daily-digest allowlist', $start) : false;
        if ($start !== false && $end !== false) {
            $db->exec(substr($schema, $start, $end - $start));
        }
    }
}

$stmt = $db->prepare('SELECT id FROM email_templates WHERE slug = ?');
$stmt->execute(['elm-enrolment-sync-heartbeat']);
if ($stmt->fetchColumn() === false) {
    echo "  - template 'elm-enrolment-sync-heartbeat' ... " . ($dryRun ? "would seed + wire + activate\n" : "MISSING after seed — check schema.sql\n");
} elseif ($dryRun) {
    echo "  - template 'elm-enrolment-sync-heartbeat' ... would wire to '$functionName' and activate\n";
} else {
    $db->prepare("
        UPDATE email_templates
        SET recipient_function_id = COALESCE(recipient_function_id, :fid), is_active = 1
        WHERE slug = 'elm-enrolment-sync-heartbeat'
    ")->execute([':fid' => $functionId === false ? null : (int)$functionId]);
    echo "  - template 'elm-enrolment-sync-heartbeat' ... wired to '$functionName', active\n";
}

echo "\nDone.\n";
