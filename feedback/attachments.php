<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/page_feedback_service.php';
require_once __DIR__ . '/../includes/page_feedback_attachment_service.php';

requireAuth();
if (!canViewPageFeedback()) {
    showAccessDenied('Access Denied', 'You do not have permission to view page feedback attachments.');
    exit;
}

$attachmentId = (int)($_GET['id'] ?? 0);
if ($attachmentId <= 0) {
    http_response_code(404);
    exit('Attachment not found.');
}

$attachment = getPageFeedbackAttachment($db, $attachmentId);
if ($attachment === null) {
    http_response_code(404);
    exit('Attachment not found.');
}

// Re-check thread access (today thread access mirrors view permission;
// kept explicit so tightening visibility later doesn't open a hole here).
$thread = getPageFeedbackThread($db, (int)$attachment['thread_id']);
if ($thread === null) {
    http_response_code(404);
    exit('Attachment not found.');
}

$storageRoot = realpath(rtrim(STORAGE_DIR, DIRECTORY_SEPARATOR));
$absolutePath = $storageRoot === false
    ? false
    : realpath($storageRoot . DIRECTORY_SEPARATOR . $attachment['storage_path']);
// Defense-in-depth: storage_path is built from sanitized inputs at upload
// time, but if that ever regresses, refuse anything that resolves outside
// STORAGE_DIR rather than blindly streaming the file.
if ($absolutePath === false
    || $storageRoot === false
    || strncmp($absolutePath, $storageRoot . DIRECTORY_SEPARATOR, strlen($storageRoot) + 1) !== 0
    || !is_file($absolutePath)) {
    http_response_code(410);
    exit('Attachment file is missing on disk.');
}

$disposition = isset($_GET['download']) && $_GET['download'] === '1' ? 'attachment' : 'inline';

header('Content-Type: ' . $attachment['mime_type']);
header('Content-Length: ' . (int)$attachment['size_bytes']);
header('Content-Disposition: ' . $disposition . '; filename="' . rawurlencode((string)$attachment['filename']) . '"');
header('X-Content-Type-Options: nosniff');
readfile($absolutePath);
