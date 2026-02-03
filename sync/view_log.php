<?php
/**
 * Secure log file viewer
 * Serves log files from the storage directory
 */

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../config.php';

// Require super user authentication
requireAuth(true);

$filename = $_GET['file'] ?? '';

// Validate filename - only allow sync_log_*.txt pattern
if (!preg_match('/^sync_log_\d{4}-\d{2}-\d{2}_\d{6}\.txt$/', $filename)) {
    http_response_code(400);
    die('Invalid log file name');
}

$filepath = SYNC_LOGS_DIR . $filename;

if (!file_exists($filepath)) {
    http_response_code(404);
    die('Log file not found');
}

// Serve the file as plain text
header('Content-Type: text/plain; charset=utf-8');
header('Content-Disposition: inline; filename="' . $filename . '"');
header('Content-Length: ' . filesize($filepath));

readfile($filepath);
