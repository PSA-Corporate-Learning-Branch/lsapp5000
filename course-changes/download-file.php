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

if (
    $realPath === false || $realUploadDir === false
    || !str_starts_with($realPath, $realUploadDir . DIRECTORY_SEPARATOR)
    || !is_file($realPath)
) {
    http_response_code(404);
    exit('File not found');
}

$downloadName = $fileRow['original_filename'] ?: basename($fileRow['filename']);

appAuditEvent('courses_changes_files', $fileRow['filename'], 'download', [
    'changeid' => $fileRow['changeid'] ?? null,
    'original_filename' => $downloadName,
]);

// Always an opaque download, never a rendered document.
//
// Attachments are arbitrary user-supplied files, and the allowlist now includes
// HTML. Serving any of them with their real Content-Type would let an uploaded
// page execute script on this origin, with the viewer's session — stored XSS
// dressed up as an attachment. octet-stream plus nosniff plus an attachment
// disposition means the browser saves the file and never runs it.
header('Content-Type: application/octet-stream');
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'; sandbox');
header('Content-Length: ' . filesize($realPath));

// RFC 6266: a plain quoted filename for every client, plus filename* carrying
// the percent-encoded UTF-8 name. The old code percent-encoded the *quoted*
// name, so "My Report.pdf" saved as "My%20Report.pdf".
$asciiName = preg_replace('/[^\x20-\x7e]/', '_', $downloadName);
$asciiName = str_replace(['"', '\\'], '_', (string) $asciiName);
header(
    'Content-Disposition: attachment; filename="' . $asciiName . '"'
    . "; filename*=UTF-8''" . rawurlencode($downloadName)
);

readfile($realPath);
