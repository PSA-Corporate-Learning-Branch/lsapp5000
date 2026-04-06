<?php

/**
 * CI Router for PHP built-in server
 *
 * Minimal router used by GitHub Actions workflows (lighthouse, axe, screenshots)
 * to inject REMOTE_USER authentication. The app runs at root with APP_BASE_PATH=''.
 *
 * Usage:
 *   DATABASE_PATH=storage/test_course_management.db php -S localhost:8000 scripts/ci_router.php
 */

// Set REMOTE_USER for authentication
$_SERVER['REMOTE_USER'] = 'IDIR\\lighthouse-user';

// Suppress PHP version disclosure
header_remove('X-Powered-By');

// Let the built-in server handle static files (CSS, JS, images)
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$file = __DIR__ . '/../' . ltrim($path, '/');

// Block sensitive paths
$lowerPath = strtolower($path);
$blockedPrefixes = ['/.git/', '/.github/', '/storage/', '/tests/', '/vendor/composer/'];
$blockedExts = ['db', 'sqlite', 'sql'];
foreach ($blockedPrefixes as $bp) {
    if (strpos($lowerPath, $bp) === 0) {
        http_response_code(403);
        return true;
    }
}
if (in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), $blockedExts, true)) {
    http_response_code(403);
    return true;
}

if ($path !== '/' && is_file($file)) {
    return false; // serve static file as-is
}

// Route to the requested PHP file
if ($path === '/') {
    $path = '/index.php';
}

$phpFile = __DIR__ . '/../' . ltrim($path, '/');
if (is_file($phpFile) && pathinfo($phpFile, PATHINFO_EXTENSION) === 'php') {
    chdir(dirname($phpFile));
    require $phpFile;
    return true;
}

// If it's a directory, look for index.php
if (is_dir($phpFile)) {
    $indexFile = rtrim($phpFile, '/') . '/index.php';
    if (is_file($indexFile)) {
        chdir(dirname($indexFile));
        require $indexFile;
        return true;
    }
}

// 404
http_response_code(404);
echo "404 Not Found";
return true;
