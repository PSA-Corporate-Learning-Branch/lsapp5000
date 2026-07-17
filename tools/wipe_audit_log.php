<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * One-time pre-launch cleanup: wipe the audit_log.
 *
 * Before go-live the audit trail is entirely noise — CSV imports, ELM syncs,
 * migrations, and developer testing (no real users have acted yet). This clears
 * it so the production audit trail starts from a clean baseline at launch.
 *
 * It is safe to wipe: audit_log is a leaf (nothing has a foreign key into it)
 * and has no triggers on itself, so the delete is atomic. The table is populated
 * by AFTER-INSERT/UPDATE/DELETE triggers on the business tables, which keep
 * firing normally afterward — this only removes the accumulated history.
 *
 * What it does, in order:
 *   1. Takes a FULL timestamped snapshot of the database first (the net).
 *   2. Prompts for a typed confirmation (skip with --yes for scripted runs).
 *   3. DELETE FROM audit_log — the wipe.
 *   4. Resets the AUTOINCREMENT counter so real events start at id 1.
 *   5. VACUUM — reclaims the freed space (the JSON columns make audit_log large;
 *      the file will not shrink without this).
 *
 * Run this as the LAST step before launch, after all remaining imports/setup —
 * anything written afterward re-accumulates audit rows.
 *
 * Usage:
 *   php tools/wipe_audit_log.php          # interactive: type the confirmation
 *   php tools/wipe_audit_log.php --yes    # non-interactive (still backs up)
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/sqlite_backup.php';
require_once __DIR__ . '/../includes/logger.php';

$assumeYes = in_array('--yes', $argv, true) || in_array('-y', $argv, true);

$dbPath = DATABASE_PATH;
if (!is_file($dbPath)) {
    fwrite(STDERR, "Database not found at {$dbPath}\n");
    exit(1);
}

$before = (int)$db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();

echo "Audit log wipe\n";
echo "  database: {$dbPath}\n";
echo "  events currently in audit_log: " . number_format($before) . "\n\n";

if ($before === 0) {
    echo "audit_log is already empty — nothing to do.\n";
    exit(0);
}

// 1. Full snapshot BEFORE anything is touched.
$backupPath = dirname($dbPath) . DIRECTORY_SEPARATOR
    . 'course_management.pre-audit-wipe-' . date('Ymd-His') . '.db';
echo "Backing up the full database first...\n";
try {
    sqliteBackupCreateSnapshot($dbPath, $backupPath);
} catch (\Throwable $e) {
    fwrite(STDERR, "Backup failed, aborting (nothing was deleted): " . $e->getMessage() . "\n");
    exit(1);
}
echo "  snapshot written: {$backupPath}\n";
echo "  (restore with:  cp " . escapeshellarg($backupPath) . ' ' . escapeshellarg($dbPath) . ")\n\n";

// 2. Typed confirmation.
if (!$assumeYes) {
    echo "This permanently deletes all " . number_format($before) . " audit_log rows.\n";
    echo "Type 'WIPE AUDIT LOG' to confirm: ";
    $answer = trim((string)fgets(STDIN));
    if ($answer !== 'WIPE AUDIT LOG') {
        echo "Not confirmed — nothing was deleted. The backup snapshot above can be removed.\n";
        exit(1);
    }
}

// 3-5. Wipe, reset the AUTOINCREMENT high-water mark, reclaim space.
// VACUUM cannot run inside a transaction, so let PDO autocommit each statement.
$db->exec('DELETE FROM audit_log');
$db->exec("DELETE FROM sqlite_sequence WHERE name = 'audit_log'");
echo "\nReclaiming space (VACUUM)...\n";
$db->exec('VACUUM');

$after = (int)$db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();

app_log('info', 'audit_log wiped (pre-launch cleanup)', [
    'deleted' => $before,
    'remaining' => $after,
    'backup' => $backupPath,
]);

echo "\nDone.\n";
echo "  deleted:   " . number_format($before) . " events\n";
echo "  remaining: " . number_format($after) . "\n";
echo "  backup:    {$backupPath}\n";
if ($after !== 0) {
    fwrite(STDERR, "WARNING: audit_log is not empty ({$after} rows) — investigate before launch.\n");
    exit(1);
}
