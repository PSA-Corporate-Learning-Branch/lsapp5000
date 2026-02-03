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
 * // config.local.php example for production
 * define('STORAGE_DIR', '/var/www/data/lsapp/');
 */

// Load local configuration overrides if they exist
$localConfig = __DIR__ . '/config.local.php';
if (file_exists($localConfig)) {
    require_once $localConfig;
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
 * The path must end with a trailing slash.
 */
if (!defined('STORAGE_DIR')) {
    define('STORAGE_DIR', __DIR__ . '/storage/');
}

/**
 * DATABASE_PATH: Full path to the SQLite database file
 */
if (!defined('DATABASE_PATH')) {
    define('DATABASE_PATH', STORAGE_DIR . 'course_management.db');
}

/**
 * SYNC_DIR: Directory for sync process files
 *
 * Contains:
 * - Uploaded CSV files (GBC_ATWORK_CATALOG_KEYWORDS.csv, GBC_LEARNINGHUB_SYNC2.csv)
 * - Intermediate processing files (intermediate_courses.csv)
 */
if (!defined('SYNC_DIR')) {
    define('SYNC_DIR', STORAGE_DIR . 'sync/');
}

/**
 * SYNC_LOGS_DIR: Directory for sync log files
 */
if (!defined('SYNC_LOGS_DIR')) {
    define('SYNC_LOGS_DIR', STORAGE_DIR . 'sync/logs/');
}

/**
 * UPLOADS_DIR: Directory for user file uploads (course change attachments, etc.)
 */
if (!defined('UPLOADS_DIR')) {
    define('UPLOADS_DIR', STORAGE_DIR . 'uploads/');
}

/**
 * IMPORT_DATA_DIR: Directory containing source CSV/JSON files for initial database import
 *
 * This is typically within the project directory and contains the seed data.
 */
if (!defined('IMPORT_DATA_DIR')) {
    define('IMPORT_DATA_DIR', __DIR__ . '/legacy-data/');
}

/**
 * Ensure a directory exists, creating it if necessary
 *
 * @param string $dir Directory path
 * @return bool True if directory exists or was created
 */
function ensureDirectoryExists(string $dir): bool {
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
function initializeStorageDirectories(): array {
    $directories = [
        'storage' => STORAGE_DIR,
        'sync' => SYNC_DIR,
        'sync_logs' => SYNC_LOGS_DIR,
        'uploads' => UPLOADS_DIR,
        'uploads_course_changes' => UPLOADS_DIR . 'course-changes/',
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
