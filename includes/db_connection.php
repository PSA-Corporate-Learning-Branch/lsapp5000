<?php

/**
 * Database connection configuration
 */

// Load application configuration
require_once __DIR__ . '/config.php';

// Include development authentication helper if running in dev server
if (php_sapi_name() === 'cli-server') {
    require_once __DIR__ . '/dev_auth.php';
}

// Include container authentication if present (for Podman/Docker deployments)
$containerAuth = PROJECT_ROOT . 'container_auth.php';
if (file_exists($containerAuth)) {
    require_once $containerAuth;
}

// Set Pacific timezone for all date/time operations
// Timezone set in config.php

$dbFile = (defined('TEST_MODE') && TEST_MODE && defined('TEST_DB_PATH'))
    ? TEST_DB_PATH
    : DATABASE_PATH;

try {
    $db = new PDO("sqlite:$dbFile");
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('PRAGMA journal_mode = WAL');
    // Wait (rather than fail instantly with SQLITE_BUSY "database is locked")
    // when another connection briefly holds the write lock. WAL still allows
    // only one writer at a time, so without this a concurrent write — a backup,
    // the scheduler, an audit-trigger write from another request — makes this
    // connection error out immediately. 5s covers the common brief contention.
    $db->exec('PRAGMA busy_timeout = 5000');
} catch (PDOException $e) {
    app_log('error', 'Database connection failed', ['error' => $e->getMessage()]);
    if (php_sapi_name() === 'cli') {
        die("Database connection failed. Check error log for details.\n");
    }
    http_response_code(500);
    die("A database error occurred. Please contact your administrator.");
}

// Register custom functions used by audit triggers.
// These are evaluated at trigger-fire time, so auth context is always current.
$db->sqliteCreateFunction('audit_actor', function (): string {
    if (php_sapi_name() === 'cli') {
        return 'cli';
    }
    if (function_exists('getAuthenticatedUser')) {
        $user = getAuthenticatedUser();
        return $user ?: 'anonymous';
    }
    return 'system';
}, 0);

$db->sqliteCreateFunction('audit_ip', function (): string {
    if (php_sapi_name() === 'cli') {
        return 'cli';
    }
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}, 0);

$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    if ($oldJson === null || $newJson === null) {
        return null;
    }
    $old = json_decode($oldJson, true) ?? [];
    $new = json_decode($newJson, true) ?? [];
    $diff = [];
    foreach ($old as $key => $val) {
        $newVal = $new[$key] ?? null;
        if ((string)($val ?? '') !== (string)($newVal ?? '')) {
            $diff[$key] = ['old' => $val, 'new' => $newVal];
        }
    }
    foreach ($new as $key => $val) {
        if (!array_key_exists($key, $old)) {
            $diff[$key] = ['old' => null, 'new' => $val];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);
