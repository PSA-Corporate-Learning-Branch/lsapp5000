<?php

/**
 * Standalone Content Inventory Scanner
 *
 * Self-contained filesystem scanner that writes to the shared content inventory
 * SQLite database. No dependency on the main application — can be deployed
 * independently to any server that has filesystem access to the database.
 *
 * Configuration:
 *   Place a scanner-config.php alongside this file (see scanner-config.example.php),
 *   or pass all settings via CLI arguments.
 *
 * Usage:
 *   php content-inventory-scanner-standalone.php                        # Uses scanner-config.php
 *   php content-inventory-scanner-standalone.php --db-path=D:\path.db   # Override DB path
 *   php content-inventory-scanner-standalone.php --source=public        # Override source
 *   php content-inventory-scanner-standalone.php --scan-root=E:\path    # Override scan root
 *   php content-inventory-scanner-standalone.php --full                 # Full re-scan
 *   php content-inventory-scanner-standalone.php --batch=2000           # Commit every N files
 *   php content-inventory-scanner-standalone.php --delay=100            # Milliseconds between batches
 *   php content-inventory-scanner-standalone.php --dry-run              # Preview without changes
 *
 * Windows Task Scheduler example:
 *   php E:\WebSites\NonSSOLearning\content-inventory-scanner-standalone.php >> D:\logs\scan.log 2>&1
 */

// ----- CLI-only guard -----
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Forbidden: CLI access only.\n";
    exit;
}

// ----- Parse CLI arguments -----
$options = getopt('', ['full', 'scan-root:', 'source:', 'db-path:', 'batch:', 'delay:', 'dry-run']);
$fullScan = isset($options['full']);
$batchSize = isset($options['batch']) ? max(100, (int) $options['batch']) : 1000;
$delayMs = isset($options['delay']) ? max(0, (int) $options['delay']) : 0;
$dryRun = isset($options['dry-run']);

// ----- Load config file (if present) -----
$configFile = __DIR__ . '/scanner-config.php';
$config = file_exists($configFile) ? (require $configFile) : [];

$dbPath   = $options['db-path']   ?? ($config['db_path']   ?? '');
$source   = $options['source']    ?? ($config['source']    ?? 'learning');
$scanRoot = $options['scan-root'] ?? ($config['scan_root'] ?? '');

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

// ----- Database connection -----
$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA journal_mode = WAL');
$db->exec('PRAGMA foreign_keys = ON');

// ----- Classification rules -----
$junkNames = ['Thumbs.db', 'thumbs.db', '.DS_Store', 'desktop.ini', '.thumbs'];
$junkPatterns = ['~$'];
$junkExtensions = ['.tmp', '.bak', '.old'];
$deadTechExtensions = ['.swf', '.flv', '.fla', '.dcr', '.dir'];

function classifyJunk(string $name, string $extension): bool
{
    global $junkNames, $junkPatterns, $junkExtensions;
    if (in_array($name, $junkNames, true)) {
        return true;
    }
    foreach ($junkPatterns as $pattern) {
        if (str_starts_with($name, $pattern)) {
            return true;
        }
    }
    return in_array($extension, $junkExtensions, true);
}

function classifyDeadTech(string $extension): bool
{
    global $deadTechExtensions;
    return in_array($extension, $deadTechExtensions, true);
}

function extractRootFolder(string $fullPath, string $prefix): string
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

function computeDepth(string $directory, string $prefix): int
{
    $normalized = str_replace('\\', '/', $directory);
    $normalizedPrefix = rtrim(str_replace('\\', '/', $prefix), '/');
    if (strcasecmp($normalized, $normalizedPrefix) === 0) {
        return 0;
    }
    $relative = substr($normalized, strlen($normalizedPrefix) + 1);
    return ($relative === '' || $relative === false) ? 0 : substr_count($relative, '/') + 1;
}

function formatSizeHuman(int $bytes): string
{
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 1) . ' GB';
    }
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    return number_format($bytes / 1024, 1) . ' KB';
}

// ----- Begin scan -----
$timestamp = date('Y-m-d H:i:s');
$scanType = $fullScan ? 'full' : 'incremental';
echo "=== Content Folder Scan (standalone) — $timestamp ===\n";
echo "Source: $source | Root: $scanRoot\n";
echo "DB: $dbPath\n";
echo "Type: $scanType | Batch: $batchSize | Delay: {$delayMs}ms";
echo $dryRun ? " | DRY RUN\n" : "\n";
echo "\n";

// Create scan run
$scanRunId = null;
if (!$dryRun) {
    $db->prepare("INSERT INTO scan_runs (started_at, scan_type, scan_root, status, source) VALUES (?, ?, ?, 'running', ?)")
       ->execute([$timestamp, $scanType, $scanRoot, $source]);
    $scanRunId = $db->lastInsertId();
}

// Load paths in the deletion pipeline
$trashedPaths = [];
$trashedTable = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='deletion_queue'")->fetchColumn();
if ($trashedTable) {
    $trashedStmt = $db->query("SELECT original_path FROM deletion_queue WHERE status IN ('approved', 'completed')");
    while ($row = $trashedStmt->fetch()) {
        $trashedPaths[$row['original_path']] = true;
    }
    if (!empty($trashedPaths)) {
        echo "Excluding " . number_format(count($trashedPaths)) . " files in deletion pipeline.\n";
    }
}

// For incremental: load existing paths (scoped to source)
$existingFiles = [];
if (!$fullScan) {
    $stmt = $db->prepare("SELECT full_path, modified_at, size_bytes FROM files WHERE source = ?");
    $stmt->execute([$source]);
    while ($row = $stmt->fetch()) {
        $existingFiles[$row['full_path']] = [
            'modified_at' => $row['modified_at'],
            'size_bytes' => (int) $row['size_bytes'],
        ];
    }
    echo "Loaded " . number_format(count($existingFiles)) . " existing file records for comparison.\n";
}

// For full scan: clear non-queued files for this source
if ($fullScan && !$dryRun) {
    $db->prepare("DELETE FROM files WHERE source = ? AND queue_status IS NULL")->execute([$source]);
    echo "Cleared existing '$source' file records for full re-scan.\n";
}

// Prepare statements
$insertStmt = $db->prepare("INSERT INTO files (full_path, directory, name, extension, size_bytes, created_at, modified_at, accessed_at, root_folder, depth, is_junk, is_dead_tech, first_seen_at, last_scanned_at, source) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, datetime('now', 'localtime'), datetime('now', 'localtime'), ?)");
$updateStmt = $db->prepare("UPDATE files SET size_bytes = ?, modified_at = ?, accessed_at = ?, is_junk = ?, is_dead_tech = ?, last_scanned_at = datetime('now', 'localtime') WHERE full_path = ?");
$touchStmt = $db->prepare("UPDATE files SET last_scanned_at = datetime('now', 'localtime') WHERE full_path = ?");

// Scan
$stats = ['scanned' => 0, 'added' => 0, 'updated' => 0, 'unchanged' => 0];
$totalSize = 0;
$startTime = microtime(true);

if (!$dryRun) {
    $db->beginTransaction();
}

try {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($scanRoot, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }

        $fullPath = $file->getPathname();
        if (isset($trashedPaths[$fullPath])) {
            continue;
        }

        $name = $file->getFilename();
        $extension = strtolower('.' . $file->getExtension());
        if ($extension === '.') {
            $extension = '';
        }
        $directory = $file->getPath();
        $sizeBytes = $file->getSize();
        $createdAt = date('Y-m-d H:i:s', $file->getCTime());
        $modifiedAt = date('Y-m-d H:i:s', $file->getMTime());
        $accessedAt = date('Y-m-d H:i:s', $file->getATime());

        $rootFolder = extractRootFolder($fullPath, $scanRoot);
        $depth = computeDepth($directory, $scanRoot);
        $isJunk = classifyJunk($name, $extension) ? 1 : 0;
        $isDeadTech = classifyDeadTech($extension) ? 1 : 0;

        $totalSize += $sizeBytes;
        $stats['scanned']++;

        if ($fullScan) {
            if (!$dryRun) {
                $insertStmt->execute([
                    $fullPath, $directory, $name, $extension, $sizeBytes,
                    $createdAt, $modifiedAt, $accessedAt,
                    $rootFolder, $depth, $isJunk, $isDeadTech, $source,
                ]);
            }
            $stats['added']++;
        } else {
            if (!isset($existingFiles[$fullPath])) {
                if (!$dryRun) {
                    $insertStmt->execute([
                        $fullPath, $directory, $name, $extension, $sizeBytes,
                        $createdAt, $modifiedAt, $accessedAt,
                        $rootFolder, $depth, $isJunk, $isDeadTech, $source,
                    ]);
                }
                $stats['added']++;
            } elseif ($existingFiles[$fullPath]['modified_at'] !== $modifiedAt
                   || $existingFiles[$fullPath]['size_bytes'] !== $sizeBytes) {
                if (!$dryRun) {
                    $updateStmt->execute([$sizeBytes, $modifiedAt, $accessedAt, $isJunk, $isDeadTech, $fullPath]);
                }
                $stats['updated']++;
            } else {
                if (!$dryRun) {
                    $touchStmt->execute([$fullPath]);
                }
                $stats['unchanged']++;
            }
        }

        if ($stats['scanned'] % $batchSize === 0) {
            if (!$dryRun) {
                $db->commit();
                $db->beginTransaction();
            }
            $elapsed = microtime(true) - $startTime;
            $rate = $stats['scanned'] / $elapsed;
            echo sprintf(
                "  %s files scanned (+%d ~%d) %.0f/sec\r",
                number_format($stats['scanned']),
                $stats['added'],
                $stats['updated'],
                $rate
            );
            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }
        }
    }

    if (!$dryRun) {
        $db->commit();
    }
} catch (Exception $e) {
    if (!$dryRun) {
        $db->rollBack();
        $db->prepare("UPDATE scan_runs SET status = 'failed', error_message = ?, completed_at = datetime('now', 'localtime') WHERE id = ?")
           ->execute([$e->getMessage(), $scanRunId]);
    }
    echo "\nERROR: " . $e->getMessage() . "\n";
    exit(1);
}

$elapsed = microtime(true) - $startTime;
echo sprintf("\n  Scanned %s files in %.1f seconds\n", number_format($stats['scanned']), $elapsed);

// Remove orphaned files (scoped to source)
$removedCount = 0;
if (!$fullScan && !$dryRun) {
    echo "Checking for removed files...\n";
    $orphanStmt = $db->prepare("DELETE FROM files WHERE source = ? AND last_scanned_at < ? AND queue_status IS NULL");
    $orphanStmt->execute([$source, $timestamp]);
    $removedCount = $orphanStmt->rowCount();
    if ($removedCount > 0) {
        echo "  Removed $removedCount orphaned file records.\n";
    }
}

// Rebuild summary tables
if (!$dryRun) {
    echo "Rebuilding summary tables...\n";

    $db->exec("DELETE FROM summary_by_extension");
    $db->exec("INSERT INTO summary_by_extension (source, extension, file_count, total_size_bytes)
        SELECT source, COALESCE(NULLIF(extension, ''), '(none)'), COUNT(*), SUM(size_bytes) FROM files GROUP BY source, extension");

    $db->exec("DELETE FROM summary_by_folder");
    $db->exec("INSERT INTO summary_by_folder (source, root_folder, file_count, total_size_bytes)
        SELECT source, root_folder, COUNT(*), SUM(size_bytes) FROM files GROUP BY source, root_folder");

    $db->exec("DELETE FROM summary_by_modified_year");
    $db->exec("INSERT INTO summary_by_modified_year (source, modified_year, file_count, total_size_bytes)
        SELECT source, COALESCE(substr(modified_at, 1, 4), 'unknown'), COUNT(*), SUM(size_bytes) FROM files GROUP BY source, substr(modified_at, 1, 4)");

    $db->exec("DELETE FROM summary_by_accessed_year");
    $db->exec("INSERT INTO summary_by_accessed_year (source, accessed_year, file_count, total_size_bytes)
        SELECT source, COALESCE(substr(accessed_at, 1, 4), 'unknown'), COUNT(*), SUM(size_bytes) FROM files GROUP BY source, substr(accessed_at, 1, 4)");

    $totalFiles = (int) $db->query("SELECT COUNT(*) FROM files")->fetchColumn();
    $totalSizeBytes = (int) $db->query("SELECT SUM(size_bytes) FROM files")->fetchColumn();

    $db->prepare("UPDATE scan_runs SET completed_at = datetime('now', 'localtime'), status = 'completed',
        files_scanned = ?, files_added = ?, files_updated = ?, files_removed = ?,
        total_files = ?, total_size_bytes = ?
        WHERE id = ?")
       ->execute([
           $stats['scanned'], $stats['added'], $stats['updated'], $removedCount,
           $totalFiles, $totalSizeBytes, $scanRunId,
       ]);

    echo "  Done.\n";
}

// Summary
echo "\n=== Summary ===\n";
echo "  Source:    $source\n";
echo "  Scanned:  " . number_format($stats['scanned']) . "\n";
echo "  Added:    " . number_format($stats['added']) . "\n";
echo "  Updated:  " . number_format($stats['updated']) . "\n";
echo "  Unchanged:" . number_format($stats['unchanged']) . "\n";
echo "  Removed:  " . number_format($removedCount) . "\n";
echo "  Total:    " . formatSizeHuman($totalSize) . "\n";
if ($dryRun) {
    echo "  (DRY RUN — no changes written)\n";
}
