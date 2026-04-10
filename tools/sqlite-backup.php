<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/sqlite_backup.php';

$dryRun = in_array('--dry-run', $argv ?? [], true);
$now = new DateTimeImmutable();

echo "SQLite Backup Job — " . $now->format('Y-m-d H:i:s') . ($dryRun ? ' [DRY RUN]' : '') . "\n";
echo str_repeat('-', 72) . "\n";

$summary = sqliteBackupRun([
    'dry_run' => $dryRun,
    'now' => $now,
]);

foreach ($summary['results'] as $dbKey => $result) {
    echo strtoupper($dbKey) . ': ' . strtoupper((string)$result['status']) . "\n";
    if (!empty($result['message'])) {
        echo "  Message: {$result['message']}\n";
    }
    if (!empty($result['backups'])) {
        foreach ($result['backups'] as $backup) {
            echo "  {$backup['period']}: {$backup['path']}\n";
            if (!empty($backup['mirror_path'])) {
                echo "    mirror: {$backup['mirror_path']}\n";
            }
        }
    }
}

echo str_repeat('-', 72) . "\n";
echo 'Overall: ' . strtoupper((string)$summary['overall_status']) . "\n";

exit(($summary['overall_status'] ?? 'failed') === 'success' || $dryRun ? 0 : 1);

