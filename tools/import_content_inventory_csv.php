<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Import Content Inventory from CSV
 *
 * Seeds the content inventory database from a PowerShell-generated CSV
 * containing file metadata from a production content folder.
 *
 * The CSV is generated on the server with:
 *   Get-ChildItem -Path "E:\...\Learning" -Recurse -File |
 *     Select-Object FullName, DirectoryName, Name, Extension, Length,
 *       CreationTime, LastWriteTime, LastAccessTime |
 *     Export-Csv -Path "E:\content_inventory.csv" -NoTypeInformation
 *
 * Usage:
 *   php tools/import_content_inventory_csv.php
 *   php tools/import_content_inventory_csv.php --csv=path/to/file.csv
 *   php tools/import_content_inventory_csv.php --source=public --scan-root='E:\WebSites\NonSSOLearning'
 *   php tools/import_content_inventory_csv.php --dry-run
 */

// ----- Configuration -----
$defaultScanRoot = 'E:\\WebSites\\Prod\\BCPSA\\Intranet\\wwwroot\\Learning';

$junkNames = ['Thumbs.db', 'thumbs.db', '.DS_Store', 'desktop.ini', '.thumbs'];
$junkPatterns = ['~$'];  // Office temp files start with ~$
$junkExtensions = ['.tmp', '.bak', '.old'];

$deadTechExtensions = ['.swf', '.flv', '.fla', '.dcr', '.dir'];

// ----- Parse CLI arguments -----
$options = getopt('', ['csv:', 'source:', 'scan-root:', 'dry-run']);
$csvPath = $options['csv'] ?? __DIR__ . '/../import-data/content_inventory.csv';
$dryRun = isset($options['dry-run']);

// ----- Bootstrap -----
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';

// Source defaults to 'learning' for backwards compatibility
$source = $options['source'] ?? 'learning';
$sourceConfig = getContentInventorySource($source);
if ($sourceConfig === null) {
    echo "ERROR: Unknown source '$source'. Valid: " . implode(', ', getContentInventorySourceKeys()) . "\n";
    exit(1);
}
$scanRootPrefix = $options['scan-root'] ?? ($sourceConfig['scan_root'] ?: $defaultScanRoot);

$db = getContentInventoryDb();

echo "Content Inventory CSV Import\n";
echo "Source: $source | Scan root: $scanRootPrefix\n";
echo "CSV: $csvPath\n";
echo "Database: " . CONTENT_INVENTORY_DB_PATH . "\n";
if ($dryRun) {
    echo "DRY RUN — no changes will be written\n";
}
echo "\n";

if (!file_exists($csvPath)) {
    echo "ERROR: CSV file not found: $csvPath\n";
    exit(1);
}

/**
 * Parse Windows PowerShell datetime string to ISO 8601.
 * Input format: "M/D/YYYY h:mm:ss AM" or "M/D/YYYY h:mm:ss PM"
 */
function parseWindowsDatetime(string $str): ?string
{
    $str = trim($str);
    if ($str === '') {
        return null;
    }
    $dt = DateTime::createFromFormat('n/j/Y g:i:s A', $str);
    if ($dt === false) {
        // Try 24-hour format as fallback
        $dt = DateTime::createFromFormat('n/j/Y H:i:s', $str);
    }
    return $dt ? $dt->format('Y-m-d H:i:s') : null;
}

/**
 * Extract the root folder (first path segment below the scan root).
 */
function extractRootFolder(string $fullPath, string $prefix): string
{
    // Normalize to forward slashes for consistent parsing
    $normalized = str_replace('\\', '/', $fullPath);
    $normalizedPrefix = str_replace('\\', '/', $prefix);
    $normalizedPrefix = rtrim($normalizedPrefix, '/') . '/';

    if (stripos($normalized, $normalizedPrefix) !== 0) {
        return '(root)';
    }

    $relative = substr($normalized, strlen($normalizedPrefix));
    $firstSlash = strpos($relative, '/');
    if ($firstSlash === false) {
        return '(root files)';
    }
    return substr($relative, 0, $firstSlash);
}

/**
 * Compute directory depth below the scan root.
 */
function computeDepth(string $directory, string $prefix): int
{
    $normalized = str_replace('\\', '/', $directory);
    $normalizedPrefix = str_replace('\\', '/', $prefix);
    $normalizedPrefix = rtrim($normalizedPrefix, '/');

    if (strcasecmp($normalized, $normalizedPrefix) === 0) {
        return 0;
    }

    $relative = substr($normalized, strlen($normalizedPrefix) + 1);
    if ($relative === '' || $relative === false) {
        return 0;
    }

    return substr_count($relative, '/') + 1;
}

/**
 * Classify a file as junk.
 */
function isJunkFile(string $name, string $extension): bool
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
    if (in_array($extension, $junkExtensions, true)) {
        return true;
    }
    return false;
}

/**
 * Classify a file as dead technology.
 */
function isDeadTech(string $extension): bool
{
    global $deadTechExtensions;
    return in_array($extension, $deadTechExtensions, true);
}

// ----- Record scan run -----
if (!$dryRun) {
    $db->prepare("DELETE FROM files WHERE source = ?")->execute([$source]);
    echo "Cleared existing '$source' file records.\n";

    $db->prepare("INSERT INTO scan_runs (started_at, scan_type, scan_root, status, source) VALUES (datetime('now', 'localtime'), 'csv_import', ?, 'running', ?)")
       ->execute([$csvPath, $source]);
    $scanRunId = $db->lastInsertId();
}

// ----- Import -----
$handle = fopen($csvPath, 'r');
if ($handle === false) {
    echo "ERROR: Could not open CSV file.\n";
    exit(1);
}

// Read header
$header = fgetcsv($handle, 0, ',', '"', '');
if ($header === false) {
    echo "ERROR: CSV is empty.\n";
    exit(1);
}

// Map headers to column indexes
$headerMap = array_flip(array_map('trim', $header));
$requiredColumns = ['FullName', 'DirectoryName', 'Name', 'Extension', 'Length', 'CreationTime', 'LastWriteTime', 'LastAccessTime'];
foreach ($requiredColumns as $col) {
    if (!isset($headerMap[$col])) {
        echo "ERROR: Missing required column: $col\n";
        exit(1);
    }
}

$insert = $db->prepare("INSERT INTO files (full_path, directory, name, extension, size_bytes, created_at, modified_at, accessed_at, root_folder, depth, is_junk, is_dead_tech, first_seen_at, last_scanned_at, source) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, datetime('now', 'localtime'), datetime('now', 'localtime'), ?)");

$batchSize = 1000;
$count = 0;
$totalSize = 0;
$startTime = microtime(true);

if (!$dryRun) {
    $db->beginTransaction();
}

while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
    if (count($row) < count($requiredColumns)) {
        continue;
    }

    $fullPath = trim($row[$headerMap['FullName']]);
    $directory = trim($row[$headerMap['DirectoryName']]);
    $name = trim($row[$headerMap['Name']]);
    $extension = strtolower(trim($row[$headerMap['Extension']]));
    $sizeBytes = (int)trim($row[$headerMap['Length']]);
    $createdAt = parseWindowsDatetime(trim($row[$headerMap['CreationTime']]));
    $modifiedAt = parseWindowsDatetime(trim($row[$headerMap['LastWriteTime']]));
    $accessedAt = parseWindowsDatetime(trim($row[$headerMap['LastAccessTime']]));

    $rootFolder = extractRootFolder($fullPath, $scanRootPrefix);
    $depth = computeDepth($directory, $scanRootPrefix);
    $junk = isJunkFile($name, $extension) ? 1 : 0;
    $deadTech = isDeadTech($extension) ? 1 : 0;

    if (!$dryRun) {
        $insert->execute([
            $fullPath, $directory, $name, $extension, $sizeBytes,
            $createdAt, $modifiedAt, $accessedAt,
            $rootFolder, $depth, $junk, $deadTech, $source,
        ]);
    }

    $count++;
    $totalSize += $sizeBytes;

    if ($count % $batchSize === 0) {
        if (!$dryRun) {
            $db->commit();
            $db->beginTransaction();
        }
        $elapsed = microtime(true) - $startTime;
        $rate = $count / $elapsed;
        echo sprintf("  %s files imported (%.0f files/sec)\r", number_format($count), $rate);
    }
}

if (!$dryRun) {
    $db->commit();
}

fclose($handle);
$elapsed = microtime(true) - $startTime;

echo sprintf(
    "\n  Imported %s files (%.1f GB) in %.1f seconds\n\n",
    number_format($count),
    $totalSize / 1024 / 1024 / 1024,
    $elapsed
);

// ----- Rebuild summary tables -----
if (!$dryRun) {
    echo "Rebuilding summary tables...\n";

    $db->exec("DELETE FROM summary_by_extension");
    $db->exec("INSERT INTO summary_by_extension (source, extension, file_count, total_size_bytes)
        SELECT source, COALESCE(NULLIF(extension, ''), '(none)'), COUNT(*), SUM(size_bytes) FROM files GROUP BY source, extension");
    echo "  summary_by_extension\n";

    $db->exec("DELETE FROM summary_by_folder");
    $db->exec("INSERT INTO summary_by_folder (source, root_folder, file_count, total_size_bytes)
        SELECT source, root_folder, COUNT(*), SUM(size_bytes) FROM files GROUP BY source, root_folder");
    echo "  summary_by_folder\n";

    $db->exec("DELETE FROM summary_by_modified_year");
    $db->exec("INSERT INTO summary_by_modified_year (source, modified_year, file_count, total_size_bytes)
        SELECT source, COALESCE(substr(modified_at, 1, 4), 'unknown'), COUNT(*), SUM(size_bytes) FROM files GROUP BY source, substr(modified_at, 1, 4)");
    echo "  summary_by_modified_year\n";

    $db->exec("DELETE FROM summary_by_accessed_year");
    $db->exec("INSERT INTO summary_by_accessed_year (source, accessed_year, file_count, total_size_bytes)
        SELECT source, COALESCE(substr(accessed_at, 1, 4), 'unknown'), COUNT(*), SUM(size_bytes) FROM files GROUP BY source, substr(accessed_at, 1, 4)");
    echo "  summary_by_accessed_year\n";

    // Update scan run
    $db->prepare("UPDATE scan_runs SET completed_at = datetime('now', 'localtime'), status = 'completed',
        files_scanned = ?, files_added = ?, total_files = ?, total_size_bytes = ?
        WHERE id = ?")
       ->execute([$count, $count, $count, $totalSize, $scanRunId]);

    echo "\nImport complete. Scan run ID: $scanRunId\n";
} else {
    echo "DRY RUN complete. No data was written.\n";
}
