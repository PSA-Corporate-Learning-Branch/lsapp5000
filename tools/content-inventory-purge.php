<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Content Inventory Purge
 *
 * Permanently deletes files that have been in the trash folder for N days
 * and removes their records from the database.
 *
 * Usage:
 *   php tools/content-inventory-purge.php                   # Purge files in trash 30+ days
 *   php tools/content-inventory-purge.php --days=7         # Override retention period
 *   php tools/content-inventory-purge.php --dry-run        # Preview without deleting
 */

// ----- Parse CLI arguments -----
$options = getopt('', ['days:', 'dry-run']);
$retentionDays = isset($options['days']) ? max(1, (int)$options['days']) : 30;
$dryRun = isset($options['dry-run']);

// ----- Bootstrap -----
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';

$db = getContentInventoryDb();

$timestamp = date('Y-m-d H:i:s');
echo "=== Content Inventory Purge — $timestamp ===\n";
echo "Retention: $retentionDays days\n";
echo $dryRun ? "DRY RUN\n" : "";
echo "\n";

// ----- Find items to purge -----
$cutoff = date('Y-m-d H:i:s', strtotime("-{$retentionDays} days"));
$items = $db->prepare("
    SELECT dq.*, f.full_path as current_db_path
    FROM deletion_queue dq
    LEFT JOIN files f ON f.id = dq.file_id
    WHERE dq.status = 'completed'
      AND dq.completed_at < ?
    ORDER BY dq.completed_at ASC
");
$items->execute([$cutoff]);
$items = $items->fetchAll();

if (empty($items)) {
    echo "No items older than $retentionDays days to purge.\n";
    exit(0);
}

echo "Found " . count($items) . " items to purge (completed before $cutoff).\n\n";

$deleteQueueStmt = $db->prepare("DELETE FROM deletion_queue WHERE id = ?");
$deleteFileStmt = $db->prepare("DELETE FROM files WHERE id = ?");

$stats = ['purged' => 0, 'failed' => 0, 'already_gone' => 0];
$freedBytes = 0;
$emptyDirs = [];

foreach ($items as $item) {
    $trashPath = $item['trash_path'];
    echo sprintf("  [%d] %s", $item['id'], basename($item['original_path']));

    if ($trashPath && file_exists($trashPath)) {
        if ($dryRun) {
            echo " — would delete\n";
            $stats['purged']++;
            $freedBytes += $item['size_bytes'];
            $emptyDirs[dirname($trashPath)] = true;
            continue;
        }

        if (@unlink($trashPath)) {
            echo " — deleted\n";
            $stats['purged']++;
            $freedBytes += $item['size_bytes'];
            $emptyDirs[dirname($trashPath)] = true;
        } else {
            $error = error_get_last()['message'] ?? 'Unknown error';
            echo " — FAIL: $error\n";
            $stats['failed']++;
            continue;
        }
    } else {
        echo " — already gone\n";
        $stats['already_gone']++;
    }

    // Remove database records
    if (!$dryRun) {
        $deleteQueueStmt->execute([$item['id']]);
        if ($item['file_id']) {
            $deleteFileStmt->execute([$item['file_id']]);
        }
    }
}

// ----- Clean up empty directories in trash -----
if (!$dryRun && !empty($emptyDirs)) {
    echo "\nCleaning up empty directories...\n";

    // Collect all configured trash roots
    $trashRoots = [];
    foreach (CONTENT_INVENTORY_SOURCES as $cfg) {
        $tr = $cfg['trash_root'] ?? '';
        if ($tr !== '') {
            $trashRoots[] = $tr;
        }
    }

    // Sort deepest-first so we remove children before parents
    $dirs = array_keys($emptyDirs);
    usort($dirs, fn($a, $b) => strlen($b) - strlen($a));

    foreach ($dirs as $dir) {
        // Only clean directories inside a configured trash root
        foreach ($trashRoots as $trashRoot) {
            if (stripos($dir, $trashRoot) === 0) {
                while ($dir !== $trashRoot && is_dir($dir) && count(scandir($dir)) === 2) {
                    @rmdir($dir);
                    echo "  Removed empty: $dir\n";
                    $dir = dirname($dir);
                }
                break;
            }
        }
    }
}

// ----- Summary -----
echo "\n=== Summary ===\n";
echo "  Purged:      {$stats['purged']}\n";
echo "  Already gone: {$stats['already_gone']}\n";
echo "  Failed:      {$stats['failed']}\n";
if ($freedBytes > 0) {
    if ($freedBytes >= 1073741824) {
        echo "  Space freed: " . number_format($freedBytes / 1073741824, 1) . " GB\n";
    } else {
        echo "  Space freed: " . number_format($freedBytes / 1048576, 1) . " MB\n";
    }
}
if ($dryRun) {
    echo "  (DRY RUN — no files were deleted)\n";
}
