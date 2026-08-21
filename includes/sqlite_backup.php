<?php

// All unlink() calls in this file operate on server-controlled paths derived
// from config constants (BACKUPS_DIR, SQLITE_BACKUP_MIRROR_DIR) and internal
// temp filenames. No user input flows into any file path.

require_once __DIR__ . '/config.php';

/**
 * Default registry of SQLite databases managed by the backup task.
 *
 * @return array<string, array{
 *   label: string,
 *   path: string,
 *   required_tables: list<string>,
 *   required: bool,
 *   sanitize_sql?: list<string>
 * }>
 */
function sqliteBackupRegistry(): array
{
    $isTest = defined('TEST_MODE') && TEST_MODE;
    $testMainPath = $isTest ? (getenv('LSAPP_TEST_DB_PATH') ?: '') : '';
    $testNewsletterPath = $isTest ? (getenv('LSAPP_TEST_NEWSLETTER_DB_PATH') ?: '') : '';
    $testContentPath = $isTest ? (getenv('LSAPP_TEST_CONTENT_INVENTORY_DB_PATH') ?: '') : '';
    $testSurveysPath = $isTest ? (getenv('LSAPP_TEST_SURVEYS_DB_PATH') ?: '') : '';
    $testAnalyticsPath = $isTest ? (getenv('LSAPP_TEST_ANALYTICS_DB_PATH') ?: '') : '';

    return [
        'main' => [
            'label' => 'Main Application Database',
            'path' => $testMainPath ?: DATABASE_PATH,
            'required_tables' => ['people', 'courses', 'classes', 'scheduled_tasks'],
            'required' => true,
        ],
        'newsletters' => [
            'label' => 'Newsletter Database',
            'path' => $testNewsletterPath ?: NEWSLETTER_DB_PATH,
            'required_tables' => ['newsletters', 'subscriptions', 'email_campaigns', 'email_queue'],
            'required' => false,
        ],
        'content_inventory' => [
            'label' => 'Content Inventory Database',
            'path' => $testContentPath ?: CONTENT_INVENTORY_DB_PATH,
            'required_tables' => ['files', 'deletion_queue'],
            'required' => false,
        ],
        'surveys' => [
            'label' => 'Surveys Database',
            'path' => $testSurveysPath ?: SURVEYS_DB_PATH,
            'required_tables' => ['surveys', 'responses', 'sync_runs'],
            'required' => false,
        ],
        // Frozen rollups hold unique-visitor counts that exist nowhere else:
        // the keys behind them are destroyed by design and were never in the
        // IIS logs, so this database cannot be rebuilt by re-ingesting. It is
        // the one secondary database with genuinely unrecoverable content.
        // The only database here whose snapshot is reduced before it is kept.
        // Backups are retained for up to 12 months, which would otherwise
        // preserve whatever was identifiable on the day each snapshot was
        // taken — plaintext IDIRs pending resolution, live visitor keys,
        // division and branch — for a year, long past the 7-day IDIR TTL and
        // the 35-day de-identification horizon those fields are promised.
        //
        // What is kept is what a restore genuinely cannot rebuild: the frozen
        // rollups (their visitor keys are destroyed by design and were never
        // in the IIS logs), month_state (without the freeze facts a restore
        // would recompute frozen months from destroyed keys and get zero),
        // the ingest cursors (without them a restore re-reads every log and
        // `hits` has no unique constraint to catch the duplicates), the
        // attribution rules, and the hits themselves minus their identity.
        'analytics' => [
            'label' => 'Front-end Analytics Database',
            'path' => $testAnalyticsPath ?: ANALYTICS_DB_PATH,
            'required_tables' => ['hits', 'rollups', 'month_state'],
            'required' => false,
            'sanitize_sql' => [
                'DELETE FROM visitors',
                'UPDATE hits SET visitor_key = NULL, division = NULL, branch = NULL',
                // Deleting rows only unlinks them; without VACUUM the old
                // pages stay readable in the snapshot file.
                'VACUUM',
            ],
        ],
    ];
}

/**
 * @return array{daily: int, weekly: int, monthly: int}
 */
function sqliteBackupRetentionPolicy(): array
{
    return [
        'daily' => SQLITE_BACKUP_DAILY_RETENTION,
        'weekly' => SQLITE_BACKUP_WEEKLY_RETENTION,
        'monthly' => SQLITE_BACKUP_MONTHLY_RETENTION,
    ];
}

function sqliteBackupRootDir(): string
{
    return normalizePath(BACKUPS_DIR . 'sqlite' . DIRECTORY_SEPARATOR);
}

function sqliteBackupStatusPath(?string $rootDir = null): string
{
    $rootDir = rtrim($rootDir ?? sqliteBackupRootDir(), '/\\') . DIRECTORY_SEPARATOR;
    return $rootDir . 'backup-status.json';
}

/**
 * @return list<string>
 */
function sqliteBackupKnownDatabaseKeys(): array
{
    return array_keys(sqliteBackupRegistry());
}

/**
 * @return list<string>
 */
function sqliteBackupPeriodsForTime(\DateTimeImmutable $now): array
{
    $periods = ['daily'];

    if ($now->format('w') === '0') {
        $periods[] = 'weekly';
    }
    if ($now->format('j') === '1') {
        $periods[] = 'monthly';
    }

    return $periods;
}

/**
 * @return array{directory: string, basename: string, path: string}
 */
function sqliteBackupTarget(string $rootDir, string $dbKey, string $period, \DateTimeImmutable $now): array
{
    $rootDir = rtrim($rootDir, '/\\') . DIRECTORY_SEPARATOR;
    $directory = $rootDir . $dbKey . DIRECTORY_SEPARATOR . $period . DIRECTORY_SEPARATOR;

    $basename = match ($period) {
        'daily' => $dbKey . '-' . $now->format('Ymd-His') . '.sqlite',
        'weekly' => $dbKey . '-week-' . $now->format('o-\WW') . '.sqlite',
        'monthly' => $dbKey . '-month-' . $now->format('Y-m') . '.sqlite',
        default => throw new InvalidArgumentException("Unknown backup period: $period"),
    };

    return [
        'directory' => $directory,
        'basename' => $basename,
        'path' => $directory . $basename,
    ];
}

function sqliteBackupEnsureDir(string $path): void
{
    if (!is_dir($path) && !mkdir($path, 0775, true) && !is_dir($path)) {
        throw new RuntimeException("Failed to create directory: $path");
    }
}

function sqliteBackupWriteJson(string $path, array $data): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException("Failed to encode JSON for: $path");
    }

    $tmpPath = $path . '.tmp';
    if (file_put_contents($tmpPath, $json . PHP_EOL) === false) {
        throw new RuntimeException("Failed to write JSON file: $path");
    }
    if (!rename($tmpPath, $path)) {
        @unlink($tmpPath); // nosemgrep: php.lang.security.unlink-use.unlink-use
        throw new RuntimeException("Failed to finalize JSON file: $path");
    }
}

function sqliteBackupCreateSnapshot(string $sourcePath, string $destinationPath): void
{
    $source = new SQLite3($sourcePath, SQLITE3_OPEN_READONLY);
    $destination = new SQLite3($destinationPath, SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE);
    $source->busyTimeout(5000);
    $destination->busyTimeout(5000);

    try {
        $result = $source->backup($destination);
        if ($result === false) {
            throw new RuntimeException("SQLite backup API returned false for source: $sourcePath");
        }
    } finally {
        $destination->close();
        $source->close();
    }
}

/**
 * Reduce a freshly-created snapshot in place, before it is verified and kept.
 *
 * Operates only on the copy: the live database is never touched. Used for
 * databases holding data whose retention promise is shorter than the backup
 * retention policy.
 *
 * @param list<string> $statements
 */
function sqliteBackupSanitizeSnapshot(string $snapshotPath, array $statements): void
{
    if ($statements === []) {
        return;
    }
    $db = new SQLite3($snapshotPath, SQLITE3_OPEN_READWRITE);
    $db->busyTimeout(5000);
    try {
        foreach ($statements as $sql) {
            if ($db->exec($sql) === false) {
                throw new RuntimeException("Snapshot sanitisation failed on: $sql");
            }
        }
    } finally {
        $db->close();
    }
}

/**
 * @return array{
 *   path: string,
 *   bytes: int,
 *   wal_bytes: int,
 *   shm_bytes: int,
 *   page_size: int,
 *   page_count: int,
 *   freelist_count: int
 * }
 */
function sqliteBackupInspectDatabaseFile(string $databasePath): array
{
    $db = new SQLite3($databasePath, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(5000);

    try {
        return [
            'path' => $databasePath,
            'bytes' => filesize($databasePath) ?: 0,
            'wal_bytes' => file_exists($databasePath . '-wal') ? (filesize($databasePath . '-wal') ?: 0) : 0,
            'shm_bytes' => file_exists($databasePath . '-shm') ? (filesize($databasePath . '-shm') ?: 0) : 0,
            'page_size' => (int)$db->querySingle('PRAGMA page_size'),
            'page_count' => (int)$db->querySingle('PRAGMA page_count'),
            'freelist_count' => (int)$db->querySingle('PRAGMA freelist_count'),
        ];
    } finally {
        $db->close();
    }
}

/**
 * @param list<string> $requiredTables
 * @return array{
 *   integrity_check: string,
 *   table_count: int,
 *   tables: list<string>,
 *   missing_tables: list<string>,
 *   page_size: int,
 *   page_count: int,
 *   freelist_count: int
 * }
 */
function sqliteBackupVerifySnapshot(string $backupPath, array $requiredTables): array
{
    $db = new SQLite3($backupPath, SQLITE3_OPEN_READONLY);
    $db->busyTimeout(5000);

    try {
        $integrity = (string)$db->querySingle('PRAGMA integrity_check');
        if (strtolower($integrity) !== 'ok') {
            throw new RuntimeException("Integrity check failed for backup: $integrity");
        }

        $tables = [];
        $result = $db->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        );
        while ($result && ($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $tables[] = (string)$row['name'];
        }

        $missingTables = array_values(array_diff($requiredTables, $tables));
        if ($missingTables !== []) {
            throw new RuntimeException('Missing required tables in backup: ' . implode(', ', $missingTables));
        }

        return [
            'integrity_check' => $integrity,
            'table_count' => count($tables),
            'tables' => $tables,
            'missing_tables' => $missingTables,
            'page_size' => (int)$db->querySingle('PRAGMA page_size'),
            'page_count' => (int)$db->querySingle('PRAGMA page_count'),
            'freelist_count' => (int)$db->querySingle('PRAGMA freelist_count'),
        ];
    } finally {
        $db->close();
    }
}

/**
 * @param list<string> $requiredTables
 * @return array{
 *   integrity_check: string,
 *   temp_path: string,
 *   required_tables_checked: list<string>,
 *   page_size: int,
 *   page_count: int,
 *   freelist_count: int
 * }
 */
function sqliteBackupRestoreProbe(string $backupPath, string $tmpDir, array $requiredTables): array
{
    sqliteBackupEnsureDir($tmpDir);
    $restorePath = $tmpDir . DIRECTORY_SEPARATOR . basename($backupPath, '.sqlite') . '-restore-probe.sqlite';
    if (file_exists($restorePath)) {
        unlink($restorePath); // nosemgrep: php.lang.security.unlink-use.unlink-use
    }

    sqliteBackupCreateSnapshot($backupPath, $restorePath);
    $verification = sqliteBackupVerifySnapshot($restorePath, $requiredTables);
    unlink($restorePath); // nosemgrep: php.lang.security.unlink-use.unlink-use

    return [
        'integrity_check' => $verification['integrity_check'],
        'temp_path' => $restorePath,
        'required_tables_checked' => $requiredTables,
        'page_size' => $verification['page_size'],
        'page_count' => $verification['page_count'],
        'freelist_count' => $verification['freelist_count'],
    ];
}

function sqliteBackupAtomicMove(string $sourcePath, string $destinationPath): void
{
    sqliteBackupEnsureDir(dirname($destinationPath));
    if (file_exists($destinationPath)) {
        unlink($destinationPath); // nosemgrep: php.lang.security.unlink-use.unlink-use
    }
    if (!rename($sourcePath, $destinationPath)) {
        throw new RuntimeException("Failed to move backup into place: $destinationPath");
    }
}

function sqliteBackupAtomicCopy(string $sourcePath, string $destinationPath): void
{
    sqliteBackupEnsureDir(dirname($destinationPath));
    $tmpPath = $destinationPath . '.tmp';
    if (!copy($sourcePath, $tmpPath)) {
        throw new RuntimeException("Failed to copy backup to: $destinationPath");
    }
    if (file_exists($destinationPath)) {
        unlink($destinationPath); // nosemgrep: php.lang.security.unlink-use.unlink-use
    }
    if (!rename($tmpPath, $destinationPath)) {
        @unlink($tmpPath); // nosemgrep: php.lang.security.unlink-use.unlink-use
        throw new RuntimeException("Failed to finalize copied backup: $destinationPath");
    }
}

/**
 * @param array<string, mixed> $manifest
 */
function sqliteBackupWriteArtifacts(string $backupPath, array $manifest): void
{
    sqliteBackupWriteJson($backupPath . '.json', $manifest);
}

/**
 * @return array{deleted: int, kept: int}
 */
function sqliteBackupPrunePeriod(string $directory, int $retain): array
{
    if (!is_dir($directory)) {
        return ['deleted' => 0, 'kept' => 0];
    }

    $files = glob($directory . DIRECTORY_SEPARATOR . '*.sqlite') ?: [];
    usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

    $deleted = 0;
    $kept = 0;
    foreach ($files as $index => $file) {
        if ($index < $retain) {
            $kept++;
            continue;
        }
        if (file_exists($file) && !unlink($file)) { // nosemgrep: php.lang.security.unlink-use.unlink-use
            throw new RuntimeException("Failed to delete stale backup: $file");
        }
        $manifest = $file . '.json';
        if (file_exists($manifest)) {
            unlink($manifest); // nosemgrep: php.lang.security.unlink-use.unlink-use
        }
        $deleted++;
    }

    return ['deleted' => $deleted, 'kept' => $kept];
}

/**
 * @param array{
 *   registry?: array<string, array{label: string, path: string, required_tables: list<string>, required: bool, sanitize_sql?: list<string>}>,
 *   root_dir?: string,
 *   mirror_dir?: string|null,
 *   now?: DateTimeImmutable,
 *   retention?: array{daily: int, weekly: int, monthly: int},
 *   dry_run?: bool,
 *   verify_restore?: bool
 * } $options
 * @return array<string, mixed>
 */
function sqliteBackupRun(array $options = []): array
{
    $registry = $options['registry'] ?? sqliteBackupRegistry();
    $rootDir = rtrim($options['root_dir'] ?? sqliteBackupRootDir(), '/\\') . DIRECTORY_SEPARATOR;
    $mirrorDir = $options['mirror_dir'] ?? (SQLITE_BACKUP_MIRROR_DIR !== '' ? SQLITE_BACKUP_MIRROR_DIR : null);
    $now = $options['now'] ?? new DateTimeImmutable();
    $retention = $options['retention'] ?? sqliteBackupRetentionPolicy();
    $dryRun = (bool)($options['dry_run'] ?? false);
    $verifyRestore = (bool)($options['verify_restore'] ?? true);

    sqliteBackupEnsureDir($rootDir);
    $tmpDir = $rootDir . '_tmp';
    sqliteBackupEnsureDir($tmpDir);

    $summary = [
        'started_at' => $now->format('Y-m-d H:i:s'),
        'completed_at' => null,
        'overall_status' => 'success',
        'mirror_configured' => $mirrorDir !== null && $mirrorDir !== '',
        'retention' => $retention,
        'results' => [],
    ];

    $lastSuccessAt = null;

    foreach ($registry as $dbKey => $database) {
        $periods = sqliteBackupPeriodsForTime($now);
        $result = [
            'label' => $database['label'],
            'source_path' => $database['path'],
            'required' => $database['required'],
            'status' => 'pending',
            'periods' => $periods,
            'completed_at' => null,
            'backups' => [],
            'pruned' => [],
        ];

        if (!file_exists($database['path'])) {
            $result['status'] = $database['required'] ? 'failed' : 'skipped_missing';
            $result['message'] = 'Source database file does not exist.';
            $result['completed_at'] = $now->format('Y-m-d H:i:s');
            $summary['results'][$dbKey] = $result;
            if ($database['required']) {
                $summary['overall_status'] = 'failed';
            }
            continue;
        }

        if ($dryRun) {
            foreach ($periods as $period) {
                $target = sqliteBackupTarget($rootDir, $dbKey, $period, $now);
                $result['backups'][] = [
                    'period' => $period,
                    'path' => $target['path'],
                ];
            }
            $result['status'] = 'dry_run';
            $result['completed_at'] = $now->format('Y-m-d H:i:s');
            $summary['results'][$dbKey] = $result;
            continue;
        }

        try {
            $sourceInspection = sqliteBackupInspectDatabaseFile($database['path']);
            $dailyTarget = sqliteBackupTarget($rootDir, $dbKey, 'daily', $now);
            sqliteBackupEnsureDir($dailyTarget['directory']);
            $tempDailyPath = $tmpDir . DIRECTORY_SEPARATOR . $dailyTarget['basename'] . '.tmp';

            if (file_exists($tempDailyPath)) {
                unlink($tempDailyPath); // nosemgrep: php.lang.security.unlink-use.unlink-use
            }

            sqliteBackupCreateSnapshot($database['path'], $tempDailyPath);
            // Reduce before verifying, so what is verified is what is kept.
            sqliteBackupSanitizeSnapshot($tempDailyPath, $database['sanitize_sql'] ?? []);
            $verification = sqliteBackupVerifySnapshot($tempDailyPath, $database['required_tables']);
            $restoreProbe = $verifyRestore
                ? sqliteBackupRestoreProbe($tempDailyPath, $tmpDir, $database['required_tables'])
                : null;

            sqliteBackupAtomicMove($tempDailyPath, $dailyTarget['path']);
            $backupHash = hash_file('sha256', $dailyTarget['path']);
            $baseManifest = [
                'database_key' => $dbKey,
                'database_label' => $database['label'],
                'created_at' => $now->format('Y-m-d H:i:s'),
                'source' => $sourceInspection,
                'backup_path' => $dailyTarget['path'],
                'backup_bytes' => filesize($dailyTarget['path']) ?: 0,
                'backup_sha256' => $backupHash,
                'verification' => $verification,
                'restore_probe' => $restoreProbe,
                'mirror_path' => null,
                'mirror_sha256' => null,
            ];

            sqliteBackupWriteArtifacts($dailyTarget['path'], array_merge($baseManifest, ['period' => 'daily']));
            $result['backups'][] = [
                'period' => 'daily',
                'path' => $dailyTarget['path'],
                'sha256' => $backupHash,
            ];

            foreach (array_diff($periods, ['daily']) as $period) {
                $periodTarget = sqliteBackupTarget($rootDir, $dbKey, $period, $now);
                sqliteBackupAtomicCopy($dailyTarget['path'], $periodTarget['path']);
                sqliteBackupWriteArtifacts($periodTarget['path'], array_merge($baseManifest, [
                    'period' => $period,
                    'backup_path' => $periodTarget['path'],
                    'backup_bytes' => filesize($periodTarget['path']) ?: 0,
                    'backup_sha256' => hash_file('sha256', $periodTarget['path']),
                ]));
                $result['backups'][] = [
                    'period' => $period,
                    'path' => $periodTarget['path'],
                    'sha256' => hash_file('sha256', $periodTarget['path']),
                ];
            }

            if ($mirrorDir !== null && $mirrorDir !== '') {
                foreach ($result['backups'] as &$backupArtifact) {
                    $relative = substr($backupArtifact['path'], strlen($rootDir));
                    $mirrorBackupPath = rtrim($mirrorDir, '/\\') . DIRECTORY_SEPARATOR . $relative;
                    sqliteBackupAtomicCopy($backupArtifact['path'], $mirrorBackupPath);
                    $mirrorHash = hash_file('sha256', $mirrorBackupPath);
                    if ($mirrorHash !== $backupArtifact['sha256']) {
                        throw new RuntimeException("Mirror hash mismatch for $mirrorBackupPath");
                    }
                    sqliteBackupAtomicCopy($backupArtifact['path'] . '.json', $mirrorBackupPath . '.json');
                    $backupArtifact['mirror_path'] = $mirrorBackupPath;
                    $backupArtifact['mirror_sha256'] = $mirrorHash;
                }
                unset($backupArtifact);
            }

            foreach (array_keys($retention) as $period) {
                $periodDir = $rootDir . $dbKey . DIRECTORY_SEPARATOR . $period;
                $result['pruned'][$period] = sqliteBackupPrunePeriod($periodDir, $retention[$period]);
            }

            $result['status'] = 'success';
            $result['verification'] = $verification;
            $result['restore_probe'] = $restoreProbe;
            $result['completed_at'] = $now->format('Y-m-d H:i:s');
            $summary['results'][$dbKey] = $result;
            $lastSuccessAt = $result['completed_at'];
        } catch (Throwable $e) {
            $result['status'] = 'failed';
            $result['message'] = $e->getMessage();
            $result['completed_at'] = $now->format('Y-m-d H:i:s');
            $summary['results'][$dbKey] = $result;
            $summary['overall_status'] = 'failed';
        }
    }

    $summary['completed_at'] = $now->format('Y-m-d H:i:s');
    $summary['last_successful_completed_at'] = $lastSuccessAt;

    $existingStatus = sqliteBackupLoadStatus($rootDir);
    $summary['alert'] = $existingStatus['alert'] ?? [
        'active' => false,
        'last_alert_at' => null,
        'last_alert_reason' => null,
    ];

    sqliteBackupWriteJson(sqliteBackupStatusPath($rootDir), $summary);

    return $summary;
}

/**
 * @return array<string, mixed>
 */
function sqliteBackupLoadStatus(?string $rootDir = null): array
{
    $path = sqliteBackupStatusPath($rootDir);
    if (!file_exists($path)) {
        return [];
    }

    $decoded = json_decode((string)file_get_contents($path), true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * @return list<array<string, mixed>>
 */
function sqliteBackupListRecentArtifacts(string $dbKey, int $limit = 10, ?string $rootDir = null): array
{
    $rootDir = rtrim($rootDir ?? sqliteBackupRootDir(), '/\\') . DIRECTORY_SEPARATOR;
    if (!in_array($dbKey, sqliteBackupKnownDatabaseKeys(), true)) {
        return [];
    }

    $artifacts = [];
    foreach (['daily', 'weekly', 'monthly'] as $period) {
        $directory = $rootDir . $dbKey . DIRECTORY_SEPARATOR . $period;
        if (!is_dir($directory)) {
            continue;
        }

        foreach (glob($directory . DIRECTORY_SEPARATOR . '*.json') ?: [] as $manifestPath) {
            $decoded = json_decode((string)file_get_contents($manifestPath), true);
            if (!is_array($decoded)) {
                continue;
            }

            $artifacts[] = [
                'period' => $decoded['period'] ?? $period,
                'created_at' => $decoded['created_at'] ?? null,
                'backup_path' => $decoded['backup_path'] ?? null,
                'backup_bytes' => $decoded['backup_bytes'] ?? null,
                'backup_sha256' => $decoded['backup_sha256'] ?? null,
                'verification' => $decoded['verification'] ?? [],
                'restore_probe' => $decoded['restore_probe'] ?? [],
                'mirror_path' => $decoded['mirror_path'] ?? null,
                'manifest' => $decoded,
            ];
        }
    }

    usort($artifacts, static function (array $a, array $b): int {
        return strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
    });

    return array_slice($artifacts, 0, $limit);
}

function sqliteBackupDisplayPath(?string $path, ?string $rootDir = null): string
{
    if ($path === null || $path === '') {
        return '';
    }

    $rootDir = rtrim($rootDir ?? sqliteBackupRootDir(), '/\\') . DIRECTORY_SEPARATOR;
    if (str_starts_with($path, $rootDir)) {
        return ltrim(substr($path, strlen($rootDir)), DIRECTORY_SEPARATOR);
    }

    return basename($path);
}

function sqliteBackupFormatBytes(int|float|null $bytes): string
{
    $bytes = (float)($bytes ?? 0);
    if ($bytes <= 0) {
        return '0 B';
    }

    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $power = (int)floor(log($bytes, 1024));
    $power = min($power, count($units) - 1);
    $value = $bytes / (1024 ** $power);

    return number_format($value, $power === 0 ? 0 : 1) . ' ' . $units[$power];
}

/**
 * @return array{healthy: bool, reason: string, hours_since_success: ?float}
 */
function sqliteBackupEvaluateHealth(array $status, \DateTimeImmutable $now, ?int $alertAfterHours = null): array
{
    $alertAfterHours ??= SQLITE_BACKUP_ALERT_AFTER_HOURS;

    if ($status === []) {
        return [
            'healthy' => false,
            'reason' => 'No SQLite backup status file exists yet.',
            'hours_since_success' => null,
        ];
    }

    if (($status['overall_status'] ?? '') === 'failed') {
        return [
            'healthy' => false,
            'reason' => 'Most recent SQLite backup run reported failure.',
            'hours_since_success' => null,
        ];
    }

    $lastSuccess = $status['last_successful_completed_at'] ?? null;
    if (!$lastSuccess) {
        return [
            'healthy' => false,
            'reason' => 'No successful SQLite backup has completed yet.',
            'hours_since_success' => null,
        ];
    }

    $lastSuccessAt = new DateTimeImmutable($lastSuccess);
    $hours = ($now->getTimestamp() - $lastSuccessAt->getTimestamp()) / 3600;

    if ($hours > $alertAfterHours) {
        return [
            'healthy' => false,
            'reason' => sprintf('Last successful SQLite backup is %.1f hours old.', $hours),
            'hours_since_success' => round($hours, 1),
        ];
    }

    return [
        'healthy' => true,
        'reason' => sprintf('Last successful SQLite backup is %.1f hours old.', $hours),
        'hours_since_success' => round($hours, 1),
    ];
}
