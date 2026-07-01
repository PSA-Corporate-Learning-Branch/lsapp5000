<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/scheduling_service.php';
require_once __DIR__ . '/../includes/scheduling_gate.php';

requireAuth();
requireSchedulingEnabled();

$base = APP_BASE_PATH;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: $base/scheduling/my-schedule.php");
    exit;
}

requireCSRFToken();

$currentUser = getAuthenticatedUser();
$status = $_POST['status'] ?? '';
$note = $_POST['note'] ?? '';

// Series-level response
$seriesId = $_POST['series_id'] ?? '';
if ($seriesId) {
    $result = respondToSeriesAssignments($db, $seriesId, $status, $currentUser);
    redirectWithFlash($base . '/scheduling/my-schedule.php', $result['message'], $result['type']);
}

// Single assignment response
$assignmentId = (int)($_POST['assignment_id'] ?? 0);
$result = respondToAssignment($db, $assignmentId, $status, $note, $currentUser);
redirectWithFlash($base . '/scheduling/my-schedule.php', $result['message'], $result['type']);
