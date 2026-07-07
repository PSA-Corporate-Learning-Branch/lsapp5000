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

/**
 * Emit image bytes and stop. Discards any buffered stray output (a BOM in a
 * server-edited include, a PHP notice) that would otherwise be prepended to
 * the binary body and corrupt it. Cache-Control is private: responses are
 * auth-gated, and a shared cache (IIS output cache, gateway) keying without
 * the query string would serve one image's bytes for every path.
 */
function emitImage(string $mime, string $bytes): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: private, max-age=86400');
    echo $bytes;
    exit;
}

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
    $cached = @file_get_contents($cacheFile);
    if ($cached !== false && $cached !== '') {
        emitImage($mimeMap[$ext], $cached);
    }
}

// Fetch via GitHub API
$data = githubApiRequest('/repos/' . urlencode($owner) . '/' . urlencode($repo) . '/contents/' . $path);
if (!$data || !isset($data['content'])) {
    http_response_code(404);
    exit;
}

$content = base64_decode($data['content']);
if ($content === false || $content === '') {
    http_response_code(500);
    exit;
}

// Cache write must never emit output — a warning here would land in front
// of the image bytes. Failure is logged and the image is served uncached.
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0755, true);
}
if (@file_put_contents($cacheFile, $content) === false) {
    app_log('warning', 'github-image cache write failed', ['file' => $cacheFile]);
}

emitImage($mimeMap[$ext], $content);
