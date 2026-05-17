<?php

/**
 * Secure log file viewer
 * Serves log files from the storage directory
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/config.php';

// Require super user authentication
requireAuth(true);

$filename = $_GET['file'] ?? '';

// Validate filename - allow sync_log_*.txt or enrolment_sync_*.txt
if (!preg_match('/^(sync_log|enrolment_sync)_\d{4}-\d{2}-\d{2}_\d{6}\.txt$/', $filename)) {
    http_response_code(400);
    die('Invalid log file name');
}

$filepath = SYNC_LOGS_DIR . $filename;

// Verify the file exists and is within the allowed directory (prevent path traversal)
$realPath = realpath($filepath);
$realLogsDir = realpath(SYNC_LOGS_DIR);

if ($realPath === false || $realLogsDir === false) {
    http_response_code(404);
    die('Log file not found');
}

if (strpos($realPath, $realLogsDir) !== 0) {
    http_response_code(403);
    die('Access denied');
}

// Serve the file as plain text
header('Content-Type: text/plain; charset=utf-8');
header('Content-Disposition: inline; filename="' . $filename . '"');
header('Content-Length: ' . filesize($realPath));

readfile($realPath);
