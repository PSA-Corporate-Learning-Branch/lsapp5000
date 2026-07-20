<?php

require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit_service.php';

requireAuth();

$filename = $_GET['file'] ?? '';
if ($filename === '' || !preg_match('/^[a-zA-Z0-9._-]+$/', $filename)) {
    http_response_code(400);
    exit('Invalid file name');
}

$stmt = $db->prepare("SELECT changeid, filename, original_filename FROM courses_changes_files WHERE filename = ? LIMIT 1");
$stmt->execute([$filename]);
$fileRow = $stmt->fetch();

if (!$fileRow) {
    http_response_code(404);
    exit('File not found');
}

$uploadDir = UPLOADS_DIR . 'course-changes' . DIRECTORY_SEPARATOR;
$fullPath = $uploadDir . $fileRow['filename'];
$realPath = realpath($fullPath);
$realUploadDir = realpath($uploadDir);

if ($realPath === false || $realUploadDir === false
    || !str_starts_with($realPath, $realUploadDir . DIRECTORY_SEPARATOR)
    || !is_file($realPath)) {
    http_response_code(404);
    exit('File not found');
}

$mimeType = mime_content_type($realPath) ?: 'application/octet-stream';
$downloadName = $fileRow['original_filename'] ?: basename($fileRow['filename']);

appAuditEvent('courses_changes_files', $fileRow['filename'], 'download', [
    'changeid' => $fileRow['changeid'] ?? null,
    'original_filename' => $downloadName,
]);

header('Content-Type: ' . $mimeType);
header('Content-Length: ' . filesize($realPath));
header('Content-Disposition: attachment; filename="' . rawurlencode($downloadName) . '"');
readfile($realPath);
