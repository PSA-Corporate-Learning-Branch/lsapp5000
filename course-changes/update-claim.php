<?php

require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/email_service.php';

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
    $stmt = $db->prepare("SELECT assign_to_id FROM courses_changes WHERE changeid = ?");
    $stmt->execute([$changeid]);
    $current = $stmt->fetch();

    if (!$current) {
        echo json_encode(['success' => false, 'message' => 'Change request not found']);
        exit;
    }

    // Get the authenticated user. $actorId is the people.id FK — both the claim
    // target (assign_to_id) and the timeline actor; $currentUser is the name shown
    // in the timeline's new_value and the response. (#108)
    $authenticatedUser = getAuthenticatedUser();
    $userData = getUserData($authenticatedUser);
    $actorId = $userData['id'] ?? null;
    $currentUser = $userData ? $userData['name'] : ($authenticatedUser ?: 'System');

    $db->beginTransaction();

    // Claiming assigns the change to the current user (people.id FK).
    $updateStmt = $db->prepare("
        UPDATE courses_changes
        SET assign_to_id = ?, date_modified = ?
        WHERE changeid = ?
    ");
    $updateStmt->execute([$actorId, time(), $changeid]);

    // Add timeline entry (before = previous assignee's name, after = claimer).
    $timelineStmt = $db->prepare("
        INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by_id, changed_at)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $timelineStmt->execute([
        $changeid,
        'assign_to',
        personDisplayName($db, (int)($current['assign_to_id'] ?? 0) ?: null),
        $currentUser,
        $actorId,
        time()
    ]);

    $db->commit();

    // Send assignment notification
    $changeStmt = $db->prepare("SELECT cc.*, c.course_name FROM courses_changes cc LEFT JOIN courses c ON cc.courseid = c.course_id WHERE cc.changeid = ?");
    $changeStmt->execute([$changeid]);
    $changeData = $changeStmt->fetch();
    if ($changeData) {
        $assigneeEmail = $userData['email'] ?? '';
        triggerEmailEvent('course.change.assigned', [
            'changeid' => $changeid,
            'course_name' => $changeData['course_name'] ?? $changeData['courseid'],
            'category' => $changeData['category'],
            'scope' => $changeData['scope'],
            'view_url' => absoluteUrl(APP_BASE_PATH . '/course-changes/view.php?id=' . urlencode($changeid)),
        ], $assigneeEmail ? [$assigneeEmail] : []);
    }

    echo json_encode([
        'success' => true,
        'message' => 'Request claimed successfully',
        'assigned_to' => $currentUser
    ]);
} catch (Exception $e) {
    $db->rollBack();
    app_log('error', 'Course change update-claim failed', ['error' => $e->getMessage()]);
    echo json_encode(['success' => false, 'message' => 'Unable to update assignment right now.']);
}
