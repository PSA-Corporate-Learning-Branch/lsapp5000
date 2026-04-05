<?php

/**
 * Content Inventory Controller
 *
 * Handles all POST actions for the deletion queue pipeline:
 * flag_files, flag_folder, approve, reject, approve_batch, reject_batch.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';

requireAuth(true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . APP_BASE_PATH . '/content-inventory/');
    exit;
}

requireCSRFToken();

$liDb = getContentInventoryDb();
$action = $_POST['action'] ?? '';
$user = getAuthenticatedUser();
$base = APP_BASE_PATH;
$postSource = trim($_POST['source'] ?? '');
$sourceQs = $postSource !== '' ? '?source=' . urlencode($postSource) : '';
$returnUrl = $_POST['return_url'] ?? $base . '/content-inventory/queue.php' . $sourceQs;

// Validate return URL is internal
if (!str_starts_with($returnUrl, $base)) {
    $returnUrl = $base . '/content-inventory/queue.php';
}

function generateBatchId(): string
{
    return 'DEL' . date('Ymd') . '_' . strtoupper(substr(uniqid(), -6));
}

function setFlashMessage(string $type, string $message): void
{
    $_SESSION['li_flash_type'] = $type;
    $_SESSION['li_flash_message'] = $message;
}

switch ($action) {
    case 'flag_files':
        $fileIds = $_POST['file_ids'] ?? [];
        $reason = sanitizeText(trim($_POST['reason'] ?? ''));

        if (empty($fileIds)) {
            setFlashMessage('warning', 'No files selected.');
            break;
        }
        if ($reason === '') {
            setFlashMessage('warning', 'A reason is required when flagging files for deletion.');
            break;
        }

        $fileIds = array_map('intval', $fileIds);
        $batchId = generateBatchId();

        $insertStmt = $liDb->prepare("
            INSERT INTO deletion_queue (file_id, original_path, size_bytes, reason, flagged_by, batch_id, source)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $updateStmt = $liDb->prepare("UPDATE files SET queue_status = 'pending' WHERE id = ?");
        $selectStmt = $liDb->prepare("SELECT id, full_path, size_bytes, source FROM files WHERE id = ? AND queue_status IS NULL");

        $liDb->beginTransaction();
        $flagged = 0;
        foreach ($fileIds as $fileId) {
            $selectStmt->execute([$fileId]);
            $file = $selectStmt->fetch();
            if (!$file) {
                continue; // already queued or doesn't exist
            }
            $insertStmt->execute([$file['id'], $file['full_path'], $file['size_bytes'], $reason, $user, $batchId, $file['source'] ?? 'learning']);
            $updateStmt->execute([$file['id']]);
            $flagged++;
        }
        $liDb->commit();

        setFlashMessage('success', "Flagged $flagged file" . ($flagged !== 1 ? 's' : '') . " for deletion (batch $batchId).");
        break;

    case 'flag_folder':
        $folderPaths = $_POST['folder_paths'] ?? [];
        $reason = sanitizeText(trim($_POST['reason'] ?? ''));

        if (empty($folderPaths)) {
            setFlashMessage('warning', 'No folders selected.');
            break;
        }
        if ($reason === '') {
            setFlashMessage('warning', 'A reason is required when flagging folders for deletion.');
            break;
        }

        $batchId = generateBatchId();
        $flagSource = trim($_POST['source'] ?? '');

        $insertStmt = $liDb->prepare("
            INSERT INTO deletion_queue (file_id, original_path, size_bytes, reason, flagged_by, batch_id, source)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $updateStmt = $liDb->prepare("UPDATE files SET queue_status = 'pending' WHERE id = ?");

        $liDb->beginTransaction();
        $flagged = 0;
        foreach ($folderPaths as $folderPath) {
            $folderPath = trim($folderPath);
            // Find all files in this folder (by root_folder match), scoped by source if provided
            $folderCondition = 'root_folder = ? AND queue_status IS NULL';
            $folderParams = [$folderPath];
            if ($flagSource !== '') {
                $folderCondition .= ' AND source = ?';
                $folderParams[] = $flagSource;
            }
            $filesStmt = $liDb->prepare("
                SELECT id, full_path, size_bytes, source FROM files
                WHERE $folderCondition
            ");
            $filesStmt->execute($folderParams);

            while ($file = $filesStmt->fetch()) {
                $insertStmt->execute([$file['id'], $file['full_path'], $file['size_bytes'], $reason, $user, $batchId, $file['source'] ?? 'learning']);
                $updateStmt->execute([$file['id']]);
                $flagged++;
            }
        }
        $liDb->commit();

        setFlashMessage('success', "Flagged $flagged file" . ($flagged !== 1 ? 's' : '') . " across " . count($folderPaths) . " folder" . (count($folderPaths) !== 1 ? 's' : '') . " for deletion.");
        break;

    case 'flag_all_matching':
        // Flag all files matching current filter params (for bulk operations)
        $reason = sanitizeText(trim($_POST['reason'] ?? ''));
        if ($reason === '') {
            setFlashMessage('warning', 'A reason is required.');
            break;
        }

        $conditions = ['queue_status IS NULL'];
        $params = [];

        if (!empty($_POST['filter_extension'])) {
            $conditions[] = 'extension = :ext';
            $params[':ext'] = $_POST['filter_extension'];
        }
        if (!empty($_POST['filter_folder'])) {
            $conditions[] = 'root_folder = :folder';
            $params[':folder'] = $_POST['filter_folder'];
        }
        if (!empty($_POST['filter_type'])) {
            if ($_POST['filter_type'] === 'junk') {
                $conditions[] = 'is_junk = 1';
            } elseif ($_POST['filter_type'] === 'dead_tech') {
                $conditions[] = 'is_dead_tech = 1';
            }
        }
        if (!empty($_POST['source'])) {
            $conditions[] = 'source = :source';
            $params[':source'] = $_POST['source'];
        }

        $where = 'WHERE ' . implode(' AND ', $conditions);
        $countStmt = $liDb->prepare("SELECT COUNT(*) FROM files $where");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        if ($total === 0) {
            setFlashMessage('warning', 'No matching files found to flag.');
            break;
        }
        if ($total > 50000) {
            setFlashMessage('warning', "Too many files ($total) to flag in one operation. Use more specific filters.");
            break;
        }

        $batchId = generateBatchId();
        $filesStmt = $liDb->prepare("SELECT id, full_path, size_bytes, source FROM files $where");
        $filesStmt->execute($params);

        $insertStmt = $liDb->prepare("
            INSERT INTO deletion_queue (file_id, original_path, size_bytes, reason, flagged_by, batch_id, source)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $updateStmt = $liDb->prepare("UPDATE files SET queue_status = 'pending' WHERE id = ?");

        $liDb->beginTransaction();
        $flagged = 0;
        while ($file = $filesStmt->fetch()) {
            $insertStmt->execute([$file['id'], $file['full_path'], $file['size_bytes'], $reason, $user, $batchId, $file['source'] ?? 'learning']);
            $updateStmt->execute([$file['id']]);
            $flagged++;

            if ($flagged % 1000 === 0) {
                $liDb->commit();
                $liDb->beginTransaction();
            }
        }
        $liDb->commit();

        setFlashMessage('success', "Flagged $flagged file" . ($flagged !== 1 ? 's' : '') . " for deletion (batch $batchId).");
        break;

    case 'approve':
        $queueIds = array_map('intval', $_POST['queue_ids'] ?? []);
        if (empty($queueIds)) {
            setFlashMessage('warning', 'No items selected.');
            break;
        }

        $placeholders = implode(',', array_fill(0, count($queueIds), '?'));
        $liDb->beginTransaction();

        $liDb->prepare(" // nosemgrep
            UPDATE deletion_queue SET status = 'approved', reviewed_by = ?, reviewed_at = datetime('now', 'localtime')
            WHERE id IN ($placeholders) AND status = 'pending'
        ")->execute(array_merge([$user], $queueIds));

        $liDb->prepare(" // nosemgrep
            UPDATE files SET queue_status = 'approved'
            WHERE id IN (SELECT file_id FROM deletion_queue WHERE id IN ($placeholders))
        ")->execute($queueIds);

        $liDb->commit();

        $count = count($queueIds);
        setFlashMessage('success', "Approved $count item" . ($count !== 1 ? 's' : '') . " for deletion.");
        $returnUrl = $base . '/content-inventory/queue.php' . $sourceQs;
        break;

    case 'reject':
        $queueIds = array_map('intval', $_POST['queue_ids'] ?? []);
        if (empty($queueIds)) {
            setFlashMessage('warning', 'No items selected.');
            break;
        }

        $placeholders = implode(',', array_fill(0, count($queueIds), '?'));
        $liDb->beginTransaction();

        $liDb->prepare(" // nosemgrep
            UPDATE deletion_queue SET status = 'rejected', reviewed_by = ?, reviewed_at = datetime('now', 'localtime')
            WHERE id IN ($placeholders) AND status = 'pending'
        ")->execute(array_merge([$user], $queueIds));

        $liDb->prepare(" // nosemgrep
            UPDATE files SET queue_status = NULL
            WHERE id IN (SELECT file_id FROM deletion_queue WHERE id IN ($placeholders) AND status = 'rejected')
        ")->execute($queueIds);

        $liDb->commit();

        $count = count($queueIds);
        setFlashMessage('info', "Rejected $count item" . ($count !== 1 ? 's' : '') . ".");
        $returnUrl = $base . '/content-inventory/queue.php' . $sourceQs;
        break;

    case 'approve_batch':
        $batchId = trim($_POST['batch_id'] ?? '');
        if ($batchId === '') {
            setFlashMessage('warning', 'No batch specified.');
            break;
        }

        $liDb->beginTransaction();

        $stmt = $liDb->prepare("
            UPDATE deletion_queue SET status = 'approved', reviewed_by = ?, reviewed_at = datetime('now', 'localtime')
            WHERE batch_id = ? AND status = 'pending'
        ");
        $stmt->execute([$user, $batchId]);
        $count = $stmt->rowCount();

        $liDb->prepare("
            UPDATE files SET queue_status = 'approved'
            WHERE id IN (SELECT file_id FROM deletion_queue WHERE batch_id = ? AND status = 'approved')
        ")->execute([$batchId]);

        $liDb->commit();

        setFlashMessage('success', "Approved batch $batchId ($count file" . ($count !== 1 ? 's' : '') . ").");
        $returnUrl = $base . '/content-inventory/queue.php' . $sourceQs;
        break;

    case 'reject_batch':
        $batchId = trim($_POST['batch_id'] ?? '');
        if ($batchId === '') {
            setFlashMessage('warning', 'No batch specified.');
            break;
        }

        $liDb->beginTransaction();

        $stmt = $liDb->prepare("
            UPDATE deletion_queue SET status = 'rejected', reviewed_by = ?, reviewed_at = datetime('now', 'localtime')
            WHERE batch_id = ? AND status = 'pending'
        ");
        $stmt->execute([$user, $batchId]);
        $count = $stmt->rowCount();

        $liDb->prepare("
            UPDATE files SET queue_status = NULL
            WHERE id IN (SELECT file_id FROM deletion_queue WHERE batch_id = ? AND status = 'rejected')
        ")->execute([$batchId]);

        $liDb->commit();

        setFlashMessage('info', "Rejected batch $batchId ($count file" . ($count !== 1 ? 's' : '') . ").");
        $returnUrl = $base . '/content-inventory/queue.php' . $sourceQs;
        break;

    default:
        setFlashMessage('warning', 'Unknown action.');
        break;
}

header('Location: ' . $returnUrl);
exit;
