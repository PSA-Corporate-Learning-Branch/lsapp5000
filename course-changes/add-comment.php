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

$changeid = $_POST['changeid'] ?? '';
$comment = $_POST['comment'] ?? '';

if (empty($changeid) || empty($comment)) {
    echo json_encode(['success' => false, 'message' => 'Missing required parameters']);
    exit;
}

try {
    // Get the authenticated user
    $authenticatedUser = getAuthenticatedUser();
    $userData = getUserData($authenticatedUser);
    $changedBy = $userData ? $userData['Name'] : ($authenticatedUser ?: 'System');

    // Add comment to timeline
    $stmt = $db->prepare("
        INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by, changed_at)
        VALUES (?, ?, ?, ?, ?, ?)
    ");

    $stmt->execute([
        $changeid,
        'comment',
        null,
        sanitizeText($comment),
        $changedBy,
        time()
    ]);

    // Update the change request's modified date
    $updateStmt = $db->prepare("
        UPDATE courses_changes
        SET date_modified = ?
        WHERE changeid = ?
    ");
    $updateStmt->execute([time(), $changeid]);

    echo json_encode([
        'success' => true,
        'message' => 'Comment added successfully'
    ]);
} catch (Exception $e) {
    error_log('Course change add-comment failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Unable to save comment right now.']);
}
