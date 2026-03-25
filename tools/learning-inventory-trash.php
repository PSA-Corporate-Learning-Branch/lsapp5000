<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Learning Inventory Trash Mover
 *
 * Processes approved deletion queue items by moving files from the
 * production /Learning folder to the trash staging folder, preserving
 * directory structure for potential restore.
 *
 * Usage:
 *   php tools/learning-inventory-trash.php                 # Process all approved items
 *   php tools/learning-inventory-trash.php --batch=100     # Limit to N items
 *   php tools/learning-inventory-trash.php --dry-run       # Preview without moving
 *
 * Windows Task Scheduler:
 *   php C:\path\to\lsapp5000\tools\learning-inventory-trash.php >> C:\path\to\storage\sync\logs\learning-trash.log 2>&1
 */

// ----- Parse CLI arguments -----
$options = getopt('', ['batch:', 'dry-run']);
$batchSize = isset($options['batch']) ? max(1, (int)$options['batch']) : 0; // 0 = unlimited
$dryRun = isset($options['dry-run']);

// ----- Bootstrap -----
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/learning_inventory_db.php';

$scanRoot = LEARNING_INVENTORY_SCAN_ROOT;
$trashRoot = LEARNING_INVENTORY_TRASH_ROOT;

$timestamp = date('Y-m-d H:i:s');
echo "=== Learning Inventory Trash Mover — $timestamp ===\n";
echo $dryRun ? "DRY RUN\n" : "";

if ($trashRoot === '') {
    echo "ERROR: LEARNING_INVENTORY_TRASH_ROOT not configured.\n";
    echo "Set it in config.local.php, e.g.:\n";
    echo "  define('LEARNING_INVENTORY_TRASH_ROOT', 'E:\\\\Learning\\\\_trash');\n";
    exit(1);
}

if ($scanRoot === '') {
    echo "ERROR: LEARNING_INVENTORY_SCAN_ROOT not configured.\n";
    exit(1);
}

if (!is_dir($trashRoot) && !$dryRun) {
    if (!mkdir($trashRoot, 0755, true)) {
        echo "ERROR: Could not create trash directory: $trashRoot\n";
        exit(1);
    }
    echo "Created trash directory: $trashRoot\n";
}

$db = getLearningInventoryDb();

// ----- Fetch approved items -----
$query = "SELECT * FROM deletion_queue WHERE status = 'approved' ORDER BY flagged_at ASC";
if ($batchSize > 0) {
    $query .= " LIMIT $batchSize";
}
$items = $db->query($query)->fetchAll();

if (empty($items)) {
    echo "No approved items to process.\n";
    exit(0);
}

echo "Processing " . count($items) . " approved items...\n\n";

// Normalize scan root for path manipulation
$normalizedScanRoot = rtrim(str_replace('\\', '/', $scanRoot), '/');

$updateStmt = $db->prepare("
    UPDATE deletion_queue SET status = 'completed', trash_path = ?, completed_at = datetime('now')
    WHERE id = ?
");
$failStmt = $db->prepare("
    UPDATE deletion_queue SET status = 'failed', error_message = ?
    WHERE id = ?
");
$fileStatusStmt = $db->prepare("UPDATE files SET queue_status = 'completed' WHERE id = ?");

$stats = ['moved' => 0, 'failed' => 0, 'skipped' => 0];

foreach ($items as $item) {
    $originalPath = $item['original_path'];
    $normalizedOriginal = str_replace('\\', '/', $originalPath);

    // Compute relative path from scan root
    if (stripos($normalizedOriginal, $normalizedScanRoot . '/') === 0) {
        $relativePath = substr($normalizedOriginal, strlen($normalizedScanRoot) + 1);
    } else {
        $relativePath = basename($originalPath);
    }

    // Build trash path: trash_root/YYYY-MM-DD/relative_path
    $approvalDate = $item['reviewed_at'] ? date('Y-m-d', strtotime($item['reviewed_at'])) : date('Y-m-d');
    $trashPath = $trashRoot . DIRECTORY_SEPARATOR . $approvalDate . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

    echo sprintf("  [%d] %s\n", $item['id'], $relativePath);

    if (!file_exists($originalPath)) {
        echo "    SKIP — file not found on disk\n";
        if (!$dryRun) {
            $updateStmt->execute([$trashPath, $item['id']]);
            $fileStatusStmt->execute([$item['file_id']]);
        }
        $stats['skipped']++;
        continue;
    }

    if ($dryRun) {
        echo "    -> $trashPath\n";
        $stats['moved']++;
        continue;
    }

    // Create target directory
    $trashDir = dirname($trashPath);
    if (!is_dir($trashDir)) {
        if (!mkdir($trashDir, 0755, true)) {
            $error = "Could not create directory: $trashDir";
            echo "    FAIL — $error\n";
            $failStmt->execute([$error, $item['id']]);
            $stats['failed']++;
            continue;
        }
    }

    // Move file (rename for same-volume, copy+unlink for cross-volume)
    $moved = @rename($originalPath, $trashPath);
    if (!$moved) {
        // Try copy + unlink as fallback (cross-volume)
        $copied = @copy($originalPath, $trashPath);
        if ($copied) {
            @unlink($originalPath);
            $moved = true;
        }
    }

    if ($moved) {
        $updateStmt->execute([$trashPath, $item['id']]);
        $fileStatusStmt->execute([$item['file_id']]);
        echo "    OK\n";
        $stats['moved']++;
    } else {
        $error = error_get_last()['message'] ?? 'Unknown error';
        $failStmt->execute([$error, $item['id']]);
        echo "    FAIL — $error\n";
        $stats['failed']++;
    }
}

// ----- Summary -----
echo "\n=== Summary ===\n";
echo "  Moved:   {$stats['moved']}\n";
echo "  Skipped: {$stats['skipped']}\n";
echo "  Failed:  {$stats['failed']}\n";
if ($dryRun) {
    echo "  (DRY RUN — no files were moved)\n";
}
