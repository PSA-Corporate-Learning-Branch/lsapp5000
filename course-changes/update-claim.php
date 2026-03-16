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

if (empty($changeid)) {
    echo json_encode(['success' => false, 'message' => 'Missing changeid parameter']);
    exit;
}

try {
    // Get current assignment for timeline tracking
    $stmt = $db->prepare("SELECT assign_to FROM courses_changes WHERE changeid = ?");
    $stmt->execute([$changeid]);
    $current = $stmt->fetch();

    if (!$current) {
        echo json_encode(['success' => false, 'message' => 'Change request not found']);
        exit;
    }

    // Get the authenticated user
    $authenticatedUser = getAuthenticatedUser();
    $userData = getUserData($authenticatedUser);
    $currentUser = $userData ? $userData['Name'] : ($authenticatedUser ?: 'System');

    $db->beginTransaction();

    // Update assignment
    $updateStmt = $db->prepare("
        UPDATE courses_changes
        SET assign_to = ?, date_modified = ?
        WHERE changeid = ?
    ");
    $updateStmt->execute([$currentUser, time(), $changeid]);

    // Add timeline entry
    $timelineStmt = $db->prepare("
        INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by, changed_at)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $timelineStmt->execute([
        $changeid,
        'assign_to',
        $current['assign_to'],
        $currentUser,
        $currentUser,
        time()
    ]);

    $db->commit();

    echo json_encode([
        'success' => true,
        'message' => 'Request claimed successfully',
        'assigned_to' => $currentUser
    ]);
} catch (Exception $e) {
    $db->rollBack();
    error_log('Course change update-claim failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Unable to update assignment right now.']);
}
