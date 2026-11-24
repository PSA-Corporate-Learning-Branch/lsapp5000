<?php

/**
 * Serve profile images from the storage directory.
 *
 * Usage: profile-image.php?id=IDIR
 *
 * Returns the person's profile photo as an inline JPEG with cache headers.
 * Falls back to a 404 if no photo exists.
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';

requireAuth();

$idir = $_GET['id'] ?? '';
if ($idir === '') {
    http_response_code(400);
    exit;
}

$stmt = $db->prepare("SELECT profile_image FROM people WHERE idir = ? LIMIT 1");
$stmt->execute([$idir]);
$filename = $stmt->fetchColumn();

if (!$filename || !preg_match('/^[a-zA-Z0-9._-]+$/', $filename)) {
    http_response_code(404);
    exit;
}

$uploadDir = UPLOADS_DIR . 'profile-images' . DIRECTORY_SEPARATOR;
$fullPath = $uploadDir . $filename;
$realPath = realpath($fullPath);
$realUploadDir = realpath($uploadDir);

if ($realPath === false || $realUploadDir === false || strpos($realPath, $realUploadDir) !== 0 || !is_file($realPath)) {
    http_response_code(404);
    exit;
}

// Discard anything already buffered before the binary body. A BOM-saved
// include on the server (EF BB BF) otherwise lands ahead of the JPEG and the
// browser reports the image as corrupt. Nested buffers are closed; the base
// buffer (php.ini output_buffering) is emptied but kept, which is all a
// stray-bytes guard needs.
while (ob_get_level() > 1) {
    ob_end_clean();
}
if (ob_get_level() === 1) {
    ob_clean();
}

header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($realPath));
header('Content-Disposition: inline');
// private: the photo is behind auth, so shared caches must not store it.
header('Cache-Control: private, max-age=86400');
readfile($realPath);
