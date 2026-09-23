<?php

/**
 * Apply the analytics collection/restore contract to existing preview data.
 * Usage: php tools/analytics-privacy-upgrade.php [--snapshot=/absolute/file.sqlite]
 * Run during a quiet period: VACUUM needs the analytics writer lock and disk space.
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/analytics_db.php';
require_once __DIR__ . '/../includes/analytics_jobs_service.php';
require_once __DIR__ . '/../includes/sqlite_backup.php';

$options = getopt('', ['snapshot:']);
if (isset($options['snapshot'])) {
    $path = realpath((string)$options['snapshot']);
    if ($path === false || !is_file($path) || $path === realpath(ANALYTICS_DB_PATH)) {
        fwrite(STDERR, "Use an existing analytics snapshot file, separate from the live database.\n");
        exit(1);
    }
    // Validate before opening for writes; never create a new DB on a typo.
    sqliteBackupVerifySnapshot($path, ['hits', 'visitors', 'rollups', 'month_state', 'course_paths', 'log_files']);
    $snapshotDb = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    analyticsEnsureSchema($snapshotDb);
    $snapshotDb = null;
    sqliteBackupSanitizeSnapshot($path, analyticsSnapshotSanitizeSql());
    echo "Snapshot sanitized and compacted: $path\n";
    exit(0);
}

$aDb = getAnalyticsDb();
$settings = analyticsLoadSettings();
$today = date('Y-m-d');
$before = date('Y-m-d', (int)strtotime($today . ' -' . $settings['horizon_days'] . ' days'));
analyticsWriteTransaction($aDb, function () use ($aDb): void {
    foreach (analyticsMinimizeMetadataSql() as $sql) {
        $aDb->exec($sql);
    }
});
$expired = analyticsExpireIdentity($aDb, $before, $today);
$aDb->exec("DELETE FROM visitors WHERE idir_pending IS NULL AND NOT EXISTS (SELECT 1 FROM hits WHERE hits.visitor_key = visitors.visitor_key)");
$aDb->exec('VACUUM');
$aDb->exec('PRAGMA wal_checkpoint(TRUNCATE)');
echo "Live analytics collection contract applied and compacted; $expired expired identities removed. Collection settings unchanged.\n";
