<?php

/**
 * Content Inventory Controller
 *
 * Handles all POST actions for the deletion queue pipeline:
 * flag_files, flag_folder, approve, reject, approve_batch, reject_batch.
 * Also handles assigning a folder to a course: assign_course, unassign_course.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';

requireAuth(false);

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

// Deletion approval actions are super-only; flagging is open to any authenticated user.
$approvalActions = ['approve', 'reject', 'approve_batch', 'reject_batch'];
if (in_array($action, $approvalActions, true) && !isSuperUser()) {
    setFlash('Only super users can approve or reject deletion requests.', 'warning');
    header('Location: ' . $returnUrl);
    exit;
}

function generateBatchId(): string
{
    return 'DEL' . date('Ymd') . '_' . strtoupper(substr(uniqid(), -6));
}

switch ($action) {
    case 'flag_files':
        $fileIds = $_POST['file_ids'] ?? [];
        $reason = sanitizeText(trim($_POST['reason'] ?? ''));

        if (empty($fileIds)) {
            setFlash('No files selected.', 'warning');
            break;
        }
        if ($reason === '') {
            setFlash('A reason is required when flagging files for deletion.', 'warning');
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

        setFlash("Flagged $flagged file" . ($flagged !== 1 ? 's' : '') . " for deletion (batch $batchId).", 'success');
        break;

    case 'flag_folder':
        // Flags every file in a folder subtree (the folder itself + all descendants),
        // identified by flag_dir (full directory path) and scoped by flag_root for index speed.
        $flagRoot = trim($_POST['flag_root'] ?? '');
        $flagDir = trim($_POST['flag_dir'] ?? '');
        $flagLabel = trim($_POST['flag_label'] ?? '');
        if ($flagLabel === '') {
            $flagLabel = $flagDir;
        }
        $reason = sanitizeText(trim($_POST['reason'] ?? ''));
        $flagSource = trim($_POST['source'] ?? '');

        if ($flagRoot === '' || $flagDir === '') {
            setFlash('No folder specified.', 'warning');
            break;
        }
        if ($reason === '') {
            setFlash('A reason is required when flagging folders for deletion.', 'warning');
            break;
        }

        $sep = str_contains($flagDir, '\\') ? '\\' : '/';
        $dirWithSep = $flagDir . $sep;
        $plen = strlen($dirWithSep);

        // substr-prefix equality (not LIKE) so '_' in folder names isn't a wildcard.
        $cond = 'root_folder = :root AND (directory = :dir OR substr(directory, 1, :plen) = :dirws) AND queue_status IS NULL';
        if ($flagSource !== '') {
            $cond .= ' AND source = :source';
        }
        $filesStmt = $liDb->prepare("SELECT id, full_path, size_bytes, source FROM files WHERE $cond");
        $filesStmt->bindValue(':root', $flagRoot);
        $filesStmt->bindValue(':dir', $flagDir);
        $filesStmt->bindValue(':plen', $plen, PDO::PARAM_INT);
        $filesStmt->bindValue(':dirws', $dirWithSep);
        if ($flagSource !== '') {
            $filesStmt->bindValue(':source', $flagSource);
        }
        $filesStmt->execute();
        $folderFiles = $filesStmt->fetchAll();

        $batchId = generateBatchId();
        $insertStmt = $liDb->prepare("
            INSERT INTO deletion_queue (file_id, original_path, size_bytes, reason, flagged_by, batch_id, source)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $updateStmt = $liDb->prepare("UPDATE files SET queue_status = 'pending' WHERE id = ?");

        $liDb->beginTransaction();
        $flagged = 0;
        foreach ($folderFiles as $file) {
            $insertStmt->execute([$file['id'], $file['full_path'], $file['size_bytes'], $reason, $user, $batchId, $file['source'] ?? 'learning']);
            $updateStmt->execute([$file['id']]);
            $flagged++;
        }
        $liDb->commit();

        setFlash("Flagged $flagged file" . ($flagged !== 1 ? 's' : '') . " in " . $flagLabel . " for deletion (batch $batchId).", 'success');
        break;

    case 'flag_all_matching':
        // Flag all files matching current filter params (for bulk operations)
        $reason = sanitizeText(trim($_POST['reason'] ?? ''));
        if ($reason === '') {
            setFlash('A reason is required.', 'warning');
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
            setFlash('No matching files found to flag.', 'warning');
            break;
        }
        if ($total > 50000) {
            setFlash("Too many files ($total) to flag in one operation. Use more specific filters.", 'warning');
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

        setFlash("Flagged $flagged file" . ($flagged !== 1 ? 's' : '') . " for deletion (batch $batchId).", 'success');
        break;

    case 'approve':
        $queueIds = array_map('intval', $_POST['queue_ids'] ?? []);
        if (empty($queueIds)) {
            setFlash('No items selected.', 'warning');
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
        setFlash("Approved $count item" . ($count !== 1 ? 's' : '') . " for deletion.", 'success');
        $returnUrl = $base . '/content-inventory/queue.php' . $sourceQs;
        break;

    case 'reject':
        $queueIds = array_map('intval', $_POST['queue_ids'] ?? []);
        if (empty($queueIds)) {
            setFlash('No items selected.', 'warning');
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
        setFlash("Rejected $count item" . ($count !== 1 ? 's' : '') . ".", 'info');
        $returnUrl = $base . '/content-inventory/queue.php' . $sourceQs;
        break;

    case 'approve_batch':
        $batchId = trim($_POST['batch_id'] ?? '');
        if ($batchId === '') {
            setFlash('No batch specified.', 'warning');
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

        setFlash("Approved batch $batchId ($count file" . ($count !== 1 ? 's' : '') . ").", 'success');
        $returnUrl = $base . '/content-inventory/queue.php' . $sourceQs;
        break;

    case 'reject_batch':
        $batchId = trim($_POST['batch_id'] ?? '');
        if ($batchId === '') {
            setFlash('No batch specified.', 'warning');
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

        setFlash("Rejected batch $batchId ($count file" . ($count !== 1 ? 's' : '') . ").", 'info');
        $returnUrl = $base . '/content-inventory/queue.php' . $sourceQs;
        break;

    case 'assign_course':
        if (!isAdmin()) {
            setFlash('Only admins can assign content folders to courses.', 'warning');
            break;
        }
        require_once __DIR__ . '/../includes/course_service.php';
        $assignResult = assignLegacyContentFolder($db, trim($_POST['course_id'] ?? ''), trim($_POST['path'] ?? ''), trim($_POST['source'] ?? ''), $user);
        setFlash($assignResult['message'], $assignResult['type']);
        break;

    case 'unassign_course':
        if (!isAdmin()) {
            setFlash('Only admins can assign content folders to courses.', 'warning');
            break;
        }
        require_once __DIR__ . '/../includes/course_service.php';
        $unassignResult = unassignLegacyContentFolder($db, trim($_POST['course_id'] ?? ''), $user);
        setFlash($unassignResult['message'], $unassignResult['type']);
        break;

    default:
        setFlash('Unknown action.', 'warning');
        break;
}

header('Location: ' . $returnUrl);
exit;
