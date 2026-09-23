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

// Application timezone — used for all date/time operations and logging
date_default_timezone_set('America/Vancouver');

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

// Structured logger — writes to stderr for container-friendly logging
require_once __DIR__ . '/logger.php';

// Generic helpers
require_once __DIR__ . '/helpers.php';

// Help-popover blurb registry — docHelpEntry() used by docInfoIcon()
require_once __DIR__ . '/doc_help.php';

// Input validation helpers — requireFields(), validateInt(), validateEmail(), etc.
require_once __DIR__ . '/validation.php';

// Shared people-assignment service — resolvePersonId(), searchAssignablePeople(),
// findOrCreateExternalPerson() (issue #108). Used by peoplePickerField() in
// helpers.php and by assignment handlers; depends on displayName() from auth.php.
require_once __DIR__ . '/people_picker_service.php';

// Flash message helpers — setFlash(), getFlash(), redirectWithFlash()
require_once __DIR__ . '/flash.php';

// Load local configuration overrides (paths, base URL — not secrets)
$localConfig = PROJECT_ROOT . 'config.local.php';
if (file_exists($localConfig) && getenv('LSAPP_A11Y_TEST_MODE') !== '1') {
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
    $envAppBasePath = getenv('APP_BASE_PATH');
    define('APP_BASE_PATH', $envAppBasePath !== false ? $envAppBasePath : '/lsapp');
}

// Idle lifetime for LSApp sessions, in seconds. IDIR authentication remains
// controlled by the web server; authorization is refreshed on every request.
if (!defined('LSAPP_SESSION_TTL')) {
    $sessionTtl = filter_var(getenv('LSAPP_SESSION_TTL'), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    define('LSAPP_SESSION_TTL', $sessionTtl !== false ? $sessionTtl : 28800);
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
 * OPEN_ACCESS_BASE_PATH: URL base path for the public-facing Open Access course pages
 *
 * These pages are code-gated (no IDIR auth) and served at a separate path.
 * In production, this may be served from a different domain
 * (e.g., learn.bcpublicservice.gov.bc.ca/openaccess).
 * Must NOT have a trailing slash.
 */
if (!defined('OPEN_ACCESS_BASE_PATH')) {
    define('OPEN_ACCESS_BASE_PATH', '/openaccess');
}

/**
 * OPEN_ACCESS_PUBLIC_URL: The public-facing base URL for open access course links
 *
 * Used when generating links to share with partners. Override in config.local.php
 * for production:
 *   define('OPEN_ACCESS_PUBLIC_URL', 'https://learn.bcpublicservice.gov.bc.ca/openaccess');
 */
if (!defined('OPEN_ACCESS_PUBLIC_URL')) {
    define('OPEN_ACCESS_PUBLIC_URL', '');
}

/**
 * COURSES_PRIVATE_URL / COURSES_PUBLIC_URL: base URLs where published course
 * repos are served. The private (IDIR-protected) and public hosts each symlink
 * their /courses/ path at COURSES_PUBLISH_DIR's private/ and public/ subdirs.
 *
 * Set via the COURSES_PRIVATE_URL / COURSES_PUBLIC_URL environment variables in
 * production (e.g. the IIS FastCGI environment collection), or override in
 * config.local.php, e.g.:
 *   define('COURSES_PRIVATE_URL', 'https://gww.bcpublicservice.gov.bc.ca/courses');
 *   define('COURSES_PUBLIC_URL',  'https://learn.bcpublicservice.gov.bc.ca/courses');
 *
 * Left empty in dev; the dev router serves the private side under the app's
 * own /courses/ path. Must NOT have a trailing slash.
 */
if (!defined('COURSES_PRIVATE_URL')) {
    $envCoursesPrivateUrl = getenv('COURSES_PRIVATE_URL');
    define('COURSES_PRIVATE_URL', $envCoursesPrivateUrl ? rtrim($envCoursesPrivateUrl, '/') : '');
}
if (!defined('COURSES_PUBLIC_URL')) {
    $envCoursesPublicUrl = getenv('COURSES_PUBLIC_URL');
    define('COURSES_PUBLIC_URL', $envCoursesPublicUrl ? rtrim($envCoursesPublicUrl, '/') : '');
}

/**
 * ICAL_PUBLIC_URL: public base URL of the token-gated iCal feed directory.
 *
 * In production the /ical/ path on the NonSSO host is a host junction to the app
 * tree's ical/ directory (mirroring /courses), so the feed is fetchable without
 * IDIR auth. Used to build the subscription URLs shown to users, e.g.
 *   define('ICAL_PUBLIC_URL', 'https://learn.bcpublicservice.gov.bc.ca/ical');
 * Set via the ICAL_PUBLIC_URL environment variable or config.local.php. Left
 * empty in dev, where the subscription URL is derived from the current request.
 * Must NOT have a trailing slash.
 */
if (!defined('ICAL_PUBLIC_URL')) {
    $envIcalPublicUrl = getenv('ICAL_PUBLIC_URL');
    define('ICAL_PUBLIC_URL', $envIcalPublicUrl ? rtrim($envIcalPublicUrl, '/') : '');
}

/**
 * PHP_CLI: Path to the CLI php binary, used when exec()-ing scripts.
 *
 * Defaults to PHP_BINARY, which works when the web server runs php.exe.
 * On Windows/IIS where the web process is php-cgi.exe, override in
 * config.local.php:
 *   define('PHP_CLI', 'E:\\php-8.3.30\\php.exe');
 */
if (!defined('PHP_CLI')) {
    define('PHP_CLI', PHP_BINARY);
}

/**
 * OPEN_ACCESS_PUBLISH_DIR: Filesystem directory where the per-course static
 * .php files are written by the open access publisher.
 *
 * Defaults to PROJECT_ROOT/openaccess/ so the dev_router can serve them. In
 * production, override in config.local.php to point at the directory served by
 * the public web host, matching the legacy layout:
 *
 *   define('OPEN_ACCESS_PUBLISH_DIR', 'E:/WebSites/lsapp-data/openaccess/');
 *
 * Must end with a trailing directory separator.
 */
if (!defined('OPEN_ACCESS_PUBLISH_DIR')) {
    define('OPEN_ACCESS_PUBLISH_DIR', PROJECT_ROOT . 'openaccess' . DIRECTORY_SEPARATOR);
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
    $envStorage = getenv('STORAGE_DIR');
    define('STORAGE_DIR', $envStorage ? rtrim($envStorage, '/\\') . DIRECTORY_SEPARATOR : PROJECT_ROOT . 'storage' . DIRECTORY_SEPARATOR);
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
    // Fall back to dev key file for CLI tools (dev_router.php handles web requests)
    if (($envKey === false || $envKey === '') && php_sapi_name() === 'cli') {
        $devKeyFile = (defined('STORAGE_DIR') ? STORAGE_DIR : PROJECT_ROOT . 'storage' . DIRECTORY_SEPARATOR) . '.dev_encryption_key';
        if (file_exists($devKeyFile)) {
            $envKey = trim(file_get_contents($devKeyFile));
        }
    }
    if ($envKey !== false && $envKey !== '') {
        define('APP_ENCRYPTION_KEY', $envKey);
    }
}

/**
 * DATABASE_PATH: Full path to the SQLite database file
 */
if (!defined('DATABASE_PATH')) {
    $envDb = getenv('DATABASE_PATH');
    define('DATABASE_PATH', $envDb ?: normalizePath(STORAGE_DIR . 'course_management.db'));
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
 * Portable Pandoc executable used by the documentation DOCX importer.
 *
 * Production should point this at the full path to the versioned portable
 * binary rather than modifying the IIS service PATH, for example:
 *   define('PANDOC_BINARY_PATH', 'E:/LSAppTools/pandoc/pandoc-3.10.1/pandoc.exe');
 */
if (!defined('PANDOC_BINARY_PATH')) {
    $envPandocBinary = getenv('PANDOC_BINARY_PATH');
    define('PANDOC_BINARY_PATH', $envPandocBinary !== false && $envPandocBinary !== ''
        ? $envPandocBinary
        : 'pandoc');
}

if (!defined('DOCUMENTATION_IMPORT_MAX_BYTES')) {
    define('DOCUMENTATION_IMPORT_MAX_BYTES', 10 * 1024 * 1024);
}
if (!defined('DOCUMENTATION_IMPORT_TIMEOUT_SECONDS')) {
    define('DOCUMENTATION_IMPORT_TIMEOUT_SECONDS', 60);
}
if (!defined('DOCUMENTATION_IMPORT_MAX_MEDIA_FILES')) {
    define('DOCUMENTATION_IMPORT_MAX_MEDIA_FILES', 50);
}
if (!defined('DOCUMENTATION_IMPORT_MAX_MEDIA_BYTES')) {
    define('DOCUMENTATION_IMPORT_MAX_MEDIA_BYTES', 50 * 1024 * 1024);
}
if (!defined('DOCUMENTATION_IMPORT_MAX_UNCOMPRESSED_BYTES')) {
    define('DOCUMENTATION_IMPORT_MAX_UNCOMPRESSED_BYTES', 100 * 1024 * 1024);
}
if (!defined('DOCUMENTATION_IMPORT_MAX_AGE_SECONDS')) {
    define('DOCUMENTATION_IMPORT_MAX_AGE_SECONDS', 2 * 60 * 60);
}
if (!defined('DOCUMENTATION_HTML_PASTE_MAX_BYTES')) {
    define('DOCUMENTATION_HTML_PASTE_MAX_BYTES', 2 * 1024 * 1024);
}
if (!defined('DOCUMENTATION_HTML_PASTE_TIMEOUT_SECONDS')) {
    define('DOCUMENTATION_HTML_PASTE_TIMEOUT_SECONDS', 15);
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
 * FEED_PUBLIC_BASE: Public base URL where the published JSON feeds are served.
 *
 * In production the NonSSO host serves PUBLISH_DIR at this URL via a directory
 * junction (E:\WebSites\NonSSOLearning\learning-hub\publish → PUBLISH_DIR).
 * Used for the feed_url metadata inside the course feed and the "Published
 * Feeds" links on the sync page. Must end with a slash.
 */
if (!defined('FEED_PUBLIC_BASE')) {
    define('FEED_PUBLIC_BASE', 'https://learn.bcpublicservice.gov.bc.ca/learning-hub/publish/');
}

/**
 * COURSES_PUBLISH_DIR: Filesystem directory where course GitHub repo contents
 * are deployed by the course publish service.
 *
 * Content is never cloned into a web-served folder directly. It is extracted
 * into this data folder (below web root) under two siblings:
 *   <COURSES_PUBLISH_DIR>private/<repo-slug>/   (IDIR-protected host)
 *   <COURSES_PUBLISH_DIR>public/<repo-slug>/    (public host)
 *
 * In production, override in config.local.php to the data directory that the
 * two host symlinks point at, e.g.:
 *   define('COURSES_PUBLISH_DIR', 'E:/WebSites/lsapp-data/courses/');
 * Then symlink each host's /courses/ at the matching subdir:
 *   gww   .../courses/ -> <COURSES_PUBLISH_DIR>private/
 *   learn .../courses/ -> <COURSES_PUBLISH_DIR>public/
 *
 * Must end with a trailing directory separator.
 */
if (!defined('COURSES_PUBLISH_DIR')) {
    define('COURSES_PUBLISH_DIR', normalizePath(STORAGE_DIR . 'courses' . DIRECTORY_SEPARATOR));
}

/**
 * ICAL_PUBLISH_DIR: storage publish directory for the calendar feed. The
 * publisher writes the feed artifact (feed-data.json) here; the NonSSO host
 * junctions to this directory and serves it read-only (the reserved static
 * files — feed.php, index.php, web.config — are deployed here too). `feed.php`
 * reads feed-data.json from this directory, and the shipped web.config blocks
 * the artifact from being fetched directly over HTTP. The public side needs
 * only *read* access here and never touches the database. Override via the
 * ICAL_PUBLISH_DIR env var or config.local.php.
 *
 * Must end with a trailing directory separator.
 */
if (!defined('ICAL_PUBLISH_DIR')) {
    $envIcalDir = getenv('ICAL_PUBLISH_DIR');
    define('ICAL_PUBLISH_DIR', $envIcalDir
        ? rtrim($envIcalDir, '/\\') . DIRECTORY_SEPARATOR
        : normalizePath(STORAGE_DIR . 'ical-publish' . DIRECTORY_SEPARATOR));
}

/**
 * Guard rails for "Convert legacy content folder to GitHub repo".
 *
 * A course's on-disk legacy content folder is packaged file-by-file into a new
 * GitHub repo synchronously in the web request, so these caps keep the work
 * bounded. Folders that exceed a cap are rejected with a message asking the
 * admin to handle the repo manually. Override in config.local.php if needed.
 *   COURSES_CONVERT_MAX_FILES        max number of files in the folder
 *   COURSES_CONVERT_MAX_TOTAL_BYTES  total bytes across all files
 *   COURSES_CONVERT_MAX_FILE_BYTES   per-file ceiling (GitHub rejects blobs > 100MB)
 */
if (!defined('COURSES_CONVERT_MAX_FILES')) {
    define('COURSES_CONVERT_MAX_FILES', 2000);
}
if (!defined('COURSES_CONVERT_MAX_TOTAL_BYTES')) {
    define('COURSES_CONVERT_MAX_TOTAL_BYTES', 250 * 1024 * 1024);
}
if (!defined('COURSES_CONVERT_MAX_FILE_BYTES')) {
    define('COURSES_CONVERT_MAX_FILE_BYTES', 100 * 1024 * 1024);
}
// git executable used by the folder→repo worker to push content. Override in
// config.local.php with an absolute path if git isn't on the service PATH, e.g.
//   define('COURSES_CONVERT_GIT_BINARY', 'C:/Program Files/Git/cmd/git.exe');
if (!defined('COURSES_CONVERT_GIT_BINARY')) {
    define('COURSES_CONVERT_GIT_BINARY', 'git');
}

/**
 * BACKUPS_DIR: Base directory for application-managed backups.
 *
 * SQLite backup jobs write into this directory using timestamped files,
 * manifests, status JSON, and optional mirrored copies.
 */
if (!defined('BACKUPS_DIR')) {
    $envBackups = getenv('BACKUPS_DIR');
    define('BACKUPS_DIR', $envBackups ? rtrim($envBackups, '/\\') . DIRECTORY_SEPARATOR : normalizePath(STORAGE_DIR . 'backups' . DIRECTORY_SEPARATOR));
}

/**
 * NEWSLETTER_DB_PATH: Full path to the newsletter SQLite database file
 *
 * Kept separate from the main database to avoid lock contention
 * with the email queue processor (cron).
 */
if (!defined('NEWSLETTER_DB_PATH')) {
    $envNewsletterDb = getenv('NEWSLETTER_DB_PATH');
    define('NEWSLETTER_DB_PATH', $envNewsletterDb ? normalizePath($envNewsletterDb) : normalizePath(STORAGE_DIR . 'newsletters.db'));
}

/**
 * CONTENT_INVENTORY_DB_PATH: Full path to the content inventory SQLite database
 *
 * Stores file metadata for production content folders. Kept separate from
 * the main database as it holds 200K+ rows of file data.
 */
if (!defined('CONTENT_INVENTORY_DB_PATH')) {
    $envContentInventoryDb = getenv('CONTENT_INVENTORY_DB_PATH');
    define('CONTENT_INVENTORY_DB_PATH', $envContentInventoryDb ? normalizePath($envContentInventoryDb) : normalizePath(STORAGE_DIR . 'content_inventory.db'));
}

/**
 * SURVEYS_DB_PATH: Full path to the surveys SQLite database file
 *
 * Separate from the main database to avoid audit trigger overhead and
 * write lock contention during bulk response syncs from CHEFS.
 */
if (!defined('SURVEYS_DB_PATH')) {
    $envSurveysDb = getenv('SURVEYS_DB_PATH');
    define('SURVEYS_DB_PATH', $envSurveysDb ? normalizePath($envSurveysDb) : normalizePath(STORAGE_DIR . 'surveys.db'));
}

/**
 * ANALYTICS_DB_PATH: Full path to the front-end analytics SQLite database (#424).
 *
 * Separate from the main database: it is a machine-written store of web hits
 * (tens of thousands of rows a day) with no audit triggers, and the ingester
 * writes to it in bulk while people browse the app.
 */
if (!defined('ANALYTICS_DB_PATH')) {
    $envAnalyticsDb = getenv('ANALYTICS_DB_PATH');
    define('ANALYTICS_DB_PATH', $envAnalyticsDb ? normalizePath($envAnalyticsDb) : normalizePath(STORAGE_DIR . 'analytics.db'));
}

/**
 * ANALYTICS_BEACON_PUBLIC_URL: Public directory containing a.js and collect.php.
 *
 * Must allow anonymous requests, independently of the private app's IIS Basic
 * Authentication. Example: https://learn.bcpublicservice.gov.bc.ca/analytics
 * Publish only those two files; the other analytics pages remain private.
 * No app-origin fallback: snippets are unavailable until this is configured.
 */
if (!defined('ANALYTICS_BEACON_PUBLIC_URL')) {
    $envBeaconPublicUrl = getenv('ANALYTICS_BEACON_PUBLIC_URL');
    define('ANALYTICS_BEACON_PUBLIC_URL', $envBeaconPublicUrl ? rtrim($envBeaconPublicUrl, '/') : '');
}

/**
 * ANALYTICS_LOG_SOURCES: Registry of IIS sites whose W3C access logs feed the
 * front-end analytics ingester (#424). Keyed like CONTENT_INVENTORY_SOURCES.
 *
 * Each source: label, the canonical host its pages are served on (used when a
 * log line has no cs-host field), the folder holding that site's
 * u_exYYMMDD.log files, and whether the site uses IIS Basic Authentication with IDIR credentials (only
 * then is cs-username treated as an IDIR and sent for demographic resolution).
 * An empty log_dir disables the source. Override in config.local.php:
 *
 *   define('ANALYTICS_LOG_SOURCES', [
 *       'intranet' => [
 *           'label' => 'Learning (Intranet)',
 *           'host' => 'gww.bcpublicservice.gov.bc.ca',
 *           'log_dir' => 'E:\\LogFiles\\SSO\\W3SVC1',
 *           'authenticated' => true,
 *       ],
 *       'public' => [
 *           'label' => 'Public (NonSSO)',
 *           'host' => 'learn.bcpublicservice.gov.bc.ca',
 *           'log_dir' => 'E:\\LogFiles\\NON-SSO\\W3SVC4',
 *           'authenticated' => false,
 *       ],
 *   ]);
 */
if (!defined('ANALYTICS_LOG_SOURCES')) {
    define('ANALYTICS_LOG_SOURCES', [
        'intranet' => [
            'label' => 'Learning (Intranet)',
            'host' => 'gww.bcpublicservice.gov.bc.ca',
            'log_dir' => '',
            'authenticated' => true,
        ],
        'public' => [
            'label' => 'Public (NonSSO)',
            'host' => 'learn.bcpublicservice.gov.bc.ca',
            'log_dir' => '',
            'authenticated' => false,
        ],
    ]);
}

/**
 * SQLITE_BACKUP_MIRROR_DIR: Optional secondary directory for verified backup copies.
 *
 * Intended for a mounted network share or other off-host replication target.
 * Leave unset to keep backups local only.
 */
if (!defined('SQLITE_BACKUP_MIRROR_DIR')) {
    $envMirror = getenv('SQLITE_BACKUP_MIRROR_DIR');
    define('SQLITE_BACKUP_MIRROR_DIR', $envMirror ? rtrim($envMirror, '/\\') . DIRECTORY_SEPARATOR : '');
}

/**
 * SQLite backup retention settings.
 */
if (!defined('SQLITE_BACKUP_DAILY_RETENTION')) {
    define('SQLITE_BACKUP_DAILY_RETENTION', 14);
}
if (!defined('SQLITE_BACKUP_WEEKLY_RETENTION')) {
    define('SQLITE_BACKUP_WEEKLY_RETENTION', 8);
}
if (!defined('SQLITE_BACKUP_MONTHLY_RETENTION')) {
    define('SQLITE_BACKUP_MONTHLY_RETENTION', 12);
}

/**
 * Alert if no successful verified backup has completed within this many hours.
 *
 * Default is 25 hours to allow for minor scheduler drift while still behaving
 * like a "daily backup must have succeeded" alert.
 */
if (!defined('SQLITE_BACKUP_ALERT_AFTER_HOURS')) {
    define('SQLITE_BACKUP_ALERT_AFTER_HOURS', 25);
}

/**
 * CONTENT_INVENTORY_SOURCES: Registry of content folders to inventory.
 *
 * Each source has a key (used in DB, URLs), label, scan root, base URL, and trash root.
 * Override in config.local.php to set production paths:
 *
 *   define('CONTENT_INVENTORY_SOURCES', [
 *       'learning' => [
 *           'label' => 'Learning (Intranet)',
 *           'scan_root' => 'E:/WebSites/Prod/BCPSA/Intranet/wwwroot/Learning',
 *           'base_url' => 'https://gww.bcpublicservice.gov.bc.ca/learning/',
 *           'trash_root' => 'E:\\Learning\\_trash',
 *       ],
 *       'public' => [
 *           'label' => 'Public (NonSSO)',
 *           'scan_root' => 'E:/WebSites/NonSSOLearning',
 *           'base_url' => 'https://learn.bcpublicservice.gov.bc.ca/',
 *           'trash_root' => 'E:\\NonSSOLearning\\_trash',
 *       ],
 *   ]);
 */
if (!defined('CONTENT_INVENTORY_SOURCES')) {
    define('CONTENT_INVENTORY_SOURCES', [
        'learning' => [
            'label' => 'Learning (Intranet)',
            'scan_root' => '',
            'base_url' => 'https://gww.bcpublicservice.gov.bc.ca/learning/',
            'trash_root' => '',
        ],
        'public' => [
            'label' => 'Public (NonSSO)',
            'scan_root' => '',
            'base_url' => 'https://learn.bcpublicservice.gov.bc.ca/',
            'trash_root' => '',
        ],
    ]);
}

/**
 * Get configuration for a specific content inventory source.
 *
 * @param string $key Source key (e.g., 'learning', 'public')
 * @return array|null Source config array or null if not found
 */
function getContentInventorySource(string $key): ?array
{
    $sources = CONTENT_INVENTORY_SOURCES;
    return $sources[$key] ?? null;
}

/**
 * Get all configured content inventory source keys.
 *
 * @return array<string> Source keys
 */
function getContentInventorySourceKeys(): array
{
    return array_keys(CONTENT_INVENTORY_SOURCES);
}

// Backwards-compatible aliases for the 'learning' source
if (!defined('LEARNING_INVENTORY_DB_PATH')) {
    define('LEARNING_INVENTORY_DB_PATH', CONTENT_INVENTORY_DB_PATH);
}
if (!defined('LEARNING_INVENTORY_SCAN_ROOT')) {
    $learningSrc = getContentInventorySource('learning');
    define('LEARNING_INVENTORY_SCAN_ROOT', $learningSrc['scan_root'] ?? '');
}
if (!defined('LEARNING_INVENTORY_BASE_URL')) {
    $learningSrc = $learningSrc ?? getContentInventorySource('learning');
    define('LEARNING_INVENTORY_BASE_URL', $learningSrc['base_url'] ?? '');
}
if (!defined('LEARNING_INVENTORY_TRASH_ROOT')) {
    $learningSrc = $learningSrc ?? getContentInventorySource('learning');
    define('LEARNING_INVENTORY_TRASH_ROOT', $learningSrc['trash_root'] ?? '');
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
        'uploads_docs_conversion' => UPLOADS_DIR . 'docs-conversion' . DIRECTORY_SEPARATOR,
        'cache_github' => STORAGE_DIR . 'cache' . DIRECTORY_SEPARATOR . 'github' . DIRECTORY_SEPARATOR,
        'courses_private' => COURSES_PUBLISH_DIR . 'private' . DIRECTORY_SEPARATOR,
        'courses_public' => COURSES_PUBLISH_DIR . 'public' . DIRECTORY_SEPARATOR,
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
 * Get the trusted origin (scheme + host [+ port], no path, no trailing slash)
 * for this application. Read from APP_PUBLIC_URL, set in config.local.php for
 * production, e.g.:
 *   define('APP_PUBLIC_URL', 'https://lsapp.example.com');
 * Falls back to http://localhost when unset (dev / CLI).
 *
 * Only the scheme+host(+port) is used: the app base path (APP_BASE_PATH) is
 * appended separately by callers, so any path in APP_PUBLIC_URL is deliberately
 * ignored. That makes the common misconfiguration of including the app path
 * (e.g. 'https://host/lsapp') harmless instead of producing a doubled base path
 * in links (issue #248).
 */
function appOrigin(): string
{
    if (defined('APP_PUBLIC_URL') && APP_PUBLIC_URL !== '') {
        $parts = parse_url(APP_PUBLIC_URL);
        if (!empty($parts['host'])) {
            $scheme = $parts['scheme'] ?? 'https';
            $port = isset($parts['port']) ? ':' . $parts['port'] : '';
            return $scheme . '://' . $parts['host'] . $port;
        }
        // Unparseable but non-empty: best-effort strip of any trailing slash.
        return rtrim(APP_PUBLIC_URL, '/');
    }

    return 'http://localhost';
}

/**
 * Make a root-relative app path absolute for use in outbound messages (emails,
 * GitHub issues, etc.) where a bare "/lsapp/…" link is useless. Prepends the
 * trusted origin from appOrigin().
 *
 * Pass a full root-relative path, e.g.
 *   absoluteUrl(APP_BASE_PATH . '/course.php?id=' . urlencode($id))
 *   absoluteUrl(LEARNINGHUB_BASE_PATH . '/partners/')
 *
 * On-page links rendered inside the app should stay root-relative — only
 * outbound links (that leave the browser's current origin) need this.
 */
function absoluteUrl(string $path): string
{
    return appOrigin() . '/' . ltrim($path, '/');
}

/**
 * Get the trusted absolute base URL for this application (origin + base path,
 * with a trailing slash).
 */
function appAbsoluteBaseUrl(): string
{
    return absoluteUrl(APP_BASE_PATH . '/');
}
