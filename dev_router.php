<?php

/**
 * Development router for PHP built-in server
 * Simulates REMOTE_USER for local development
 * Serves the app at /lsapp/ to match production
 *
 * Usage:
 *   php -S localhost:8383 dev_router.php
 *
 * You can set the user via:
 * - Environment variable: DEV_USER="IDIR\\ahaggett" php -S localhost:8383 dev_router.php
 * - Or modify the default user below
 */

// Set development REMOTE_USER from environment or use default
$devUser = getenv('DEV_USER') ?: 'IDIR\\ahaggett';  // Change default user here

// Set REMOTE_USER in $_SERVER for authentication
$_SERVER['REMOTE_USER'] = $devUser;

// App base path (must match APP_BASE_PATH in config.php)
$basePath = '/lsapp';

// Parse the request
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Redirect bare /lsapp to /lsapp/
if ($path === $basePath) {
    header('Location: ' . $basePath . '/');
    return true;
}

// Strip the base path prefix to get the file path
if (strpos($path, $basePath . '/') === 0) {
    $filePath = substr($path, strlen($basePath));
} elseif ($path === '/') {
    // Redirect root to /lsapp/
    header('Location: ' . $basePath . '/');
    return true;
} else {
    // Request is outside the base path
    http_response_code(404);
    echo '404 Not Found';
    return true;
}

// Prevent path traversal: ensure resolved path stays within project root
$projectRoot = realpath(__DIR__);
$resolvedPath = realpath(__DIR__ . $filePath);
if ($resolvedPath === false) {
    // File doesn't exist yet - validate that the directory portion is within project root
    $resolvedDir = realpath(dirname(__DIR__ . $filePath));
    if ($resolvedDir === false || strpos($resolvedDir, $projectRoot) !== 0) {
        http_response_code(403);
        echo '403 Forbidden';
        return true;
    }
} elseif (strpos($resolvedPath, $projectRoot) !== 0) {
    http_response_code(403);
    echo '403 Forbidden';
    return true;
}

// Log the authentication being used
error_log("Dev Server: Authenticating as " . $devUser . " | " . $path . " -> " . $filePath);

// List of common static file extensions
$staticExtensions = ['css', 'js', 'jpg', 'jpeg', 'png', 'gif', 'ico', 'svg', 'woff', 'woff2', 'ttf', 'eot'];
$extension = pathinfo($filePath, PATHINFO_EXTENSION);

if (in_array(strtolower($extension), $staticExtensions)) {
    $fullPath = __DIR__ . $filePath;
    if (file_exists($fullPath)) {
        // Serve static files manually with correct MIME type since the URL
        // path (/lsapp/...) doesn't match the disk path, so return false
        // would cause PHP's built-in server to 404
        $mimeTypes = [
            'css' => 'text/css',
            'js' => 'application/javascript',
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png', 'gif' => 'image/gif',
            'ico' => 'image/x-icon', 'svg' => 'image/svg+xml',
            'woff' => 'font/woff', 'woff2' => 'font/woff2',
            'ttf' => 'font/ttf', 'eot' => 'application/vnd.ms-fontobject',
        ];
        $ext = strtolower($extension);
        header('Content-Type: ' . ($mimeTypes[$ext] ?? 'application/octet-stream'));
        readfile($fullPath);
        return true;
    }
    http_response_code(404);
    return true;
}

// Route PHP requests
$requestedFile = __DIR__ . $filePath;

// Fix PHP_SELF and SCRIPT_NAME so application code that uses these
// (e.g. for redirects or active-nav detection) sees the full /lsapp/... path
$_SERVER['PHP_SELF'] = $path;
$_SERVER['SCRIPT_NAME'] = $path;

// Handle directory index files
if (is_dir($requestedFile)) {
    $indexFile = rtrim($requestedFile, '/') . '/index.php';
    if (file_exists($indexFile)) {
        $_SERVER['PHP_SELF'] = rtrim($path, '/') . '/index.php';
        $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'];
        require $indexFile;
        return true;
    }
}

// Handle explicit file requests
if ($filePath === '/') {
    $_SERVER['PHP_SELF'] = $basePath . '/index.php';
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'];
    require __DIR__ . '/index.php';
} elseif (file_exists($requestedFile) && is_file($requestedFile)) {
    $ext = pathinfo($requestedFile, PATHINFO_EXTENSION);
    if ($ext === 'php') {
        require $requestedFile;
        return true;
    }
    // Serve non-PHP files manually
    $mimeTypes = [
        'css' => 'text/css',
        'js' => 'application/javascript',
        'json' => 'application/json',
    ];
    $ext = strtolower($ext);
    header('Content-Type: ' . ($mimeTypes[$ext] ?? 'application/octet-stream'));
    readfile($requestedFile);
    return true;
} elseif (file_exists($requestedFile . '.php')) {
    require $requestedFile . '.php';
    return true;
} else {
    http_response_code(404);
    echo '404 Not Found';
    return true;
}
