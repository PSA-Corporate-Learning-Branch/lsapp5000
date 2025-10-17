<?php
/**
 * Development router for PHP built-in server
 * Routes requests to /lsapp (admin) and /learning (public) directories
 * Simulates REMOTE_USER for local development
 *
 * Usage:
 *   php -S localhost:8383 dev_router.php
 *
 * Access:
 *   http://localhost:8383/lsapp - Admin side
 *   http://localhost:8383/learning - Public side
 *
 * You can set the user via:
 * - Environment variable: DEV_USER="IDIR\ahaggett" php -S localhost:8383 dev_router.php
 * - Or modify the default user below
 */

// Set development REMOTE_USER from environment or use default
$devUser = getenv('DEV_USER') ?: 'IDIR\ahaggett';  // Change default user here

// Set REMOTE_USER in $_SERVER for authentication
$_SERVER['REMOTE_USER'] = $devUser;

// Log the authentication being used
error_log("Dev Server: Authenticating as " . $devUser);

// Get the request path
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// List of common static file extensions
$staticExtensions = ['css', 'js', 'jpg', 'jpeg', 'png', 'gif', 'ico', 'svg', 'woff', 'woff2', 'ttf', 'eot', 'db'];
$extension = pathinfo($path, PATHINFO_EXTENSION);

// Handle static files - check if they exist in lsapp or learning directories
if (in_array(strtolower($extension), $staticExtensions)) {
    $staticFile = __DIR__ . $path;

    // Check if file exists and serve it
    if (file_exists($staticFile) && is_file($staticFile)) {
        return false; // Let PHP built-in server serve it
    }

    // If path starts with /lsapp or /learning, try to find the file there
    if (preg_match('#^/(lsapp|learning)(/.*)?$#', $path, $matches)) {
        $appDir = $matches[1];
        $appPath = $matches[2] ?? '';
        $appStaticFile = __DIR__ . '/' . $appDir . $appPath;

        if (file_exists($appStaticFile) && is_file($appStaticFile)) {
            return false; // Let PHP serve the file
        }
    }

    // File not found
    return false;
}

// Determine which app we're routing to
$appDir = null;
if (preg_match('#^/lsapp(/|$)#', $path)) {
    $appDir = 'lsapp';
    $appPath = preg_replace('#^/lsapp#', '', $path);
} elseif (preg_match('#^/learning(/|$)#', $path)) {
    $appDir = 'learning';
    $appPath = preg_replace('#^/learning#', '', $path);
} elseif ($path === '/') {
    // Root path - show a simple index
    echo '<h1>LSAPP Development Server</h1>';
    echo '<ul>';
    echo '<li><a href="/lsapp">Admin Side (lsapp)</a></li>';
    echo '<li><a href="/learning">Public Side (learning)</a></li>';
    echo '</ul>';
    return true;
} else {
    // Unknown path
    return false;
}

// If app path is empty, default to index.php
if (empty($appPath) || $appPath === '/') {
    $appPath = '/index.php';
}

// Build the full file path
$requestedFile = __DIR__ . '/' . $appDir . $appPath;

// Handle directory index files
if (is_dir($requestedFile)) {
    $indexFile = rtrim($requestedFile, '/') . '/index.php';
    if (file_exists($indexFile)) {
        // Change working directory to the app directory
        chdir(__DIR__ . '/' . $appDir);
        require $indexFile;
        return true;
    }
}

// Handle explicit file requests
if (file_exists($requestedFile) && is_file($requestedFile)) {
    $ext = pathinfo($requestedFile, PATHINFO_EXTENSION);
    if ($ext === 'php') {
        // Change working directory to the app directory
        chdir(__DIR__ . '/' . $appDir);
        require $requestedFile;
        return true;
    }
    // Let PHP handle non-PHP files
    return false;
} elseif (file_exists($requestedFile . '.php')) {
    // Change working directory to the app directory
    chdir(__DIR__ . '/' . $appDir);
    require $requestedFile . '.php';
    return true;
} else {
    // Let PHP built-in server handle 404s
    return false;
}