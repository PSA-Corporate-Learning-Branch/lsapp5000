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

    // Send comment notification
    $changeStmt = $db->prepare("SELECT cc.*, c.CourseName FROM courses_changes cc LEFT JOIN courses c ON cc.courseid = c.CourseID WHERE cc.changeid = ?");
    $changeStmt->execute([$changeid]);
    $changeData = $changeStmt->fetch();
    if ($changeData) {
        $stakeholders = [];
        foreach (['created_by', 'assign_to'] as $field) {
            if ($changeData[$field]) {
                $emailStmt = $db->prepare("SELECT Email FROM people WHERE Name = ? OR IDIR = ?");
                $emailStmt->execute([$changeData[$field], $changeData[$field]]);
                $email = $emailStmt->fetchColumn();
                if ($email) {
                    $stakeholders[] = $email;
                }
            }
        }
        // Don't notify the commenter about their own comment
        $myEmail = $userData['Email'] ?? '';
        $stakeholders = array_unique(array_filter($stakeholders, fn ($e) => $e !== $myEmail));

        if ($stakeholders) {
            triggerEmailEvent('course.change.comment', [
                'changeid' => $changeid,
                'course_name' => $changeData['CourseName'] ?? $changeData['courseid'],
                'category' => $changeData['category'],
                'commenter_name' => $changedBy,
                'comment_preview' => mb_substr(strip_tags($comment), 0, 200),
                'view_url' => APP_BASE_PATH . '/course-changes/view.php?id=' . urlencode($changeid),
            ], $stakeholders);
        }
    }

    echo json_encode([
        'success' => true,
        'message' => 'Comment added successfully'
    ]);
} catch (Exception $e) {
    error_log('Course change add-comment failed: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Unable to save comment right now.']);
}
