<?php

require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/email_service.php';
require_once __DIR__ . '/../includes/course_change_comment_service.php';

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
    // Get the authenticated user. $actorId is the people.id FK persisted to the
    // timeline; $changedBy is the display name used only in the email below.
    $authenticatedUser = getAuthenticatedUser();
    $userData = getUserData($authenticatedUser);
    $actorId = $userData['id'] ?? null;
    $changedBy = $userData ? $userData['name'] : ($authenticatedUser ?: 'System');

    // Store the comment in its own table — the single source of truth. Activity
    // feeds interleave it with timeline events at read time. Also bumps the
    // request's date_modified. (#106)
    $savedComment = addChangeComment($db, $changeid, $comment, $actorId);

    // Send comment notification
    $changeStmt = $db->prepare("SELECT cc.*, c.course_name FROM courses_changes cc LEFT JOIN courses c ON cc.courseid = c.course_id WHERE cc.changeid = ?");
    $changeStmt->execute([$changeid]);
    $changeData = $changeStmt->fetch();
    if ($changeData) {
        $stakeholders = [];
        // Creator and assignee are both people.id FKs. (#108)
        if (!empty($changeData['created_by_id'])) {
            $emailStmt = $db->prepare("SELECT email FROM people WHERE id = ?");
            $emailStmt->execute([$changeData['created_by_id']]);
            $email = $emailStmt->fetchColumn();
            if ($email) {
                $stakeholders[] = $email;
            }
        }
        if (!empty($changeData['assign_to_id'])) {
            $emailStmt = $db->prepare("SELECT email FROM people WHERE id = ?");
            $emailStmt->execute([$changeData['assign_to_id']]);
            $email = $emailStmt->fetchColumn();
            if ($email) {
                $stakeholders[] = $email;
            }
        }
        // Include current course team members (steward, dev, etc.)
        $teamStmt = $db->prepare("
            SELECT p.email, cp.role FROM courses_people cp
            JOIN people p ON p.id = cp.person_id
            WHERE cp.course_id = ? AND cp.ended_at IS NULL
              AND p.email IS NOT NULL AND p.email != '' AND p.status = 'Active'
            ORDER BY cp.role, cp.date DESC
        ");
        $teamStmt->execute([$changeData['courseid']]);
        $seenRoles = [];
        foreach ($teamStmt->fetchAll() as $row) {
            if (!isset($seenRoles[$row['role']])) {
                $seenRoles[$row['role']] = true;
                $stakeholders[] = $row['email'];
            }
        }
        // Don't notify the commenter about their own comment
        $myEmail = $userData['email'] ?? '';
        $stakeholders = array_unique(array_filter($stakeholders, fn ($e) => $e !== $myEmail));

        // Even with no new recipients, enrich an existing summary with the author's own comment.
        triggerEmailEvent('course.change.comment', [
            'changeid' => $changeid,
            'course_name' => $changeData['course_name'] ?? $changeData['courseid'],
            'category' => $changeData['category'],
            'commenter_name' => $changedBy,
            'comment_id' => $savedComment['id'],
            'comment_preview' => mb_substr(strip_tags($comment), 0, 200),
            'view_url' => absoluteUrl(APP_BASE_PATH . '/course-changes/view.php?id=' . urlencode($changeid)),
        ], $stakeholders);
    }

    // Redirect back to view page (or return JSON for AJAX)
    if (!empty($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) {
        echo json_encode(['success' => true, 'message' => 'Comment added successfully']);
    } else {
        header('Location: view.php?id=' . urlencode($changeid));
    }
} catch (Exception $e) {
    app_log('error', 'Course change add-comment failed', ['error' => $e->getMessage()]);
    if (!empty($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) {
        echo json_encode(['success' => false, 'message' => 'Unable to save comment right now.']);
    } else {
        $_SESSION['error'] = 'Unable to save comment right now.';
        header('Location: view.php?id=' . urlencode($changeid));
    }
}
