<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Content Inventory Trash Mover
 *
 * Processes approved deletion queue items by moving files from production
 * content folders to the trash staging folder, preserving directory
 * structure for potential restore.
 *
 * Usage:
 *   php tools/content-inventory-trash.php                   # Process all approved items
 *   php tools/content-inventory-trash.php --batch=100      # Limit to N items
 *   php tools/content-inventory-trash.php --dry-run        # Preview without moving
 *
 * Windows Task Scheduler:
 *   php C:\path\to\lsapp5000\tools\content-inventory-trash.php >> C:\path\to\storage\sync\logs\content-trash.log 2>&1
 */

// ----- Parse CLI arguments -----
$options = getopt('', ['batch:', 'dry-run']);
$batchSize = isset($options['batch']) ? max(1, (int)$options['batch']) : 0; // 0 = unlimited
$dryRun = isset($options['dry-run']);

// ----- Bootstrap -----
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';

$timestamp = date('Y-m-d H:i:s');
echo "=== Content Inventory Trash Mover — $timestamp ===\n";
echo $dryRun ? "DRY RUN\n" : "";

// Validate that at least one source has scan_root and trash_root configured
$configuredSources = [];
foreach (CONTENT_INVENTORY_SOURCES as $key => $cfg) {
    if (($cfg['scan_root'] ?? '') !== '' && ($cfg['trash_root'] ?? '') !== '') {
        $configuredSources[$key] = $cfg;
    }
}

if (empty($configuredSources)) {
    echo "ERROR: No sources have both scan_root and trash_root configured.\n";
    echo "Set them in config.local.php via CONTENT_INVENTORY_SOURCES.\n";
    exit(1);
}

// Ensure trash directories exist
foreach ($configuredSources as $key => $cfg) {
    if (!is_dir($cfg['trash_root']) && !$dryRun) {
        if (!mkdir($cfg['trash_root'], 0755, true)) {
            echo "ERROR: Could not create trash directory for '$key': {$cfg['trash_root']}\n";
            exit(1);
        }
        echo "Created trash directory for '$key': {$cfg['trash_root']}\n";
    }
}

$db = getContentInventoryDb();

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

$updateStmt = $db->prepare("
    UPDATE deletion_queue SET status = 'completed', trash_path = ?, completed_at = datetime('now', 'localtime')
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
    $itemSource = $item['source'] ?? 'learning';

    // Look up scan_root and trash_root for this item's source
    $srcCfg = $configuredSources[$itemSource] ?? null;
    if ($srcCfg === null) {
        echo sprintf("  [%d] SKIP — source '%s' not configured for trash\n", $item['id'], $itemSource);
        $stats['skipped']++;
        continue;
    }
    $itemScanRoot = rtrim(str_replace('\\', '/', $srcCfg['scan_root']), '/');
    $itemTrashRoot = $srcCfg['trash_root'];

    // Compute relative path from scan root
    if (stripos($normalizedOriginal, $itemScanRoot . '/') === 0) {
        $relativePath = substr($normalizedOriginal, strlen($itemScanRoot) + 1);
    } else {
        $relativePath = basename($originalPath);
    }

    // Build trash path: trash_root/YYYY-MM-DD/relative_path
    $approvalDate = $item['reviewed_at'] ? date('Y-m-d', strtotime($item['reviewed_at'])) : date('Y-m-d');
    $trashPath = $itemTrashRoot . DIRECTORY_SEPARATOR . $approvalDate . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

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
