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

$stmt = $db->prepare("SELECT profile_image FROM _people WHERE idir = ? LIMIT 1");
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

header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($realPath));
header('Content-Disposition: inline');
header('Cache-Control: public, max-age=86400');
readfile($realPath);
