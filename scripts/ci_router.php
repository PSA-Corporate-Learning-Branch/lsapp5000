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

// Set REMOTE_USER for authentication. Onboarding is, by definition, only
// reachable by users who are NOT yet in the people table — so for that one
// route we present an unknown IDIR, letting the page render its access-request
// form instead of redirecting an already-onboarded user to the dashboard.
$ciRequestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$_SERVER['REMOTE_USER'] = (rtrim($ciRequestPath, '/') === '/onboarding.php')
    ? 'IDIR\\newcomer-user'
    : 'IDIR\\lighthouse-user';

// Suppress PHP version disclosure
header_remove('X-Powered-By');

function ciResolvePublicPath(string $requestPath): array
{
    $root = realpath(__DIR__ . '/..');
    if ($root === false) {
        return ['', false];
    }

    $normalizedPath = '/' . ltrim($requestPath, '/');
    $candidate = $root . DIRECTORY_SEPARATOR . ltrim(str_replace('/', DIRECTORY_SEPARATOR, $normalizedPath), DIRECTORY_SEPARATOR);
    $resolved = realpath($candidate);

    if ($resolved === false) {
        return [$candidate, false];
    }

    $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (!str_starts_with($resolved, $rootPrefix) && $resolved !== $root) {
        return [$candidate, false];
    }

    return [$resolved, true];
}

// Let the built-in server handle static files (CSS, JS, images)
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
[$file, $fileIsSafe] = ciResolvePublicPath($path);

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

// nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
if ($path !== '/' && $fileIsSafe && is_file($file)) {
    return false; // serve static file as-is
}

// Route to the requested PHP file
if ($path === '/') {
    $path = '/index.php';
}

$phpFile = $file;
// nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
if ($fileIsSafe && is_file($phpFile) && pathinfo($phpFile, PATHINFO_EXTENSION) === 'php') {
    chdir(dirname($phpFile));
    require $phpFile;
    return true;
}

// If it's a directory, look for index.php
// nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
if ($fileIsSafe && is_dir($phpFile)) {
    $indexFile = rtrim($phpFile, '/') . '/index.php';
    // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename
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
