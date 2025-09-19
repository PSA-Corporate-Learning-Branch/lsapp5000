<?php
require_once __DIR__ . '/../db_connection.php';
require_once __DIR__ . '/../auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$changeid = $_POST['changeid'] ?? '';
$comment = $_POST['comment'] ?? '';

if (empty($changeid) || empty($comment)) {
    $_SESSION['error'] = 'Missing required fields.';
    header('Location: view.php?id=' . urlencode($changeid));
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
        trim($comment),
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

    $_SESSION['success'] = 'Comment added successfully.';

} catch (Exception $e) {
    $_SESSION['error'] = 'Error adding comment: ' . $e->getMessage();
}

header('Location: view.php?id=' . urlencode($changeid));
exit;
?>