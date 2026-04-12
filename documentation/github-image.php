<?php

/**
 * GitHub image proxy — fetches images from the private repo via the API
 * and serves them with appropriate content-type. Cached locally for 24 hours.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/github_client.php';

requireAuth();

$owner = 'PSA-Corporate-Learning-Branch';
$repo = 'lsapp5000';

$rawPath = trim($_GET['path'] ?? '', '/');

// Normalize path to strip .. traversal segments
$segments = preg_split('#/+#', $rawPath) ?: [];
$normalized = [];
foreach ($segments as $segment) {
    if ($segment === '' || $segment === '.') {
        continue;
    }
    if ($segment === '..') {
        if (!empty($normalized)) {
            array_pop($normalized);
        }
        continue;
    }
    $normalized[] = $segment;
}
$path = implode('/', $normalized);

// Only allow image files under docs/
if (!$path || !str_starts_with($path, 'docs/')) {
    http_response_code(404);
    exit;
}

$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$mimeMap = [
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'gif' => 'image/gif',
    'webp' => 'image/webp',
];

if (!isset($mimeMap[$ext])) {
    http_response_code(404);
    exit;
}

// Cache images for 24 hours
$cacheDir = STORAGE_DIR . 'cache' . DIRECTORY_SEPARATOR . 'github' . DIRECTORY_SEPARATOR;
$cacheFile = $cacheDir . preg_replace('/[^a-zA-Z0-9._-]/', '_', "img-$path");

if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 86400) {
    header('Content-Type: ' . $mimeMap[$ext]);
    header('Cache-Control: public, max-age=86400');
    readfile($cacheFile);
    exit;
}

// Fetch via GitHub API
$data = githubApiRequest('/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/contents/' . $path);
if (!$data || !isset($data['content'])) {
    http_response_code(404);
    exit;
}

$content = base64_decode($data['content']);
if ($content === false) {
    http_response_code(500);
    exit;
}

if (!is_dir($cacheDir)) {
    mkdir($cacheDir, 0755, true);
}
file_put_contents($cacheFile, $content);

header('Content-Type: ' . $mimeMap[$ext]);
header('Cache-Control: public, max-age=86400');
echo $content;
