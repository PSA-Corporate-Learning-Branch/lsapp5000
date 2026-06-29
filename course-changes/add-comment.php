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
    // Get the authenticated user. $actorId is the people.id FK persisted to the
    // timeline; $changedBy is the display name used only in the email below.
    $authenticatedUser = getAuthenticatedUser();
    $userData = getUserData($authenticatedUser);
    $actorId = $userData['id'] ?? null;
    $changedBy = $userData ? $userData['name'] : ($authenticatedUser ?: 'System');

    // Add comment to timeline
    $stmt = $db->prepare("
        INSERT INTO courses_changes_timeline (changeid, field, previous_value, new_value, changed_by_id, changed_at)
        VALUES (?, ?, ?, ?, ?, ?)
    ");

    $stmt->execute([
        $changeid,
        'comment',
        null,
        sanitizeText($comment),
        $actorId,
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
    $changeStmt = $db->prepare("SELECT cc.*, c.course_name FROM courses_changes cc LEFT JOIN courses c ON cc.courseid = c.course_id WHERE cc.changeid = ?");
    $changeStmt->execute([$changeid]);
    $changeData = $changeStmt->fetch();
    if ($changeData) {
        $stakeholders = [];
        // Creator is a people.id FK; assign_to is still free text (idir or name).
        if (!empty($changeData['created_by_id'])) {
            $emailStmt = $db->prepare("SELECT email FROM people WHERE id = ?");
            $emailStmt->execute([$changeData['created_by_id']]);
            $email = $emailStmt->fetchColumn();
            if ($email) {
                $stakeholders[] = $email;
            }
        }
        if (!empty($changeData['assign_to'])) {
            $emailStmt = $db->prepare("SELECT email FROM people WHERE idir = ? COLLATE NOCASE OR name = ? COLLATE NOCASE");
            $emailStmt->execute([$changeData['assign_to'], $changeData['assign_to']]);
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

        if ($stakeholders) {
            triggerEmailEvent('course.change.comment', [
                'changeid' => $changeid,
                'course_name' => $changeData['course_name'] ?? $changeData['courseid'],
                'category' => $changeData['category'],
                'commenter_name' => $changedBy,
                'comment_preview' => mb_substr(strip_tags($comment), 0, 200),
                'view_url' => APP_BASE_PATH . '/course-changes/view.php?id=' . urlencode($changeid),
            ], $stakeholders);
        }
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
