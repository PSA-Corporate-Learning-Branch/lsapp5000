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
    $changedBy = $userData ? $userData['name'] : ($authenticatedUser ?: 'System');

    $timelineStmt->execute([
        $changeid,
        'progress',
        $current['progress'],
        $progress,
        $changedBy,
        time()
    ]);

    $db->commit();

    // Close GitHub issue when request is closed
    if ($progress === 'Closed') {
        try {
            $ghStmt = $db->prepare("SELECT cc.github_issue_number, c.repository_url FROM courses_changes cc JOIN courses c ON cc.courseid = c.course_id WHERE cc.changeid = ?");
            $ghStmt->execute([$changeid]);
            $ghData = $ghStmt->fetch();

            if ($ghData && $ghData['github_issue_number'] && $ghData['repository_url']) {
                require_once __DIR__ . '/../includes/github_client.php';
                $repoParts = parseGitHubRepoUrl($ghData['repository_url']);
                if ($repoParts && getGitHubConfig()) {
                    closeGitHubIssue($repoParts['owner'], $repoParts['repo'], (int)$ghData['github_issue_number']);
                }
            }
        } catch (Exception $e) {
            app_log('error', 'GitHub issue close failed for $changeid', ['error' => $e->getMessage()]);
        }
    }

    // Send notifications
    $changeStmt = $db->prepare("SELECT cc.*, c.course_name FROM courses_changes cc LEFT JOIN courses c ON cc.courseid = c.course_id WHERE cc.changeid = ?");
    $changeStmt->execute([$changeid]);
    $changeData = $changeStmt->fetch();
    if ($changeData) {
        $emailContext = [
            'changeid' => $changeid,
            'course_name' => $changeData['course_name'] ?? $changeData['courseid'],
            'category' => $changeData['category'],
            'scope' => $changeData['scope'],
            'progress' => $progress,
            'view_url' => APP_BASE_PATH . '/course-changes/view.php?id=' . urlencode($changeid),
        ];

        // Gather stakeholder emails (creator + assignee)
        $stakeholders = [];
        if ($changeData['created_by']) {
            $creatorStmt = $db->prepare("SELECT email FROM _people WHERE name = ? OR idir = ?");
            $creatorStmt->execute([$changeData['created_by'], $changeData['created_by']]);
            $creatorEmail = $creatorStmt->fetchColumn();
            if ($creatorEmail) {
                $stakeholders[] = $creatorEmail;
            }
        }
        if ($changeData['assign_to']) {
            $assignStmt = $db->prepare("SELECT email FROM _people WHERE name = ? OR idir = ?");
            $assignStmt->execute([$changeData['assign_to'], $changeData['assign_to']]);
            $assignEmail = $assignStmt->fetchColumn();
            if ($assignEmail) {
                $stakeholders[] = $assignEmail;
            }
        }
        $stakeholders = array_unique($stakeholders);

        $eventTrigger = ($progress === 'Closed') ? 'course.change.closed' : 'course.change.progress';
        triggerEmailEvent($eventTrigger, $emailContext, $stakeholders);
    }

    echo json_encode([
        'success' => true,
        'message' => 'Progress updated successfully'
    ]);
} catch (Exception $e) {
    $db->rollBack();
    app_log('error', 'Course change update-progress failed', ['error' => $e->getMessage()]);
    echo json_encode(['success' => false, 'message' => 'Unable to update progress right now.']);
}
