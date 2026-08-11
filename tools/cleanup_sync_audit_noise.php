<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * One-time cleanup: delete the modified_at-only audit rows the ELM course
 * sync flooded the audit log with (#397).
 *
 * applyMatchedCourse() ran its UPDATE unconditionally, so every sync run
 * bumped modified_at on every matched course (~350) whether anything changed
 * or not, and the courses audit trigger dutifully logged each bump. Prod
 * carried ~2,357 such rows by 2026-08-10. They record nothing an audit log
 * needs (sync_runs already records that the sync ran) and bury real history.
 *
 * The delete is scoped to exactly the no-op signature and nothing else:
 *   - actor 'elm-course-sync', entity_type 'courses', action 'update'
 *   - changes_json contains modified_at and NO other key
 * Rows with a second changed field, another actor, another entity, or a NULL
 * payload are real history and survive. The sync no longer writes no-op
 * UPDATEs, so this cannot recur.
 *
 * Idempotent.
 *
 * Run once:  php tools/cleanup_sync_audit_noise.php
 *            php tools/cleanup_sync_audit_noise.php --dry-run
 */

require_once __DIR__ . '/../includes/config.php';

$options = getopt('', ['dry-run', 'db:']);
$dryRun = isset($options['dry-run']);
$dbFile = $options['db'] ?? DATABASE_PATH;

if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$noiseWhere = "
    actor = 'elm-course-sync'
    AND entity_type = 'courses'
    AND action = 'update'
    AND changes_json IS NOT NULL
    AND json_extract(changes_json, '$.modified_at') IS NOT NULL
    AND (SELECT COUNT(*) FROM json_each(changes_json)) = 1
";

$total = (int) $db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn();
$noise = (int) $db->query("SELECT COUNT(*) FROM audit_log WHERE $noiseWhere")->fetchColumn();

echo "Audit rows total: $total\n";
echo "modified_at-only rows from elm-course-sync: $noise\n";

if ($dryRun) {
    echo "Would delete: $noise (dry run — nothing changed)\n";
    exit(0);
}

$deleted = (int) $db->exec("DELETE FROM audit_log WHERE $noiseWhere");
$remaining = (int) $db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn();

echo "Deleted: $deleted\n";
echo "Audit rows remaining: $remaining\n";
