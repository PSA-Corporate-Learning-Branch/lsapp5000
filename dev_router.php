<?php

/**
 * Development router for PHP built-in server
 * Simulates REMOTE_USER for local development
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

// Log the authentication being used
error_log("Dev Server: Authenticating as " . $devUser);

// Handle static files
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// List of common static file extensions
$staticExtensions = ['css', 'js', 'jpg', 'jpeg', 'png', 'gif', 'ico', 'svg', 'woff', 'woff2', 'ttf', 'eot'];
$extension = pathinfo($path, PATHINFO_EXTENSION);

if (in_array(strtolower($extension), $staticExtensions)) {
    // Let PHP built-in server handle static files
    return false;
}

// Route all PHP requests through this router
$requestedFile = __DIR__ . $path;

// Handle directory index files
if (is_dir($requestedFile)) {
    $indexFile = rtrim($requestedFile, '/') . '/index.php';
    if (file_exists($indexFile)) {
        require $indexFile;
        return true;
    }
}

// Handle explicit file requests
if ($path === '/') {
    require __DIR__ . '/index.php';
} elseif (file_exists($requestedFile) && is_file($requestedFile)) {
    $ext = pathinfo($requestedFile, PATHINFO_EXTENSION);
    if ($ext === 'php') {
        require $requestedFile;
        return true;
    }
    // Let PHP handle non-PHP files
    return false;
} elseif (file_exists($requestedFile . '.php')) {
    require $requestedFile . '.php';
    return true;
} else {
    // Let PHP built-in server handle 404s
    return false;
}
