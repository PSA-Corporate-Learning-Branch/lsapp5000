<?php

/**
 * Development router for PHP built-in server
 * Simulates REMOTE_USER for local development
 * Serves the app at /lsapp/ and /learninghub/ to match production
 *
 * Usage:
 *   php -S localhost:8383 dev_router.php
 *
 * To run scheduled tasks locally, start the dev scheduler in a second terminal:
 *   php tools/dev_scheduler.php
 *
 * You can set the user via:
 * - Environment variable: DEV_USER="IDIR\\ahaggett" php -S localhost:8383 dev_router.php
 * - Or modify the default user below
 */

// Set development REMOTE_USER from environment or use default
$devUser = getenv('DEV_USER') ?: 'IDIR\\ahaggett';  // Change default user here

// Set REMOTE_USER in $_SERVER for authentication
$_SERVER['REMOTE_USER'] = $devUser;

// Suppress PHP version disclosure
header_remove('X-Powered-By');

// Set development encryption key if not already in environment.
// Uses a persistent key file (gitignored) so encrypted settings survive restarts.
if (!getenv('LSAPP_ENCRYPTION_KEY')) {
    $devKeyFile = __DIR__ . '/storage/.dev_encryption_key';
    if (file_exists($devKeyFile)) {
        $devKey = trim(file_get_contents($devKeyFile));
    } else {
        $devKey = base64_encode(random_bytes(32));
        @mkdir(dirname($devKeyFile), 0755, true);
        file_put_contents($devKeyFile, $devKey);
    }
    putenv('LSAPP_ENCRYPTION_KEY=' . $devKey);
}

// Base paths (must match constants in config.php)
$appBasePath = '/lsapp';
$hubBasePath = '/learninghub';
$reviewBasePath = '/resource-review';
$openAccessBasePath = '/openaccess';
$coursesBasePath = '/courses';

// Parse the request
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Determine which section this request belongs to and resolve the file path
$filePath = null;
$activeBasePath = null;
$documentRoot = __DIR__;

if ($path === $appBasePath) {
    header('Location: ' . $appBasePath . '/');
    return true;
} elseif ($path === $hubBasePath) {
    header('Location: ' . $hubBasePath . '/');
    return true;
} elseif ($path === $reviewBasePath) {
    header('Location: ' . $reviewBasePath . '/');
    return true;
} elseif (strpos($path, $appBasePath . '/') === 0) {
    // /lsapp/* requests — strip prefix, serve from project root
    $activeBasePath = $appBasePath;
    $filePath = substr($path, strlen($appBasePath));
} elseif (strpos($path, $hubBasePath . '/') === 0) {
    // /learninghub/* requests — strip prefix, serve from learninghub/ subdirectory
    $activeBasePath = $hubBasePath;
    $filePath = substr($path, strlen($hubBasePath));
    $documentRoot = __DIR__ . '/learninghub';
} elseif (strpos($path, $reviewBasePath . '/') === 0) {
    // /resource-review/* requests — strip prefix, serve from resource-review/ subdirectory
    $activeBasePath = $reviewBasePath;
    $filePath = substr($path, strlen($reviewBasePath));
    $documentRoot = __DIR__ . '/resource-review';
} elseif ($path === $openAccessBasePath) {
    header('Location: ' . $openAccessBasePath . '/');
    return true;
} elseif (strpos($path, $openAccessBasePath . '/') === 0) {
    // /openaccess/* requests — public-facing, code-gated (no IDIR auth)
    $activeBasePath = $openAccessBasePath;
    $filePath = substr($path, strlen($openAccessBasePath));
    $documentRoot = __DIR__ . '/openaccess';
} elseif (strpos($path, $coursesBasePath . '/') === 0) {
    // /courses/<slug>/... — published course repo contents. In production each
    // host symlinks /courses/ at COURSES_PUBLISH_DIR's private/ or public/
    // subdir. Dev has a single host, so the router serves whichever side the
    // course was published to (private first, then public) under one path.
    require_once __DIR__ . '/includes/config.php';
    $rel = substr($path, strlen($coursesBasePath)); // e.g. /finance-foundations/index.html
    $resolved = false;
    foreach (['private', 'public'] as $side) {
        $sideRoot = realpath(rtrim(COURSES_PUBLISH_DIR, '/\\') . '/' . $side);
        if ($sideRoot === false) {
            continue;
        }
        $candidate = $sideRoot . $rel;
        if (is_dir($candidate)) {
            // Redirect directory requests to the trailing-slash form first so
            // the page's relative asset/nav URLs resolve under the folder.
            if (substr($path, -1) !== '/') {
                $qs = ($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '';
                header('Location: ' . $path . '/' . $qs);
                return true;
            }
            // Static sites index with index.html; scaffolded course-model
            // sites are PHP and index with index.php.
            $dirBase = rtrim($candidate, '/');
            $candidate = is_file($dirBase . '/index.html') ? $dirBase . '/index.html' : $dirBase . '/index.php';
        }
        $real = realpath($candidate);
        if ($real !== false && strpos($real, $sideRoot) === 0 && is_file($real)) {
            $resolved = $real;
            break;
        }
    }
    if ($resolved === false) {
        http_response_code(404);
        echo '404 Not Found';
        return true;
    }
    if (strtolower(pathinfo($resolved, PATHINFO_EXTENSION)) === 'php') {
        // Course-model sites are PHP, executed by the PHP-enabled hosts in
        // production — execute here too rather than serving the source. chdir
        // so the site's relative `include 'includes/...'` lines resolve to its
        // own folder, not the LSApp project root.
        $_SERVER['PHP_SELF'] = substr($path, -1) === '/' ? $path . 'index.php' : $path;
        $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'];
        $prevCwd = getcwd();
        chdir(dirname($resolved));
        require $resolved;
        if ($prevCwd !== false) {
            chdir($prevCwd);
        }
        return true;
    }
    $courseMime = [
        'html' => 'text/html', 'htm' => 'text/html', 'css' => 'text/css',
        'js' => 'application/javascript', 'json' => 'application/json',
        'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'ico' => 'image/x-icon',
        'pdf' => 'application/pdf', 'woff' => 'font/woff', 'woff2' => 'font/woff2',
        'ttf' => 'font/ttf', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
        'txt' => 'text/plain', 'xml' => 'application/xml',
    ];
    $courseExt = strtolower(pathinfo($resolved, PATHINFO_EXTENSION));
    header('Content-Type: ' . ($courseMime[$courseExt] ?? 'application/octet-stream'));
    readfile($resolved); // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
    return true;
} elseif ($path === '/') {
    // Redirect root to /lsapp/
    header('Location: ' . $appBasePath . '/');
    return true;
} else {
    http_response_code(404);
    echo '404 Not Found';
    return true;
}

// Prevent path traversal: ensure resolved path stays within project root
$projectRoot = realpath(__DIR__);
$resolvedPath = realpath($documentRoot . $filePath);
if ($resolvedPath === false) {
    // File doesn't exist yet - validate that the directory portion is within project root
    $resolvedDir = realpath(dirname($documentRoot . $filePath));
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

// Block sensitive paths — prevent access to project infrastructure files
$blockedPrefixes = ['/.git/', '/.github/', '/storage/', '/tests/', '/tools/', '/vendor/composer/'];
$blockedFiles = [
    '/composer.json', '/composer.lock', '/phpunit.xml', '/phpstan.neon',
    '/.gitignore', '/.DS_Store', '/.env', '/.phpunit.result.cache',
    '/package.json', '/package-lock.json', '/CLAUDE.md',
];
$blockedExtensions = ['db', 'sqlite', 'sql'];
$normalizedFile = strtolower($filePath);
foreach ($blockedPrefixes as $prefix) {
    if (strpos($normalizedFile, $prefix) === 0) {
        http_response_code(403);
        echo '403 Forbidden';
        return true;
    }
}
if (in_array($filePath, $blockedFiles, true)) {
    http_response_code(403);
    echo '403 Forbidden';
    return true;
}
$fileExt = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
if (in_array($fileExt, $blockedExtensions, true)) {
    http_response_code(403);
    echo '403 Forbidden';
    return true;
}

// Log the request
error_log("Dev Server: [{$activeBasePath}] Authenticating as " . $devUser . " | " . $path . " -> " . $filePath);

// MIME type map used for static file serving
$mimeTypes = [
    'css' => 'text/css',
    'js' => 'application/javascript',
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
    'png' => 'image/png', 'gif' => 'image/gif',
    'ico' => 'image/x-icon', 'svg' => 'image/svg+xml',
    'woff' => 'font/woff', 'woff2' => 'font/woff2',
    'ttf' => 'font/ttf', 'eot' => 'application/vnd.ms-fontobject',
    'json' => 'application/json',
];

// Static file extensions
$staticExtensions = ['css', 'js', 'jpg', 'jpeg', 'png', 'gif', 'ico', 'svg', 'woff', 'woff2', 'ttf', 'eot'];
$extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

if (in_array($extension, $staticExtensions)) {
    // For learninghub, try its own directory first, then fall back to project root (for shared assets)
    $fullPath = $documentRoot . $filePath;
    if (!file_exists($fullPath) && in_array($activeBasePath, [$hubBasePath, $reviewBasePath], true)) { // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
        $fullPath = __DIR__ . $filePath;
    }
    if (file_exists($fullPath)) { // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
        header('Content-Type: ' . $mimeTypes[$extension]);
        readfile($fullPath); // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
        return true;
    }
    http_response_code(404);
    return true;
}

// Route PHP requests
$requestedFile = $documentRoot . $filePath;

// Fix PHP_SELF and SCRIPT_NAME so application code sees the full URL path
$_SERVER['PHP_SELF'] = $path;
$_SERVER['SCRIPT_NAME'] = $path;

// Handle directory index files
if (is_dir($requestedFile)) { // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
    $indexFile = rtrim($requestedFile, '/') . '/index.php';
    if (file_exists($indexFile)) { // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
        $_SERVER['PHP_SELF'] = rtrim($path, '/') . '/index.php';
        $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'];
        require $indexFile;
        return true;
    }
}

// Handle explicit file requests
if ($filePath === '/') {
    $_SERVER['PHP_SELF'] = $activeBasePath . '/index.php';
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'];
    $indexFile = $documentRoot . '/index.php';
    if (file_exists($indexFile)) {
        require $indexFile;
    } else {
        http_response_code(404);
        echo '404 Not Found';
    }
} elseif (file_exists($requestedFile) && is_file($requestedFile)) { // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
    $ext = strtolower(pathinfo($requestedFile, PATHINFO_EXTENSION));
    if ($ext === 'php') {
        require $requestedFile;
        return true;
    }
    // Serve non-PHP files
    header('Content-Type: ' . ($mimeTypes[$ext] ?? 'application/octet-stream'));
    readfile($requestedFile); // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
    return true;
} elseif (file_exists($requestedFile . '.php')) { // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
    require $requestedFile . '.php';
    return true;
} else {
    http_response_code(404);
    echo '404 Not Found';
    return true;
}
