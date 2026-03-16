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
$progress = $_POST['progress'] ?? '';

if (empty($changeid) || empty($progress)) {
    echo json_encode(['success' => false, 'message' => 'Missing required parameters']);
    exit;
}

try {
    // Get current progress for timeline tracking
    $stmt = $db->prepare("SELECT progress FROM courses_changes WHERE changeid = ?");
    $stmt->execute([$changeid]);
    $current = $stmt->fetch();

    if (!$current) {
        echo json_encode(['success' => false, 'message' => 'Change request not found']);
        exit;
    }

    $db->beginTransaction();

    // Update progress
    $updateStmt = $db->prepare("
        UPDATE courses_changes
        SET progress = ?, date_modified = ?
        WHERE changeid = ?
    ");
    $updateStmt->execute([$progress, time(), $changeid]);

    // Add timeline entry
    $timelineStmt = $db->prepare("
        INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by, changed_at)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    // Get the authenticated user
    $authenticatedUser = getAuthenticatedUser();
    $userData = getUserData($authenticatedUser);
    $changedBy = $userData ? $userData['Name'] : ($authenticatedUser ?: 'System');

    $timelineStmt->execute([
        $changeid,
        'progress',
        $current['progress'],
        $progress,
        $changedBy,
        time()
    ]);

    $db->commit();

    echo json_encode([
        'success' => true,
        'message' => 'Progress updated successfully',
        'new_progress' => $progress
    ]);
} catch (Exception $e) {
    $db->rollBack();
    error_log('Course change update-progress failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Unable to update progress right now.']);
}
