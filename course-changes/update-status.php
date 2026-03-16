<?php

require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';

requireAuth();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

// Verify CSRF token
if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    echo json_encode(['success' => false, 'message' => 'Invalid security token']);
    exit;
}

$requestId = $_POST['id'] ?? '';
$status = $_POST['status'] ?? '';

if (empty($requestId) || empty($status)) {
    echo json_encode(['success' => false, 'message' => 'Missing required parameters']);
    exit;
}

try {
    // Prepare update query
    $updateFields = ['Status = ?'];
    $updateValues = [$status];

    // Add completion tracking if status is Completed or Closed
    if (in_array($status, ['Completed', 'Closed'])) {
        $updateFields[] = 'CompletedDate = ?';
        $updateFields[] = 'CompletedBy = ?';
        $updateValues[] = date('Y-m-d H:i:s');
        $updateValues[] = 'System'; // Could be enhanced to track actual user
    }

    $updateValues[] = $requestId;

    $stmt = $db->prepare("
        UPDATE classes_changes
        SET " . implode(', ', $updateFields) . "
        WHERE creqID = ?
    ");

    $result = $stmt->execute($updateValues);

    if ($result && $stmt->rowCount() > 0) {
        echo json_encode([
            'success' => true,
            'message' => 'Status updated successfully',
            'new_status' => $status
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'No changes made or request not found']);
    }
} catch (Exception $e) {
    error_log('Class change status update failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Unable to update status right now.']);
}
