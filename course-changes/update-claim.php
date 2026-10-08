<?php

require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/email_service.php';

requireAuth();

$changeid = (string)($_POST['changeid'] ?? '');

// Claiming is a plain form POST so it works without JavaScript (#456): every
// exit below is a redirect back to the request with a flash, never a bare
// response body the browser would render on its own.
$backToRequest = APP_BASE_PATH . '/course-changes/view.php?id=' . urlencode($changeid);
$backToIndex = APP_BASE_PATH . '/course-changes/index.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirectWithFlash($changeid ? $backToRequest : $backToIndex, 'Invalid request method.', 'danger');
}

// Verify CSRF token
if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    redirectWithFlash($changeid ? $backToRequest : $backToIndex, 'Invalid security token.', 'danger');
}

if ($changeid === '') {
    redirectWithFlash($backToIndex, 'Missing change request.', 'danger');
}

try {
    // Get current assignment for timeline tracking
    $stmt = $db->prepare("SELECT assign_to_id FROM courses_changes WHERE changeid = ?");
    $stmt->execute([$changeid]);
    $current = $stmt->fetch();

    if (!$current) {
        redirectWithFlash($backToIndex, 'Change request not found.', 'danger');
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
        SET assign_to_id = ?, date_modified = ?, modified_by_id = ?
        WHERE changeid = ?
    ");
    $updateStmt->execute([$actorId, time(), $actorId, $changeid]);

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
    if ($changeData && (int)($current['assign_to_id'] ?? 0) !== (int)$actorId) {
        $assigneeEmail = $userData['email'] ?? '';
        triggerEmailEvent('course.change.assigned', [
            'changeid' => $changeid,
            'course_name' => $changeData['course_name'] ?? $changeData['courseid'],
            'category' => $changeData['category'],
            'scope' => $changeData['scope'],
            'assignee_name' => $currentUser,
            'assignee_email' => $assigneeEmail,
            'previous_assignee_name' => personDisplayName($db, (int)($current['assign_to_id'] ?? 0) ?: null) ?: 'Unassigned',
            'view_url' => absoluteUrl(APP_BASE_PATH . '/course-changes/view.php?id=' . urlencode($changeid)),
        ], $assigneeEmail ? [$assigneeEmail] : []);
    }

    redirectWithFlash($backToRequest, 'Request claimed successfully.', 'success');
} catch (Exception $e) {
    $db->rollBack();
    app_log('error', 'Course change update-claim failed', ['error' => $e->getMessage()]);
    redirectWithFlash($backToRequest, 'Unable to update assignment right now.', 'danger');
}
