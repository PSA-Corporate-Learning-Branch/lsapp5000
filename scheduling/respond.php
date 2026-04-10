<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduling_service.php';

requireAuth();

$base = APP_BASE_PATH;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: $base/scheduling/my-schedule.php");
    exit;
}

requireCSRFToken();

$assignmentId = (int)($_POST['assignment_id'] ?? 0);
$status = $_POST['status'] ?? '';
$note = $_POST['note'] ?? '';
$currentUser = getAuthenticatedUser();

$result = respondToAssignment($db, $assignmentId, $status, $note, $currentUser);
redirectWithFlash($base . '/scheduling/my-schedule.php', $result['message'], $result['type']);
