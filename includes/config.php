<?php

/**
 * Application Configuration
 *
 * This file defines paths for data storage. In production, the storage directory
 * should be located below the web root for security.
 *
 * To override the default paths, create a config.local.php file in the same directory
 * that defines the constants before they are defined here:
 *
 * <?php
 * // config.local.php example for production (Linux/Container)
 * define('STORAGE_DIR', '/var/www/data/lsapp/');
 *
 * // config.local.php example for production (Windows/IIS)
 * define('STORAGE_DIR', 'D:\\inetpub\\data\\lsapp\\');
 */

/**
 * Normalize a file path to use the correct directory separator for the current OS.
 * Ensures consistent path handling across Windows and Unix systems.
 *
 * @param string $path The path to normalize
 * @return string The normalized path with correct separators
 */
function normalizePath(string $path): string
{
    // Replace both forward and back slashes with the OS-specific separator
    $normalized = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    // Remove any duplicate separators (but preserve leading // for UNC paths on Windows)
    $normalized = preg_replace('#' . preg_quote(DIRECTORY_SEPARATOR, '#') . '{2,}#', DIRECTORY_SEPARATOR, $normalized);
    return $normalized;
}

/**
 * Join path segments using the correct directory separator.
 * Handles trailing/leading slashes properly.
 *
 * @param string ...$parts Path segments to join
 * @return string The joined path
 */
function joinPaths(string ...$parts): string
{
    $parts = array_filter($parts, fn($p) => $p !== '');
    $path = implode(DIRECTORY_SEPARATOR, $parts);
    return normalizePath($path);
}

// Project root directory (parent of includes/)
define('PROJECT_ROOT', dirname(__DIR__) . DIRECTORY_SEPARATOR);

// Text sanitizer — normalizes Word/Outlook paste artifacts
require_once __DIR__ . '/text_sanitizer.php';

// Load local configuration overrides (paths, base URL — not secrets)
$localConfig = PROJECT_ROOT . 'config.local.php';
if (file_exists($localConfig)) {
    require_once $localConfig;
}

/**
 * APP_BASE_PATH: URL base path for the application
 *
 * This is the URL prefix where the app is served from (e.g., '/lsapp').
 * Used for generating absolute URLs in navigation, assets, and redirects.
 * Must NOT have a trailing slash.
 */
if (!defined('APP_BASE_PATH')) {
    define('APP_BASE_PATH', '/lsapp');
}

/**
 * LEARNINGHUB_BASE_PATH: URL base path for the partner-facing LearningHUB section
 *
 * This is the URL prefix for the externally accessible partner management pages.
 * In production, served at a different path from the main app (e.g., '/learninghub').
 * Must NOT have a trailing slash.
 */
if (!defined('LEARNINGHUB_BASE_PATH')) {
    define('LEARNINGHUB_BASE_PATH', '/learninghub');
}

/**
 * RESOURCE_REVIEW_BASE_PATH: URL base path for the resource review tool
 *
 * Like the LearningHUB, this lives outside the main app path in production
 * (e.g., '/resource-review') but reads/writes to the main database.
 * Must NOT have a trailing slash.
 */
if (!defined('RESOURCE_REVIEW_BASE_PATH')) {
    define('RESOURCE_REVIEW_BASE_PATH', '/resource-review');
}

/**
 * STORAGE_DIR: Base directory for all application data
 *
 * This directory contains:
 * - The SQLite database
 * - Sync upload files and intermediate data
 * - Sync log files
 * - File uploads
 *
 * In production, this should be a path outside/below the web root.
 * The path must end with a trailing directory separator.
 */
if (!defined('STORAGE_DIR')) {
    define('STORAGE_DIR', PROJECT_ROOT . 'storage' . DIRECTORY_SEPARATOR);
}

/**
 * APP_ENCRYPTION_KEY: Loaded from the LSAPP_ENCRYPTION_KEY environment variable.
 *
 * Used by libsodium to encrypt/decrypt sensitive settings (API tokens, etc.)
 * stored in the app_settings table. Must be a base64-encoded 32-byte key.
 *
 * Generate with:  php -r "echo base64_encode(random_bytes(32));"
 *
 * Set in production via IIS Application Pool environment variables or
 * the system environment. For local dev, dev_router.php sets a default.
 */
if (!defined('APP_ENCRYPTION_KEY')) {
    $envKey = getenv('LSAPP_ENCRYPTION_KEY');
    if ($envKey !== false && $envKey !== '') {
        define('APP_ENCRYPTION_KEY', $envKey);
    }
}

/**
 * DATABASE_PATH: Full path to the SQLite database file
 */
if (!defined('DATABASE_PATH')) {
    define('DATABASE_PATH', normalizePath(STORAGE_DIR . 'course_management.db'));
}

/**
 * SYNC_DIR: Directory for sync process files
 *
 * Contains:
 * - Uploaded CSV files (GBC_ATWORK_CATALOG_KEYWORDS.csv, GBC_LEARNINGHUB_SYNC2.csv)
 * - Intermediate processing files (intermediate_courses.csv)
 */
if (!defined('SYNC_DIR')) {
    define('SYNC_DIR', normalizePath(STORAGE_DIR . 'sync' . DIRECTORY_SEPARATOR));
}

/**
 * SYNC_LOGS_DIR: Directory for sync log files
 */
if (!defined('SYNC_LOGS_DIR')) {
    define('SYNC_LOGS_DIR', normalizePath(STORAGE_DIR . 'sync' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR));
}

/**
 * UPLOADS_DIR: Directory for user file uploads (course change attachments, etc.)
 */
if (!defined('UPLOADS_DIR')) {
    define('UPLOADS_DIR', normalizePath(STORAGE_DIR . 'uploads' . DIRECTORY_SEPARATOR));
}

/**
 * PUBLISH_DIR: Directory for published JSON feed files
 *
 * Feed files (courses, partners) are written here after sync. In production,
 * the public web server creates a symlink to this directory to serve the files
 * across IIS App Pool boundaries.
 *
 * Override in config.local.php for production:
 *   define('PUBLISH_DIR', 'E:/WebSites/lsapp-data/');
 */
if (!defined('PUBLISH_DIR')) {
    define('PUBLISH_DIR', normalizePath(STORAGE_DIR . 'publish' . DIRECTORY_SEPARATOR));
}

/**
 * NEWSLETTER_DB_PATH: Full path to the newsletter SQLite database file
 *
 * Kept separate from the main database to avoid lock contention
 * with the email queue processor (cron).
 */
if (!defined('NEWSLETTER_DB_PATH')) {
    define('NEWSLETTER_DB_PATH', normalizePath(STORAGE_DIR . 'newsletters.db'));
}

/**
 * LEARNING_INVENTORY_DB_PATH: Full path to the learning inventory SQLite database
 *
 * Stores file metadata for the /Learning folder on the production server.
 * Kept separate from the main database as it holds 200K+ rows of file data.
 */
if (!defined('LEARNING_INVENTORY_DB_PATH')) {
    define('LEARNING_INVENTORY_DB_PATH', normalizePath(STORAGE_DIR . 'learning_inventory.db'));
}

/**
 * LEARNING_INVENTORY_SCAN_ROOT: Filesystem path to scan for the learning inventory
 *
 * Set in config.local.php on the production server:
 *   define('LEARNING_INVENTORY_SCAN_ROOT', 'E:/WebSites/Prod/BCPSA/Intranet/wwwroot/Learning');
 */
if (!defined('LEARNING_INVENTORY_SCAN_ROOT')) {
    define('LEARNING_INVENTORY_SCAN_ROOT', '');
}

/**
 * LEARNING_INVENTORY_BASE_URL: Public URL prefix for files in the learning folder
 */
if (!defined('LEARNING_INVENTORY_BASE_URL')) {
    define('LEARNING_INVENTORY_BASE_URL', 'https://gww.bcpublicservice.gov.bc.ca/learning/');
}

/**
 * LEARNING_INVENTORY_TRASH_ROOT: Filesystem path for the trash staging folder.
 *
 * Files approved for deletion are moved here preserving directory structure.
 * Set in config.local.php on the production server:
 *   define('LEARNING_INVENTORY_TRASH_ROOT', 'E:\\Learning\\_trash');
 */
if (!defined('LEARNING_INVENTORY_TRASH_ROOT')) {
    define('LEARNING_INVENTORY_TRASH_ROOT', '');
}

/**
 * IMPORT_DATA_DIR: Directory containing source CSV/JSON files for initial database import
 *
 * This is typically within the project directory and contains the seed data.
 */
if (!defined('IMPORT_DATA_DIR')) {
    define('IMPORT_DATA_DIR', PROJECT_ROOT . 'legacy-data' . DIRECTORY_SEPARATOR);
}

/**
 * Ensure a directory exists, creating it if necessary
 *
 * @param string $dir Directory path
 * @return bool True if directory exists or was created
 */
function ensureDirectoryExists(string $dir): bool
{
    if (!is_dir($dir)) {
        return mkdir($dir, 0755, true);
    }
    return true;
}

/**
 * Initialize storage directories
 *
 * Call this during setup to ensure all required directories exist.
 *
 * @return array List of directories and their creation status
 */
function initializeStorageDirectories(): array
{
    $directories = [
        'storage' => STORAGE_DIR,
        'sync' => SYNC_DIR,
        'sync_logs' => SYNC_LOGS_DIR,
        'uploads' => UPLOADS_DIR,
        'uploads_course_changes' => UPLOADS_DIR . 'course-changes' . DIRECTORY_SEPARATOR,
        'uploads_profile_images' => UPLOADS_DIR . 'profile-images' . DIRECTORY_SEPARATOR,
        'cache_github' => STORAGE_DIR . 'cache' . DIRECTORY_SEPARATOR . 'github' . DIRECTORY_SEPARATOR,
    ];

    $results = [];
    foreach ($directories as $name => $path) {
        $results[$name] = [
            'path' => $path,
            'exists' => is_dir($path),
            'created' => false,
        ];

        if (!$results[$name]['exists']) {
            $results[$name]['created'] = ensureDirectoryExists($path);
            $results[$name]['exists'] = is_dir($path);
        }
    }

    return $results;
}

/**
 * Get the trusted absolute base URL for this application.
 *
 * Set APP_PUBLIC_URL in config.local.php for production, e.g.:
 *   define('APP_PUBLIC_URL', 'https://lsapp.example.com');
 */
function appAbsoluteBaseUrl(): string
{
    if (defined('APP_PUBLIC_URL') && APP_PUBLIC_URL !== '') {
        return rtrim(APP_PUBLIC_URL, '/') . APP_BASE_PATH . '/';
    }

    return 'http://localhost' . APP_BASE_PATH . '/';
}
