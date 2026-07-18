<?php

/**
 * Standalone Content Inventory Scanner
 *
 * Self-contained, resumable filesystem scanner that writes to the shared content
 * inventory SQLite database. No dependency on the main application — can be
 * deployed independently to any server that has filesystem access to the
 * database (e.g. the NonSSO public host).
 *
 * The scan engine below (the `contentScan*` functions) is an inlined copy of
 * includes/content_scan_service.php. Because this file is deployed outside the
 * repository it cannot require() the shared service, so the two must be kept in
 * sync by hand. Behaviour is identical: a directory worklist (scan_dirs) drives
 * a resumable, budgeted, crash-safe scan; a fresh full pass is gated to once per
 * day; orphan removal + summary rebuild run in an idempotent finalize phase.
 *
 * Run this every few minutes via the host's task scheduler; each invocation does
 * a bounded amount of work and exits, resuming where the last one stopped.
 *
 * Configuration:
 *   Place a scanner-config.php alongside this file (see scanner-config.example.php),
 *   or pass all settings via CLI arguments.
 *
 * Usage:
 *   php content-inventory-scanner-standalone.php                        # Budgeted pass (uses scanner-config.php)
 *   php content-inventory-scanner-standalone.php --db-path=D:\path.db   # Override DB path
 *   php content-inventory-scanner-standalone.php --source=public        # Override source
 *   php content-inventory-scanner-standalone.php --scan-root=E:\path    # Override scan root
 *   php content-inventory-scanner-standalone.php --full                 # Force a fresh full pass now
 *   php content-inventory-scanner-standalone.php --force                # Start/resume now (ignore daily gate)
 *   php content-inventory-scanner-standalone.php --loop                 # Keep resuming until complete
 *   php content-inventory-scanner-standalone.php --max-seconds=40       # Per-invocation time budget (default 40)
 *   php content-inventory-scanner-standalone.php --hour=2               # Daily fresh-pass trigger hour (default 2)
 *   php content-inventory-scanner-standalone.php --stale-hours=3        # Abandon a run idle longer than N hours (default 3)
 *   php content-inventory-scanner-standalone.php --batch=2000           # Commit every N files
 *   php content-inventory-scanner-standalone.php --delay=100            # Milliseconds between directories
 *   php content-inventory-scanner-standalone.php --dry-run              # Preview without changes
 *
 * Windows Task Scheduler example (schedule hourly, or every few minutes — the
 * scanner gates a fresh full pass to once a day and resumes in between):
 *   php E:\WebSites\NonSSOLearning\content-inventory-scanner-standalone.php >> D:\logs\scan.log 2>&1
 */

// ----- CLI-only guard -----
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Forbidden: CLI access only.\n";
    exit;
}

set_time_limit(0);
ini_set('memory_limit', '-1');

// =====================================================================
// Scan engine — inlined copy of includes/content_scan_service.php.
// Keep in sync with that file.
// =====================================================================

const CONTENT_SCAN_JUNK_NAMES = ['Thumbs.db', 'thumbs.db', '.DS_Store', 'desktop.ini', '.thumbs'];
const CONTENT_SCAN_JUNK_PATTERNS = ['~$'];
const CONTENT_SCAN_JUNK_EXTENSIONS = ['.tmp', '.bak', '.old'];
const CONTENT_SCAN_DEAD_TECH_EXTENSIONS = ['.swf', '.flv', '.fla', '.dcr', '.dir'];

function contentScanClassifyJunk(string $name, string $extension): bool
{
    if (in_array($name, CONTENT_SCAN_JUNK_NAMES, true)) {
        return true;
    }
    foreach (CONTENT_SCAN_JUNK_PATTERNS as $pattern) {
        if (str_starts_with($name, $pattern)) {
            return true;
        }
    }
    return in_array($extension, CONTENT_SCAN_JUNK_EXTENSIONS, true);
}

function contentScanClassifyDeadTech(string $extension): bool
{
    return in_array($extension, CONTENT_SCAN_DEAD_TECH_EXTENSIONS, true);
}

/**
 * First path segment below the scan root (the "root folder" bucket). Returns
 * '(root files)' for files directly in the root and '(root)' for paths that do
 * not sit under the prefix at all.
 */
function contentScanExtractRootFolder(string $fullPath, string $prefix): string
{
    $normalized = str_replace('\\', '/', $fullPath);
    $normalizedPrefix = rtrim(str_replace('\\', '/', $prefix), '/') . '/';

    if (stripos($normalized, $normalizedPrefix) !== 0) {
        return '(root)';
    }

    $relative = substr($normalized, strlen($normalizedPrefix));
    $firstSlash = strpos($relative, '/');
    return $firstSlash === false ? '(root files)' : substr($relative, 0, $firstSlash);
}

/**
 * Depth of a directory relative to the scan root (root itself is 0).
 */
function contentScanComputeDepth(string $directory, string $prefix): int
{
    $normalized = str_replace('\\', '/', $directory);
    $normalizedPrefix = rtrim(str_replace('\\', '/', $prefix), '/');

    if (strcasecmp($normalized, $normalizedPrefix) === 0) {
        return 0;
    }

    $relative = substr($normalized, strlen($normalizedPrefix) + 1);
    return $relative === '' ? 0 : substr_count($relative, '/') + 1;
}

function contentScanFormatSizeHuman(int $bytes): string
{
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 1) . ' GB';
    }
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    return number_format($bytes / 1024, 1) . ' KB';
}

/**
 * Ensure the engine-owned schema exists. Idempotent and cheap; lets the scanner
 * self-heal if the migration has not been run yet. Also sets a generous
 * busy_timeout so transient locks wait rather than throwing.
 */
function contentScanEnsureSchema(PDO $db): void
{
    $db->exec('PRAGMA busy_timeout = 30000');

    $db->exec("CREATE TABLE IF NOT EXISTS scan_dirs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        run_id INTEGER NOT NULL,
        source TEXT NOT NULL,
        directory TEXT NOT NULL,
        done INTEGER NOT NULL DEFAULT 0,
        files_seen INTEGER NOT NULL DEFAULT 0,
        error TEXT,
        UNIQUE (run_id, directory)
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_scan_dirs_pending ON scan_dirs(run_id, done)");

    // Per-file change log: what each run added / materially updated / orphan-
    // removed, so the dashboard's run tallies can be drilled into (#282). The
    // snapshot columns (path/extension/root_folder/size/mtime) keep removed rows
    // displayable after the files row is gone; old_* hold pre-update values.
    // There is deliberately NO foreign key to files: removed rows outlive their
    // parent, and orphan removal must never be blocked by log rows (see the
    // deletion_queue FK lesson in contentScanFinalize).
    $db->exec("CREATE TABLE IF NOT EXISTS scan_changes (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        run_id INTEGER NOT NULL,
        source TEXT NOT NULL,
        change_type TEXT NOT NULL CHECK (change_type IN ('added', 'updated', 'removed')),
        full_path TEXT NOT NULL,
        extension TEXT,
        root_folder TEXT,
        size_bytes INTEGER,
        old_size_bytes INTEGER,
        modified_at TEXT,
        old_modified_at TEXT,
        logged_at TEXT NOT NULL
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_scan_changes_run ON scan_changes(run_id, change_type)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_scan_changes_path ON scan_changes(full_path)");

    // scan_runs columns added for the resumable engine.
    $runCols = array_column($db->query("PRAGMA table_info(scan_runs)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    if ($runCols && !in_array('phase', $runCols, true)) {
        // phase: scanning | finalizing | completed
        $db->exec("ALTER TABLE scan_runs ADD COLUMN phase TEXT");
    }
    if ($runCols && !in_array('last_progress_at', $runCols, true)) {
        // heartbeat: last invocation that completed a directory (drives the
        // idle-based stale check, so a slow-but-progressing run is not abandoned)
        $db->exec("ALTER TABLE scan_runs ADD COLUMN last_progress_at TEXT");
    }
    if ($runCols && !in_array('finalize_step', $runCols, true)) {
        // resume cursor for the budgeted, resumable finalize: which finalize
        // sub-step has committed (0/NULL = none, 6 = complete). Lets a finalize
        // that is interrupted (host process kill / lock loss) pick up where it
        // left off instead of redoing the whole thing.
        $db->exec("ALTER TABLE scan_runs ADD COLUMN finalize_step INTEGER");
    }
    if ($runCols && !in_array('notified_at', $runCols, true)) {
        // change-notification stamp (#282): set once the completed run has been
        // considered for the scan-changes summary email. Lives here (not on the
        // notify side) because runs can be completed by EITHER driver — the
        // in-repo tool or the standalone scanner — and the notify sweep in
        // content_inventory_service.php picks up whichever finished them.
        $db->exec("ALTER TABLE scan_runs ADD COLUMN notified_at TEXT");
    }

    // Supporting indexes for the orphan-removal delete and the per-source
    // summary rebuilds. Guarded: the source/queue_status columns are added by
    // later base migrations, so only build these once they exist.
    $fileCols = array_column($db->query("PRAGMA table_info(files)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (in_array('source', $fileCols, true) && in_array('queue_status', $fileCols, true)) {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_files_source_scan ON files(source, queue_status, last_scanned_at)");
    }
    // Serve the source-scoped summary GROUP BYs without a full-table scan + temp
    // B-tree sort (finalize rebuilds summaries per source, not globally).
    if (in_array('source', $fileCols, true) && in_array('extension', $fileCols, true)) {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_files_source_extension ON files(source, extension)");
    }
    if (in_array('source', $fileCols, true) && in_array('root_folder', $fileCols, true)) {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_files_source_root_folder ON files(source, root_folder)");
    }
    // Serve the per-directory preload in contentScanProcessDirectory
    // (WHERE directory = ? AND source = ?), run once per directory. Without this
    // composite index the planner (absent ANALYZE stats) chooses the low-cardinality
    // idx_files_source and rescans the WHOLE source on every directory — turning a
    // ~1-minute tree walk into hours. The two-column index resolves both equality
    // predicates, so the planner prefers it even with no stats.
    if (in_array('source', $fileCols, true) && in_array('directory', $fileCols, true)) {
        $db->exec("CREATE INDEX IF NOT EXISTS idx_files_directory_source ON files(directory, source)");
    }
}

/**
 * Fill config defaults and validate required keys.
 *
 * @param array<string,mixed> $config
 * @return array<string,mixed>
 */
function contentScanNormalizeConfig(array $config): array
{
    if (empty($config['source'])) {
        throw new InvalidArgumentException('content scan: source is required');
    }
    if (!array_key_exists('scan_root', $config) || $config['scan_root'] === '') {
        throw new InvalidArgumentException('content scan: scan_root is required');
    }

    $now = $config['now'] ?? new DateTimeImmutable('now');
    if (!$now instanceof DateTimeImmutable) {
        $now = new DateTimeImmutable((string)$now);
    }

    return [
        'source'           => (string)$config['source'],
        // Store the scan root without a trailing separator so it matches the
        // getPath() values FilesystemIterator returns for files inside it.
        'scan_root'        => rtrim((string)$config['scan_root'], "/\\"),
        'scan_type'        => ($config['scan_type'] ?? 'incremental') === 'full' ? 'full' : 'incremental',
        'max_seconds'      => isset($config['max_seconds']) ? max(1, (int)$config['max_seconds']) : 40,
        'max_dirs'         => isset($config['max_dirs']) ? max(1, (int)$config['max_dirs']) : null,
        'max_depth'        => isset($config['max_depth']) ? max(1, (int)$config['max_depth']) : 60,
        'daily_hour'       => isset($config['daily_hour']) ? max(0, min(23, (int)$config['daily_hour'])) : 2,
        'stale_hours'      => isset($config['stale_hours']) ? max(1, (int)$config['stale_hours']) : 3,
        'batch'            => isset($config['batch']) ? max(100, (int)$config['batch']) : 1000,
        'checkpoint_every' => isset($config['checkpoint_every']) ? max(1000, (int)$config['checkpoint_every']) : 20000,
        'big_dir_warn'     => isset($config['big_dir_warn']) ? max(1000, (int)$config['big_dir_warn']) : 50000,
        'delay_ms'         => isset($config['delay_ms']) ? max(0, (int)$config['delay_ms']) : 0,
        // Change-log retention in days; 0 (default) = keep forever. The log is
        // deliberately unbounded so filesystem evolution stays observable (#282).
        'prune_days'       => isset($config['prune_days']) ? max(0, (int)$config['prune_days']) : 0,
        'dry_run'          => !empty($config['dry_run']),
        'force'            => !empty($config['force']),
        'now'              => $now,
        'logger'           => is_callable($config['logger'] ?? null) ? $config['logger'] : null,
    ];
}

/**
 * The most recent still-running run for a source, or null.
 *
 * @return array<string,mixed>|null
 */
function contentScanFindActiveRun(PDO $db, string $source): ?array
{
    $stmt = $db->prepare("SELECT * FROM scan_runs WHERE source = ? AND status = 'running' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$source]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/**
 * Whether a fresh daily pass should start: now is at/after today's trigger hour
 * and no pass has *completed* since that trigger.
 *
 * Only completed runs count as "already ran today" — an abandoned or failed run
 * did not refresh the inventory, so a same-day retry is allowed. Callers consult
 * this only when there is no in-progress run to resume.
 */
function contentScanFreshRunDue(PDO $db, string $source, DateTimeImmutable $now, int $hour): bool
{
    $trigger = $now->setTime($hour, 0, 0);
    if ($now < $trigger) {
        return false;
    }
    $stmt = $db->prepare("SELECT started_at FROM scan_runs WHERE source = ? AND status = 'completed' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$source]);
    $startedAt = $stmt->fetchColumn();
    if ($startedAt === false) {
        return true;
    }
    try {
        $lastStart = new DateTimeImmutable((string)$startedAt);
    } catch (Exception $e) {
        return true;
    }
    return $lastStart < $trigger;
}

/**
 * Idle time of a run in seconds: now minus the last progress heartbeat
 * (last_progress_at), falling back to started_at. Used for stale detection so a
 * run that is steadily completing directories is never abandoned.
 *
 * @param array<string,mixed> $run
 */
function contentScanRunIdleSeconds(array $run, DateTimeImmutable $now): int
{
    $marker = $run['last_progress_at'] ?? null;
    if ($marker === null || $marker === '') {
        $marker = $run['started_at'] ?? null;
    }
    if ($marker === null) {
        return PHP_INT_MAX;
    }
    try {
        $at = new DateTimeImmutable((string)$marker);
    } catch (Exception $e) {
        return PHP_INT_MAX;
    }
    return $now->getTimestamp() - $at->getTimestamp();
}

/**
 * Abandon a wedged/superseded run so a fresh pass can start next invocation.
 */
function contentScanAbandonRun(PDO $db, int $runId, string $reason): void
{
    $db->prepare("UPDATE scan_runs SET status = 'abandoned', error_message = ?, completed_at = datetime('now', 'localtime') WHERE id = ?")
       ->execute([$reason, $runId]);
    $db->prepare("DELETE FROM scan_dirs WHERE run_id = ?")->execute([$runId]);
}

/**
 * Start a new run: insert the scan_runs row and seed the directory worklist with
 * the scan root, atomically (so a crash cannot leave a running run with an empty
 * worklist, which finalize would mistake for "nothing on disk" and wipe the
 * source). Returns the fresh run row.
 *
 * @param array<string,mixed> $config normalized config
 * @return array<string,mixed>
 */
function contentScanStartRun(PDO $db, array $config): array
{
    $startedAt = $config['now']->format('Y-m-d H:i:s');

    // Guarantee the orphan boundary (this run's timestamp) is strictly newer than
    // every existing stamp for the source. Otherwise, if a prior run stamped files
    // in the same wall-clock second, a file deleted between the two runs would tie
    // the strict `<` orphan check and survive one extra run.
    $maxStmt = $db->prepare("SELECT MAX(last_scanned_at) FROM files WHERE source = ?");
    $maxStmt->execute([$config['source']]);
    $maxSeen = $maxStmt->fetchColumn();
    if ($maxSeen !== false && $maxSeen !== null && (string)$maxSeen >= $startedAt) {
        try {
            $startedAt = (new DateTimeImmutable((string)$maxSeen))->modify('+1 second')->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            // Fall back to the wall-clock timestamp.
        }
    }

    $db->beginTransaction();
    try {
        $db->prepare("INSERT INTO scan_runs (started_at, scan_type, scan_root, status, phase, source, last_progress_at) VALUES (?, ?, ?, 'running', 'scanning', ?, ?)")
           ->execute([$startedAt, $config['scan_type'], $config['scan_root'], $config['source'], $startedAt]);
        $runId = (int)$db->lastInsertId();
        $db->prepare("INSERT OR IGNORE INTO scan_dirs (run_id, source, directory, done) VALUES (?, ?, ?, 0)")
           ->execute([$runId, $config['source'], $config['scan_root']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    $stmt = $db->prepare("SELECT * FROM scan_runs WHERE id = ?");
    $stmt->execute([$runId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/**
 * Defence in depth: if a scanning-phase run somehow has an empty worklist
 * (e.g. a crash between the scan_runs insert and the seed on an older code
 * path, or a manually cleared table), re-seed it with the scan root instead of
 * letting finalize treat the empty worklist as "nothing on disk".
 *
 * @param array<string,mixed> $run
 * @param array<string,mixed> $config normalized config
 */
function contentScanEnsureSeeded(PDO $db, array $run, array $config): void
{
    $runId = (int)$run['id'];
    $stmt = $db->prepare("SELECT COUNT(*) FROM scan_dirs WHERE run_id = ?");
    $stmt->execute([$runId]);
    if ((int)$stmt->fetchColumn() === 0) {
        $db->prepare("INSERT OR IGNORE INTO scan_dirs (run_id, source, directory, done) VALUES (?, ?, ?, 0)")
           ->execute([$runId, $config['source'], $config['scan_root']]);
    }
}

/**
 * Paths currently in the deletion pipeline — excluded from scanning.
 *
 * @return array<string,true>
 */
function contentScanLoadTrashedPaths(PDO $db, string $source): array
{
    $trashed = [];
    $hasTable = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='deletion_queue'")->fetchColumn();
    if (!$hasTable) {
        return $trashed;
    }
    $stmt = $db->prepare("SELECT original_path FROM deletion_queue WHERE status IN ('approved', 'completed') AND (source = ? OR source IS NULL)");
    $stmt->execute([$source]);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $trashed[$row['original_path']] = true;
    }
    return $trashed;
}

/**
 * Process one directory non-recursively: upsert its files (committing in
 * batches of `batch` so no single directory holds an unbounded transaction),
 * enqueue its subdirectories, and mark it done. If the per-directory time budget
 * (deadline) is reached mid-directory, commit what is done and return
 * interrupted WITHOUT marking the directory done, so the next invocation
 * re-processes it (upserts are idempotent).
 *
 * Never throws for per-directory filesystem issues. A directory that cannot be
 * read (or errors) is marked done WITH an error recorded in scan_dirs.error;
 * finalize sees that and skips orphan removal for the whole run, so an
 * unreadable directory's still-present subtree is never wrongly deleted.
 *
 * @param array<string,mixed> $run    run row (needs id, started_at)
 * @param array<string,mixed> $config normalized config
 * @param array<string,true>  $trashed deletion-pipeline paths to skip
 * @param float               $deadline microtime(true) budget for this invocation
 * @return array{added:int,updated:int,unchanged:int,files:int,subdirs:int,completed:bool,interrupted:bool,error:?string}
 */
function contentScanProcessDirectory(PDO $db, array $run, string $dir, array $config, array $trashed, float $deadline): array
{
    $runId    = (int)$run['id'];
    $runTs    = (string)$run['started_at'];
    $source   = $config['source'];
    $scanRoot = $config['scan_root'];
    $batch    = $config['batch'];

    $result = ['added' => 0, 'updated' => 0, 'unchanged' => 0, 'files' => 0, 'subdirs' => 0,
               'completed' => false, 'interrupted' => false, 'error' => null];

    $upsertStmt = $db->prepare(
        "INSERT INTO files
            (full_path, directory, name, extension, size_bytes, created_at, modified_at, accessed_at,
             root_folder, depth, is_junk, is_dead_tech, first_seen_at, last_scanned_at, source)
         VALUES (:full_path, :directory, :name, :extension, :size_bytes, :created_at, :modified_at, :accessed_at,
             :root_folder, :depth, :is_junk, :is_dead_tech, :run_ts, :run_ts, :source)
         ON CONFLICT(full_path) DO UPDATE SET
             directory = excluded.directory,
             name = excluded.name,
             extension = excluded.extension,
             size_bytes = excluded.size_bytes,
             created_at = excluded.created_at,
             modified_at = excluded.modified_at,
             accessed_at = excluded.accessed_at,
             root_folder = excluded.root_folder,
             depth = excluded.depth,
             is_junk = excluded.is_junk,
             is_dead_tech = excluded.is_dead_tech,
             last_scanned_at = excluded.last_scanned_at,
             source = excluded.source"
    );
    $touchStmt   = $db->prepare("UPDATE files SET last_scanned_at = ? WHERE full_path = ?");
    $enqueueStmt = $db->prepare("INSERT OR IGNORE INTO scan_dirs (run_id, source, directory, done) VALUES (?, ?, ?, 0)");
    // Change-log writer: fires only on the added/updated branches (never for
    // unchanged files), inside the same transaction as the upsert. A re-processed
    // interrupted directory cannot double-log: its committed files re-classify as
    // unchanged on the second pass.
    $logStmt = $db->prepare(
        "INSERT INTO scan_changes
            (run_id, source, change_type, full_path, extension, root_folder, size_bytes, old_size_bytes, modified_at, old_modified_at, logged_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $loggedAt = $config['now']->format('Y-m-d H:i:s');

    $db->beginTransaction();
    try {
        // Preload this directory's known files (bounded memory — one dir at a time).
        $existing = [];
        $pre = $db->prepare("SELECT full_path, modified_at, size_bytes FROM files WHERE directory = ? AND source = ?");
        $pre->execute([$dir, $source]);
        while ($row = $pre->fetch(PDO::FETCH_ASSOC)) {
            $existing[$row['full_path']] = [
                'modified_at' => $row['modified_at'],
                'size_bytes'  => (int)$row['size_bytes'],
            ];
        }

        try {
            $iterator = new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO);
        } catch (Throwable $e) {
            // Unreadable directory: mark done WITH an error so finalize skips
            // orphan removal this run (protecting the whole subtree). Do not
            // enqueue its subdirs — they will be re-discovered next run.
            contentScanMarkDirDone($db, $runId, $dir, 0, 'unreadable: ' . $e->getMessage());
            $db->commit();
            $result['completed'] = true;
            $result['error'] = $e->getMessage();
            return $result;
        }

        $sinceCommit = 0;
        $interrupted = false;

        foreach ($iterator as $entry) {
            /** @var SplFileInfo $entry */
            try {
                if ($entry->isDir()) {
                    // Skip symlinked directories to avoid cycles / double-counting.
                    // (NTFS junctions are not always reported as links; the depth
                    // cap is the backstop for those.)
                    if ($entry->isLink()) {
                        continue;
                    }
                    $childPath = $entry->getPathname();
                    if (contentScanComputeDepth($childPath, $scanRoot) <= $config['max_depth']) {
                        $enqueueStmt->execute([$runId, $source, $childPath]);
                        $result['subdirs']++;
                    }
                    continue;
                }
                if (!$entry->isFile()) {
                    continue;
                }

                $fullPath = $entry->getPathname();
                if (isset($trashed[$fullPath])) {
                    continue;
                }

                $name = $entry->getFilename();
                $extension = strtolower('.' . $entry->getExtension());
                if ($extension === '.') {
                    $extension = '';
                }
                $sizeBytes  = (int)$entry->getSize();
                $modifiedAt = date('Y-m-d H:i:s', $entry->getMTime());

                $result['files']++;

                $rootFolder = contentScanExtractRootFolder($fullPath, $scanRoot);

                if (!isset($existing[$fullPath])) {
                    $result['added']++;
                    $logStmt->execute([$runId, $source, 'added', $fullPath, $extension, $rootFolder,
                        $sizeBytes, null, $modifiedAt, null, $loggedAt]);
                } elseif ($existing[$fullPath]['modified_at'] !== $modifiedAt
                       || $existing[$fullPath]['size_bytes'] !== $sizeBytes) {
                    $result['updated']++;
                    $logStmt->execute([$runId, $source, 'updated', $fullPath, $extension, $rootFolder,
                        $sizeBytes, $existing[$fullPath]['size_bytes'], $modifiedAt, $existing[$fullPath]['modified_at'], $loggedAt]);
                } else {
                    // Unchanged — only refresh the scan timestamp so orphan
                    // removal keeps the row.
                    $touchStmt->execute([$runTs, $fullPath]);
                    $result['unchanged']++;
                    $sinceCommit++;
                    if ($sinceCommit >= $batch) {
                        $db->commit();
                        $sinceCommit = 0;
                        if (microtime(true) >= $deadline) {
                            $interrupted = true;
                            break;
                        }
                        $db->beginTransaction();
                    }
                    continue;
                }

                // New or changed — write full metadata via upsert.
                $upsertStmt->execute([
                    ':full_path'   => $fullPath,
                    ':directory'   => $dir,
                    ':name'        => $name,
                    ':extension'   => $extension,
                    ':size_bytes'  => $sizeBytes,
                    ':created_at'  => date('Y-m-d H:i:s', $entry->getCTime()),
                    ':modified_at' => $modifiedAt,
                    ':accessed_at' => date('Y-m-d H:i:s', $entry->getATime()),
                    ':root_folder' => $rootFolder,
                    ':depth'       => contentScanComputeDepth($dir, $scanRoot),
                    ':is_junk'     => contentScanClassifyJunk($name, $extension) ? 1 : 0,
                    ':is_dead_tech' => contentScanClassifyDeadTech($extension) ? 1 : 0,
                    ':run_ts'      => $runTs,
                    ':source'      => $source,
                ]);

                $sinceCommit++;
                if ($sinceCommit >= $batch) {
                    $db->commit();
                    $sinceCommit = 0;
                    if (microtime(true) >= $deadline) {
                        $interrupted = true;
                        break;
                    }
                    $db->beginTransaction();
                }
            } catch (Throwable $entryError) {
                // Skip an individual unreadable/vanished entry without aborting
                // the directory.
                continue;
            }
        }

        if ($interrupted) {
            // Partial progress is already committed (files stamped with run_ts,
            // subdirs enqueued). Leave the directory NOT done so the next
            // invocation re-processes it. We are outside a transaction here
            // (committed just before breaking).
            $result['interrupted'] = true;
            return $result;
        }

        // Whole directory processed — mark done and roll up stats atomically.
        contentScanMarkDirDone($db, $runId, $dir, $result['files'], null);
        $db->prepare("UPDATE scan_runs SET files_scanned = files_scanned + ?, files_added = files_added + ?, files_updated = files_updated + ? WHERE id = ?")
           ->execute([$result['files'], $result['added'], $result['updated'], $runId]);
        $db->commit();
        $result['completed'] = true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        // Mark the directory done WITH an error so the worklist drains and
        // finalize skips orphan removal this run (protecting data). Stats for
        // this directory are dropped (rolled back).
        try {
            $db->beginTransaction();
            contentScanMarkDirDone($db, $runId, $dir, 0, 'error: ' . $e->getMessage());
            $db->commit();
        } catch (Throwable $inner) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
        }
        $result['completed'] = true;
        $result['error'] = $e->getMessage();
    }

    return $result;
}

/**
 * Mark a worklist directory as done. Assumes an active transaction (caller
 * commits).
 */
function contentScanMarkDirDone(PDO $db, int $runId, string $dir, int $filesSeen, ?string $error): void
{
    $db->prepare("UPDATE scan_dirs SET done = 1, files_seen = ?, error = ? WHERE run_id = ? AND directory = ?")
       ->execute([$filesSeen, $error, $runId, $dir]);
}

/**
 * Count directories still pending for a run.
 */
function contentScanPendingDirs(PDO $db, int $runId): int
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM scan_dirs WHERE run_id = ? AND done = 0");
    $stmt->execute([$runId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Process directories for one invocation until the time/dir budget is reached
 * or the worklist drains. Bumps the run's progress heartbeat if any directory
 * completed, so a steadily-progressing run is never flagged stale.
 *
 * @param array<string,mixed> $run
 * @param array<string,mixed> $config normalized config
 * @return array{dirs_processed:int,added:int,updated:int,unchanged:int,files:int,errors:int,dirs_pending:int,scanning_complete:bool}
 */
function contentScanProcessBudget(PDO $db, array $run, array $config): array
{
    $runId    = (int)$run['id'];
    $trashed  = contentScanLoadTrashedPaths($db, $config['source']);
    $deadline = microtime(true) + $config['max_seconds'];

    $totals = ['dirs_processed' => 0, 'added' => 0, 'updated' => 0, 'unchanged' => 0, 'files' => 0, 'errors' => 0];
    $sinceCheckpoint = 0;
    $completedAny = false;

    $nextDir = $db->prepare("SELECT directory FROM scan_dirs WHERE run_id = ? AND done = 0 ORDER BY id LIMIT 1");

    while (true) {
        if (microtime(true) >= $deadline) {
            break;
        }
        if ($config['max_dirs'] !== null && $totals['dirs_processed'] >= $config['max_dirs']) {
            break;
        }

        $nextDir->execute([$runId]);
        $dir = $nextDir->fetchColumn();
        if ($dir === false) {
            break; // worklist drained
        }

        $r = contentScanProcessDirectory($db, $run, (string)$dir, $config, $trashed, $deadline);
        if ($r['completed']) {
            $totals['dirs_processed']++;
            $completedAny = true;
        }
        $totals['added']     += $r['added'];
        $totals['updated']   += $r['updated'];
        $totals['unchanged'] += $r['unchanged'];
        $totals['files']     += $r['files'];
        if ($r['error'] !== null) {
            $totals['errors']++;
        }

        if ($config['logger'] !== null && $r['files'] >= $config['big_dir_warn']) {
            ($config['logger'])(sprintf(
                "  WARNING: directory holds %s files — may exceed one budget window: %s\n",
                number_format($r['files']),
                (string)$dir
            ));
        }
        if ($config['logger'] !== null && $totals['dirs_processed'] % 25 === 0 && $totals['dirs_processed'] > 0) {
            ($config['logger'])(sprintf(
                "  %s dirs processed, %s files (+%d ~%d)\r",
                number_format($totals['dirs_processed']),
                number_format($totals['files']),
                $totals['added'],
                $totals['updated']
            ));
        }

        // Keep the WAL from growing without bound across a long pass.
        $sinceCheckpoint += $r['files'];
        if ($sinceCheckpoint >= $config['checkpoint_every']) {
            $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            $sinceCheckpoint = 0;
        }

        if ($r['interrupted']) {
            break; // time budget reached mid-directory
        }
        if ($config['delay_ms'] > 0) {
            usleep($config['delay_ms'] * 1000);
        }
    }

    // Progress heartbeat: a run that completed at least one directory this
    // invocation is making progress and must not be treated as stale.
    if ($completedAny) {
        $db->prepare("UPDATE scan_runs SET last_progress_at = ? WHERE id = ?")
           ->execute([$config['now']->format('Y-m-d H:i:s'), $runId]);
    }

    $pending = contentScanPendingDirs($db, $runId);
    $totals['dirs_pending'] = $pending;
    $totals['scanning_complete'] = ($pending === 0);
    return $totals;
}

/**
 * Finalize a run: remove orphaned rows, rebuild the summary tables for the
 * scanned source, and mark the run completed.
 *
 * BUDGETED + RESUMABLE (mirrors the scanning phase). The work is split into
 * ordered, individually-committed, idempotent sub-steps tracked by
 * scan_runs.finalize_step: (1) orphan removal, (2-5) the four summary rebuilds,
 * (6) per-source totals + mark completed + drop the worklist. Each sub-step
 * commits on its own and bumps last_progress_at, so a finalize interrupted by
 * the host process kill or a lock loss resumes from the next unfinished step
 * instead of redoing everything — the finalize phase is no longer one
 * all-or-nothing transaction that can never fit inside the host's process
 * lifetime. Between steps a soft time budget (config max_seconds) is honoured:
 * on reaching it, finalize returns complete=false with the run left in the
 * finalizing phase for the next invocation to resume.
 *
 * PER-SOURCE, NOT GLOBAL. The summary rebuilds delete and re-aggregate only the
 * scanned source's rows (WHERE source = ?), so a Learning finalize no longer
 * pays to re-aggregate the whole multi-source table (Public's rows too), and the
 * two independently-scheduled scanners stop clobbering each other's summary rows.
 *
 * COLLISION-PROOF. The extension summary groups on the NORMALIZED key
 * (COALESCE(NULLIF(extension,''),'(none)')) so legacy NULL and '' extensions
 * collapse into a single '(none)' row instead of emitting two rows that violate
 * the (source, extension) primary key and abort finalize.
 *
 * Orphan removal is SKIPPED if any directory errored this run (an unreadable
 * directory's live files would otherwise look like orphans).
 *
 * @param array<string,mixed> $run
 * @param array<string,mixed> $config normalized config
 * @return array{removed:int,total_files:int,total_size_bytes:int,dir_errors:int,complete:bool,error:?string}
 */
function contentScanFinalize(PDO $db, array $run, array $config): array
{
    $runId    = (int)$run['id'];
    $runTs    = (string)$run['started_at'];
    $source   = $config['source'];
    $nowStr   = $config['now']->format('Y-m-d H:i:s');
    $deadline = microtime(true) + $config['max_seconds'];

    // If any directory could not be read this run, orphan removal is unsafe.
    $errStmt = $db->prepare("SELECT COUNT(*) FROM scan_dirs WHERE run_id = ? AND error IS NOT NULL");
    $errStmt->execute([$runId]);
    $dirErrors = (int)$errStmt->fetchColumn();

    // Resume cursor: which sub-steps have already committed (0/NULL = none).
    $stateStmt = $db->prepare("SELECT finalize_step, files_removed FROM scan_runs WHERE id = ?");
    $stateStmt->execute([$runId]);
    $state = $stateStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $step    = (int)($state['finalize_step'] ?? 0);
    $removed = (int)($state['files_removed'] ?? 0);

    try {
        // Step 1: orphan removal (source-scoped; skipped if any dir errored).
        if ($step < 1) {
            $db->beginTransaction();
            $stepRemoved = 0;
            if ($dirErrors === 0) {
                // deletion_queue.file_id has a foreign key to files(id) with no ON
                // DELETE action; with foreign_keys = ON, deleting a file still
                // referenced by a queue row (e.g. a past rejected/completed review
                // that left queue_status NULL) aborts the whole delete. Exclude any
                // file referenced by the deletion pipeline — consistent with the
                // queue_status guard. Guarded so DBs without the table still work.
                $hasDeletionQueue = (bool)$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='deletion_queue'")->fetchColumn();
                $orphanWhere = "source = ? AND last_scanned_at < ? AND queue_status IS NULL"
                    . ($hasDeletionQueue ? " AND id NOT IN (SELECT file_id FROM deletion_queue)" : "");
                // Snapshot the rows the DELETE below is about to destroy into the
                // change log — same predicate, same transaction, so the log can
                // never disagree with what was actually removed. Committed under
                // the step<1 guard, so a resumed finalize cannot double-log.
                $db->prepare("INSERT INTO scan_changes
                        (run_id, source, change_type, full_path, extension, root_folder, size_bytes, old_size_bytes, modified_at, old_modified_at, logged_at)
                    SELECT ?, source, 'removed', full_path, extension, root_folder, size_bytes, NULL, modified_at, NULL, ?
                    FROM files WHERE {$orphanWhere}")
                   ->execute([$runId, $nowStr, $source, $runTs]);
                $orphanStmt = $db->prepare("DELETE FROM files WHERE {$orphanWhere}");
                $orphanStmt->execute([$source, $runTs]);
                $stepRemoved = $orphanStmt->rowCount();
            }
            $db->prepare("UPDATE scan_runs SET files_removed = ?, finalize_step = 1, last_progress_at = ? WHERE id = ?")
               ->execute([$stepRemoved, $nowStr, $runId]);
            $db->commit();
            $removed = $stepRemoved;
            $step = 1;
            if (microtime(true) >= $deadline) {
                return contentScanFinalizeIncomplete($removed, $dirErrors);
            }
        }

        // Steps 2-5: per-source summary rebuilds, one committed transaction each.
        // step => [table, value-column, normalized group/value expression]
        $rebuilds = [
            2 => ['summary_by_extension',     'extension',     "COALESCE(NULLIF(extension, ''), '(none)')"],
            3 => ['summary_by_folder',        'root_folder',   "COALESCE(root_folder, '(root)')"],
            4 => ['summary_by_modified_year', 'modified_year', "COALESCE(substr(modified_at, 1, 4), 'Unknown')"],
            5 => ['summary_by_accessed_year', 'accessed_year', "COALESCE(substr(accessed_at, 1, 4), 'Unknown')"],
        ];
        foreach ($rebuilds as $n => [$table, $col, $expr]) {
            if ($step < $n) {
                $db->beginTransaction();
                $db->prepare("DELETE FROM {$table} WHERE source = ?")->execute([$source]);
                // Grouping on the normalized expression collapses NULL/'' into a
                // single bucket, so the (source, {$col}) primary key can't collide.
                $db->prepare("INSERT INTO {$table} (source, {$col}, file_count, total_size_bytes)
                    SELECT source, {$expr}, COUNT(*), COALESCE(SUM(size_bytes), 0)
                    FROM files WHERE source = ? GROUP BY {$expr}")->execute([$source]);
                $db->prepare("UPDATE scan_runs SET finalize_step = ?, last_progress_at = ? WHERE id = ?")
                   ->execute([$n, $nowStr, $runId]);
                $db->commit();
                $step = $n;
                if (microtime(true) >= $deadline) {
                    return contentScanFinalizeIncomplete($removed, $dirErrors);
                }
            }
        }

        // Step 6: per-source totals + mark completed + drop the worklist.
        if ($step < 6) {
            $totalStmt = $db->prepare("SELECT COUNT(*), COALESCE(SUM(size_bytes), 0) FROM files WHERE source = ?");
            $totalStmt->execute([$source]);
            $totalRow  = $totalStmt->fetch(PDO::FETCH_NUM) ?: [0, 0];
            $totalFiles = (int)$totalRow[0];
            $totalSize  = (int)$totalRow[1];

            $note = $dirErrors > 0 ? ($dirErrors . ' directories unreadable; orphan removal skipped this run') : null;
            $db->beginTransaction();
            $db->prepare("UPDATE scan_runs SET completed_at = datetime('now', 'localtime'), status = 'completed', phase = 'completed',
                finalize_step = 6, last_progress_at = ?, total_files = ?, total_size_bytes = ?, error_message = ? WHERE id = ?")
               ->execute([$nowStr, $totalFiles, $totalSize, $note, $runId]);
            $db->prepare("DELETE FROM scan_dirs WHERE run_id = ?")->execute([$runId]);
            if ($config['prune_days'] > 0) {
                // Opt-in retention cap on the change log; off by default so the
                // log keeps the full filesystem-evolution history (#282).
                $cutoff = $config['now']->modify('-' . $config['prune_days'] . ' days')->format('Y-m-d H:i:s');
                $db->prepare("DELETE FROM scan_changes WHERE logged_at < ?")->execute([$cutoff]);
            }
            $db->commit();
        } else {
            // Already finalized (idempotent re-entry): read back the stored totals.
            $totalStmt = $db->prepare("SELECT total_files, total_size_bytes FROM scan_runs WHERE id = ?");
            $totalStmt->execute([$runId]);
            $tr = $totalStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $totalFiles = (int)($tr['total_files'] ?? 0);
            $totalSize  = (int)($tr['total_size_bytes'] ?? 0);
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        // Leave the run in the finalizing phase (status stays 'running') so the
        // next invocation retries FROM THE LAST COMMITTED STEP; the stale guard
        // abandons it only if it keeps failing.
        $db->prepare("UPDATE scan_runs SET error_message = ? WHERE id = ?")
           ->execute(['finalize: ' . $e->getMessage(), $runId]);
        return ['removed' => $removed, 'total_files' => 0, 'total_size_bytes' => 0, 'dir_errors' => $dirErrors, 'complete' => false, 'error' => $e->getMessage()];
    }

    // Checkpoint AFTER the transaction commits (it cannot run inside one).
    try {
        $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    } catch (Throwable $e) {
        // Non-fatal — the WAL will checkpoint on a later opportunity.
    }

    return ['removed' => $removed, 'total_files' => $totalFiles, 'total_size_bytes' => $totalSize, 'dir_errors' => $dirErrors, 'complete' => true, 'error' => null];
}

/**
 * Result for a finalize that reached its time budget mid-way: durable progress
 * has been committed, the run stays in the finalizing phase, and the next
 * invocation resumes. This is normal progress, not an error.
 *
 * @return array{removed:int,total_files:int,total_size_bytes:int,dir_errors:int,complete:bool,error:null}
 */
function contentScanFinalizeIncomplete(int $removed, int $dirErrors): array
{
    return ['removed' => $removed, 'total_files' => 0, 'total_size_bytes' => 0, 'dir_errors' => $dirErrors, 'complete' => false, 'error' => null];
}

/**
 * Dry run: walk the tree read-only and report what a scan would see. No DB
 * writes, no worklist — a simple preview.
 *
 * @param array<string,mixed> $config normalized config
 * @return array<string,mixed>
 */
function contentScanDryRun(array $config): array
{
    $scanned = 0;
    $totalSize = 0;
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($config['scan_root'], FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $scanned++;
                $totalSize += (int)$file->getSize();
            }
        }
    } catch (Throwable $e) {
        return ['action' => 'dry_run', 'error' => $e->getMessage(), 'scanned' => $scanned, 'total_size_bytes' => $totalSize];
    }
    return ['action' => 'dry_run', 'error' => null, 'scanned' => $scanned, 'total_size_bytes' => $totalSize];
}

/**
 * Run one budgeted invocation. Applies gating (resume an in-progress run,
 * abandon a stale or force-superseded one, or start a fresh daily pass),
 * processes a budget of directories, and finalizes when the worklist drains and
 * time remains.
 *
 * This is the single entry point the CLI dispatchers call once per invocation;
 * a frequently-scheduled task re-invokes until the run completes.
 *
 * @param array<string,mixed> $config raw config (see contentScanNormalizeConfig)
 * @return array<string,mixed> structured result describing what happened
 */
function contentScanRunOnce(PDO $db, array $config): array
{
    $config = contentScanNormalizeConfig($config);
    contentScanEnsureSchema($db);

    $source = $config['source'];
    $now    = $config['now'];

    if ($config['dry_run']) {
        return contentScanDryRun($config);
    }

    // 1. Resolve the run to work on.
    $run = contentScanFindActiveRun($db, $source);
    $abandoned = null;

    // A run idle (no completed directory) longer than stale_hours is wedged.
    if ($run !== null && contentScanRunIdleSeconds($run, $now) > $config['stale_hours'] * 3600) {
        $abandoned = (int)$run['id'];
        contentScanAbandonRun($db, $abandoned, 'stale: no progress for over ' . $config['stale_hours'] . 'h');
        $run = null;
    }

    // An explicit --force/--full supersedes any in-progress run with a fresh pass.
    if ($run !== null && ($config['force'] || $config['scan_type'] === 'full')) {
        $abandoned = (int)$run['id'];
        contentScanAbandonRun($db, $abandoned, 'superseded by a forced pass');
        $run = null;
    }

    $action = 'resumed';
    if ($run === null) {
        $due = $config['force'] || $config['scan_type'] === 'full'
            || contentScanFreshRunDue($db, $source, $now, $config['daily_hour']);
        if (!$due) {
            return [
                'action'   => 'noop',
                'run_id'   => null,
                'phase'    => null,
                'message'  => 'No scan due and none in progress.',
                'abandoned' => $abandoned,
                'stats'    => ['files' => 0, 'added' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0],
            ];
        }
        $run = contentScanStartRun($db, $config);
        $action = 'started';
    }

    // 2. Finalizing phase (transitioned last invocation, or a prior finalize
    //    was interrupted): resume finalize and return.
    if (($run['phase'] ?? 'scanning') === 'finalizing') {
        $fin = contentScanFinalize($db, $run, $config);
        $status = $fin['error'] !== null ? 'error' : ($fin['complete'] ? 'completed' : 'finalizing');
        return contentScanBuildResult($db, $run, $config, $status, [
            'stats' => ['files' => 0, 'added' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => $fin['removed']],
            'finalize' => $fin,
            'abandoned' => $abandoned,
            'message' => ($fin['complete'] || $fin['error'] !== null) ? null : 'Finalizing (resumable); continuing next invocation.',
        ]);
    }

    // 3. Scanning phase: make sure the worklist is seeded, then process a budget.
    contentScanEnsureSeeded($db, $run, $config);
    $work = contentScanProcessBudget($db, $run, $config);
    $stats = [
        'files' => $work['files'], 'added' => $work['added'], 'updated' => $work['updated'],
        'unchanged' => $work['unchanged'], 'removed' => 0,
    ];

    if (!$work['scanning_complete']) {
        return contentScanBuildResult($db, $run, $config, $action, [
            'stats' => $stats,
            'dirs_processed' => $work['dirs_processed'],
            'dirs_pending' => $work['dirs_pending'],
            'abandoned' => $abandoned,
            'message' => sprintf('Budget reached; %d directories remaining.', $work['dirs_pending']),
        ]);
    }

    // Worklist drained — transition to finalizing and run the (budgeted,
    // resumable) finalize. If it does not finish within the budget it commits
    // its completed sub-steps and the next invocation resumes.
    $db->prepare("UPDATE scan_runs SET phase = 'finalizing' WHERE id = ?")->execute([(int)$run['id']]);
    $run['phase'] = 'finalizing';
    $fin = contentScanFinalize($db, $run, $config);
    $stats['removed'] = $fin['removed'];
    $status = $fin['error'] !== null ? 'error' : ($fin['complete'] ? 'completed' : 'finalizing');

    return contentScanBuildResult($db, $run, $config, $status, [
        'stats' => $stats,
        'dirs_processed' => $work['dirs_processed'],
        'dirs_pending' => 0,
        'finalize' => $fin,
        'abandoned' => $abandoned,
        'message' => ($fin['complete'] || $fin['error'] !== null) ? null : 'Finalizing (resumable); continuing next invocation.',
    ]);
}

/**
 * Assemble the structured result returned by contentScanRunOnce, re-reading the
 * run's accumulated tallies.
 *
 * @param array<string,mixed> $run
 * @param array<string,mixed> $config
 * @param array<string,mixed> $extra
 * @return array<string,mixed>
 */
function contentScanBuildResult(PDO $db, array $run, array $config, string $action, array $extra): array
{
    $stmt = $db->prepare("SELECT status, phase, files_scanned, files_added, files_updated, files_removed, total_files, total_size_bytes FROM scan_runs WHERE id = ?");
    $stmt->execute([(int)$run['id']]);
    $current = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    return array_merge([
        'action'   => $action,
        'run_id'   => (int)$run['id'],
        'source'   => $config['source'],
        'phase'    => $current['phase'] ?? ($run['phase'] ?? null),
        'status'   => $current['status'] ?? null,
        'run_totals' => [
            'files_scanned' => (int)($current['files_scanned'] ?? 0),
            'files_added'   => (int)($current['files_added'] ?? 0),
            'files_updated' => (int)($current['files_updated'] ?? 0),
            'files_removed' => (int)($current['files_removed'] ?? 0),
            'total_files'   => (int)($current['total_files'] ?? 0),
            'total_size_bytes' => (int)($current['total_size_bytes'] ?? 0),
        ],
        'message'  => $extra['message'] ?? null,
    ], $extra);
}

// =====================================================================
// Dispatcher
// =====================================================================

$options = getopt('', [
    'full', 'force', 'loop', 'dry-run',
    'scan-root:', 'source:', 'db-path:', 'batch:', 'delay:',
    'max-seconds:', 'hour:', 'stale-hours:', 'max-dirs:',
]);

$configFile = __DIR__ . '/scanner-config.php';
$fileConfig = file_exists($configFile) ? (require $configFile) : [];

$dbPath   = $options['db-path']   ?? ($fileConfig['db_path']   ?? '');
$source   = $options['source']    ?? ($fileConfig['source']    ?? 'learning');
$scanRoot = $options['scan-root'] ?? ($fileConfig['scan_root'] ?? '');

if ($dbPath === '') {
    echo "ERROR: No database path configured.\n";
    echo "       Create scanner-config.php or use --db-path=PATH\n";
    exit(1);
}
if ($scanRoot === '') {
    echo "ERROR: No scan root configured.\n";
    echo "       Create scanner-config.php or use --scan-root=PATH\n";
    exit(1);
}
if (!is_dir($scanRoot)) {
    echo "ERROR: Scan root does not exist: $scanRoot\n";
    exit(1);
}

$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA journal_mode = WAL');
$db->exec('PRAGMA foreign_keys = ON');

$dryRun = isset($options['dry-run']);
$loop   = isset($options['loop']);

$scanConfig = [
    'source'      => $source,
    'scan_root'   => $scanRoot,
    'scan_type'   => isset($options['full']) ? 'full' : 'incremental',
    'force'       => isset($options['full']) || isset($options['force']),
    'dry_run'     => $dryRun,
    'max_seconds' => isset($options['max-seconds']) ? (int)$options['max-seconds'] : 40,
    'daily_hour'  => isset($options['hour']) ? (int)$options['hour'] : 2,
    'stale_hours' => isset($options['stale-hours']) ? (int)$options['stale-hours'] : 3,
    'batch'       => isset($options['batch']) ? (int)$options['batch'] : 1000,
    'delay_ms'    => isset($options['delay']) ? (int)$options['delay'] : 0,
    'max_dirs'    => isset($options['max-dirs']) ? (int)$options['max-dirs'] : null,
    'logger'      => static function (string $line): void {
        echo $line;
    },
];

$timestamp = date('Y-m-d H:i:s');
echo "=== Content Folder Scan (standalone) — $timestamp ===\n";
echo "Source: $source | Root: $scanRoot\n";
echo "DB: $dbPath\n";
echo 'Mode: ' . ($dryRun ? 'DRY RUN' : ($loop ? 'loop until complete' : 'budgeted (' . $scanConfig['max_seconds'] . 's)')) . "\n\n";

$report = static function (array $res): void {
    $action = $res['action'] ?? 'unknown';
    if ($action === 'dry_run') {
        echo sprintf(
            "DRY RUN: %s files, %s (no changes written)%s\n",
            number_format($res['scanned'] ?? 0),
            contentScanFormatSizeHuman((int)($res['total_size_bytes'] ?? 0)),
            ($res['error'] ?? null) ? " — ERROR: {$res['error']}" : ''
        );
        return;
    }
    if ($action === 'noop') {
        echo "No scan due and none in progress.\n";
        return;
    }
    $t = $res['run_totals'] ?? [];
    echo sprintf(
        "%s (run #%d, phase=%s): scanned=%s added=%s updated=%s removed=%s\n",
        strtoupper($action),
        $res['run_id'] ?? 0,
        $res['phase'] ?? '?',
        number_format((int)($t['files_scanned'] ?? 0)),
        number_format((int)($t['files_added'] ?? 0)),
        number_format((int)($t['files_updated'] ?? 0)),
        number_format((int)($t['files_removed'] ?? 0))
    );
    if (!empty($res['message'])) {
        echo '  ' . $res['message'] . "\n";
    }
    if (!empty($res['finalize']['error'])) {
        echo '  WARNING: finalize failed (will retry next run): ' . $res['finalize']['error'] . "\n";
    }
};

$exitCode = 0;
$guard = 0;
do {
    $result = contentScanRunOnce($db, $scanConfig);
    $report($result);

    $action = $result['action'] ?? 'unknown';
    // In loop mode keep resuming the in-progress run until it finishes. After the
    // first pass, drop force/full so we RESUME the run we started rather than
    // abandoning and restarting it each iteration.
    $scanConfig['force'] = false;
    $scanConfig['scan_type'] = 'incremental';
    $keepGoing = $loop && !in_array($action, ['completed', 'noop', 'dry_run'], true) && ++$guard < 10000;

    if (($result['error'] ?? null) && $action === 'dry_run') {
        $exitCode = 1;
    }
} while ($keepGoing);

echo "\nDone.\n";
exit($exitCode);
