<?php

/**
 * Development Authentication Helper
 *
 * Include this file at the very top of your application to simulate REMOTE_USER
 * in development environments.
 *
 * Usage:
 * 1. Copy .env.example to .env
 * 2. Set your DEV_REMOTE_USER in .env
 * 3. Include this file in db_connection.php or at the top of your app
 */

// Only run in development (CLI server)
if (php_sapi_name() === 'cli-server') {
    // Load .env file if it exists (in project root)
    $envFile = dirname(__DIR__) . '/.env';
    if (file_exists($envFile)) {
        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            if (strpos($line, '#') === 0) {
                continue;
            }
            if (strpos($line, '=') !== false) {
                list($key, $value) = explode('=', $line, 2);
                $key = trim($key);
                $value = trim($value, '"\'');

                if ($key === 'DEV_REMOTE_USER' && !isset($_SERVER['REMOTE_USER'])) {
                    $_SERVER['REMOTE_USER'] = $value;
                    app_log('debug', 'Dev Auth: Set REMOTE_USER', ['user' => $value]);
                }
            }
        }
    } else {
        // Fallback to environment variable or default
        if (!isset($_SERVER['REMOTE_USER'])) {
            $_SERVER['REMOTE_USER'] = getenv('DEV_USER') ?: 'IDIR\ahaggett';
            app_log('debug', 'Dev Auth: Using default REMOTE_USER', ['user' => $_SERVER['REMOTE_USER']]);
        }
    }
}
