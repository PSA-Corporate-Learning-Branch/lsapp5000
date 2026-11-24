<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Stage 2: Course Synchronization (elm-course-sync.php)
 *
 * Thin dispatcher: reads the Stage-1 intermediate CSV and hands it to
 * runCourseSync() (sync/includes/course_sync_service.php), which matches feed
 * rows to courses on item_code (with an elm_course_id fallback), backfills
 * blank identity columns, applies the conflict policy, guards against name
 * duplicates, and runs the removal sweep. This file owns only orchestration:
 * the run-lifecycle rows, the human log file, the duplicate-alert email, and
 * the FTS rebuild.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/includes/sync_warnings.php';
require_once __DIR__ . '/includes/sync_helpers.php';
require_once __DIR__ . '/includes/sync_logging.php';
require_once __DIR__ . '/includes/course_sync_service.php';
require_once __DIR__ . '/../includes/email_service.php';

$dbPath = DATABASE_PATH;
if (!file_exists($dbPath)) {
    fwrite(STDERR, "Database not found at: $dbPath\n");
    exit(1);
}

try {
    $db = new PDO("sqlite:$dbPath");
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    fwrite(STDERR, "Database connection failed: " . $e->getMessage() . "\n");
    exit(1);
}
$GLOBALS['db'] = $db; // email_service falls back to this when no $db is passed.

// Custom SQLite functions required by the audit triggers.
$db->sqliteCreateFunction('audit_actor', fn () => 'elm-course-sync', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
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
    return empty($diff) ? null : json_encode($diff);
}, 2);

syncWarningsReset();

// Read the Stage-1 intermediate CSV into header => cell rows.
$csvFile = SYNC_DIR . 'intermediate_courses.csv';
if (!file_exists($csvFile)) {
    fwrite(STDERR, "Intermediate CSV not found. Please run Stage 1 (process.php) first.\n");
    exit(1);
}

$feedRows = [];
$handle = fopen($csvFile, 'r');
if ($handle === false) {
    throw new RuntimeException('Unable to read intermediate CSV.');
}
try {
    $headers = fgetcsv($handle, 0, ',', '"', '\\');
    if ($headers === false || !in_array('Course Code', $headers, true)) {
        throw new RuntimeException('Intermediate CSV is missing the Course Code header.');
    }
    while (($data = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
        if (count($headers) !== count($data)) {
            throw new RuntimeException('Intermediate CSV contains a malformed row.');
        }
        $row = array_combine($headers, $data);
        if (trim($row['Course Code']) === '') {
            throw new RuntimeException('Intermediate CSV contains a blank Course Code.');
        }
        $feedRows[] = $row;
    }
} finally {
    fclose($handle);
}

if ($feedRows === [] && getenv('ELM_ALLOW_EMPTY_FEED') !== '1') {
    throw new RuntimeException('Intermediate CSV contains no courses. Confirm the empty feed before reconciliation.');
}

ensureSyncLoggingTables($db);

$syncId = null;
$logFile = null;
$log = null;

try {
    $syncId = startSyncRun($db);

    ensureDirectoryExists(SYNC_LOGS_DIR);
    $logFile = SYNC_LOGS_DIR . 'sync_log_' . date('Y-m-d_His') . '.txt';
    $log = fopen($logFile, 'w');
    if ($log === false) {
        throw new RuntimeException("Unable to create sync log file at $logFile");
    }
    fwrite($log, "Course Synchronization Log - " . date('Y-m-d H:i:s') . "\n");
    fwrite($log, "=====================================\n");
    fwrite($log, "Sync ID: $syncId\n\n");

    // Surface Stage 1 warnings (sidecar produced by process.php).
    $stage1Warnings = readSyncWarningsFile(SYNC_DIR . 'intermediate_warnings.json');
    if (!empty($stage1Warnings)) {
        fwrite($log, "Stage 1 warnings:\n");
        fwrite($log, formatSyncWarningsSummary($stage1Warnings));
        fwrite($log, "\n");
    }

    // ── Run the sync ──────────────────────────────────────────────────────
    $result = runCourseSync($db, $feedRows, [
        'sync_id' => $syncId,
        'actor'   => 'elm-course-sync',
        'now'     => date('Y-m-d H:i:s'),
    ]);

    // Per-course events to the human log.
    foreach ($result['events'] as $event) {
        $name = (string)($event['course_name'] ?? '');
        $id = (string)($event['course_id'] ?? '');
        switch ($event['type']) {
            case 'new':
                fwrite($log, "NEW: $id - $name\n");
                fwrite($log, "  → item_code: " . (string)($event['item_code'] ?? '') . "\n");
                fwrite($log, "  → elm_course_id: " . (string)($event['elm_course_id'] ?? '') . "\n");
                break;
            case 'skipped_duplicate':
                fwrite($log, "DUPLICATE (skipped insert): feed '{$event['feed_item_code']}' - {$event['feed_course_name']}\n");
                fwrite($log, "  → matches LSApp {$event['lsapp_course_id']} ({$event['lsapp_item_code']}) - {$event['lsapp_course_name']}\n");
                break;
            case 'ambiguous':
                fwrite($log, "AMBIGUOUS item_code (skipped): {$event['item_code']} - " . (string)($event['course_name'] ?? '') . "\n");
                break;
            default:
                fwrite($log, strtoupper((string)$event['type']) . ": $id - $name\n");
                break;
        }
    }

    // Identity conflicts.
    if (!empty($result['conflicts'])) {
        fwrite($log, "\nIdentity conflicts:\n");
        foreach ($result['conflicts'] as $c) {
            fwrite($log, "  → {$c['field']} ({$c['resolution']}) on {$c['course_id']}: DB='{$c['db_value']}' feed='{$c['feed_value']}'\n");
        }
    }

    // Name-collision duplicate alert email (super-admins).
    if (!empty($result['collisions'])) {
        fwrite($log, "\n" . count($result['collisions']) . " potential duplicate(s) detected — sending alert.\n");
        try {
            sendCourseSyncDuplicateAlert($db, $result['collisions']);
            fwrite($log, "Duplicate alert email queued.\n");
        } catch (Throwable $e) {
            fwrite($log, "WARNING: failed to queue duplicate alert email: " . $e->getMessage() . "\n");
        }
    }

    // Summary.
    $stats = $result['stats'];
    $dbChecked = (int)$db->query("SELECT COUNT(*) FROM courses WHERE platform = 'PSA Learning System'")->fetchColumn();

    fwrite($log, "\n=====================================\n");
    fwrite($log, "SYNCHRONIZATION SUMMARY\n");
    fwrite($log, "=====================================\n");
    fwrite($log, "Date: " . date('Y-m-d H:i:s') . "\n");
    fwrite($log, "Feed rows processed: " . count($feedRows) . "\n");
    fwrite($log, "PSALS courses in DB: $dbChecked\n");
    fwrite($log, "\nResults:\n");
    fwrite($log, "  • New courses created: {$stats['new']}\n");
    fwrite($log, "  • Existing courses updated: {$stats['updated']}\n");
    fwrite($log, "  • Reactivated: {$stats['reactivated']}\n");
    fwrite($log, "  • Unchanged: {$stats['unchanged']}\n");
    fwrite($log, "  • Removed from Hub: {$stats['removed_from_hub']}\n");
    fwrite($log, "  • Persisted (inactive): {$stats['persisted_inactive']}\n");
    fwrite($log, "  • Excluded from sync (left untouched): {$stats['skipped_manual']}\n");
    fwrite($log, "  • Duplicates skipped: {$stats['skipped_duplicate']}\n");
    fwrite($log, "  • Ambiguous item codes skipped: {$stats['ambiguous']}\n");

    $stage2Warnings = getSyncWarnings();
    if (!empty($stage2Warnings)) {
        fwrite($log, "\nStage 2 warnings:\n");
        fwrite($log, formatSyncWarningsSummary($stage2Warnings));
    }

    fwrite($log, "=====================================\n");
    fclose($log);
    $log = null;

    $stats['feed_processed'] = count($feedRows);
    $stats['db_checked'] = $dbChecked;
    completeSyncRun($db, $syncId, $stats, $logFile);

    // Rebuild the FTS index (belt-and-suspenders on top of the row triggers).
    try {
        $db->exec("INSERT INTO courses_fts(courses_fts) VALUES('rebuild')");
        echo "FTS index rebuilt successfully\n";
    } catch (PDOException $e) {
        echo "Warning: Failed to rebuild FTS index: " . $e->getMessage() . "\n";
    }

    echo "Synchronization complete!\n";
    echo "Sync ID: $syncId\n";
    echo "New: {$stats['new']}, Updated: {$stats['updated']}, Reactivated: {$stats['reactivated']}, "
        . "Unchanged: {$stats['unchanged']}, Removed: {$stats['removed_from_hub']}, "
        . "Duplicates: {$stats['skipped_duplicate']}\n";
    echo "Log written to: $logFile\n";
} catch (Throwable $e) {
    if (is_resource($log)) {
        fwrite($log, "\nERROR: " . $e->getMessage() . "\n");
        fclose($log);
        $log = null;
    }
    if ($syncId !== null) {
        failSyncRun($db, $syncId, $e->getMessage(), $logFile);
    }
    $errorMessage = $e->getMessage();
    if (defined('STDERR')) {
        fwrite(STDERR, "Synchronization failed: $errorMessage\n");
    } else {
        echo "Synchronization failed: $errorMessage\n";
    }
    exit(1);
}

/**
 * Build and queue the duplicate-detection alert. The {{collision_table}} (HTML)
 * and {{collision_list}} (text) are pre-rendered here because email templates
 * support only flat {{placeholder}} tokens, not loops.
 *
 * @param list<array<string, mixed>> $collisions
 */
function sendCourseSyncDuplicateAlert(PDO $db, array $collisions): void
{
    $rowsHtml = '';
    $rowsText = '';
    foreach ($collisions as $c) {
        $rowsHtml .= '<tr>'
            . '<td>' . htmlspecialchars((string)$c['feed_item_code']) . '</td>'
            . '<td>' . htmlspecialchars((string)$c['feed_course_name']) . '</td>'
            . '<td>' . htmlspecialchars((string)$c['lsapp_course_id']) . '</td>'
            . '<td>' . htmlspecialchars((string)$c['lsapp_item_code']) . '</td>'
            . '<td>' . htmlspecialchars((string)$c['lsapp_course_name']) . '</td>'
            . '</tr>';
        $rowsText .= "ELM: {$c['feed_item_code']} - {$c['feed_course_name']}\n"
            . "  LSApp: {$c['lsapp_course_id']} ({$c['lsapp_item_code']}) - {$c['lsapp_course_name']}\n\n";
    }

    $table = '<table border="1" cellpadding="6" cellspacing="0" style="border-collapse:collapse">'
        . '<tr><th>ELM Item Code</th><th>ELM Course Name</th><th>LSApp Course ID</th>'
        . '<th>LSApp Item Code</th><th>LSApp Course Name</th></tr>'
        . $rowsHtml . '</table>';

    triggerEmailEvent('course.sync.duplicate_detected', [
        'count'           => (string)count($collisions),
        'collision_table' => $table,
        'collision_list'  => $rowsText,
        'sync_time'       => date('c'),
    ], [], $db);
}

// ── Run-lifecycle helpers ─────────────────────────────────────────────────

function startSyncRun(PDO $db): string
{
    $db->prepare("INSERT INTO sync_runs (started_at, status) VALUES (datetime('now', 'localtime'), 'running')")->execute();
    return (string) $db->lastInsertId();
}

/**
 * @param array{feed_processed?: int, db_checked?: int, new?: int, updated?: int, reactivated?: int, unchanged?: int, removed_from_hub?: int, skipped_manual?: int} $stats
 */
function completeSyncRun(PDO $db, int|string $syncId, array $stats, ?string $logFile = null): void
{
    $stmt = $db->prepare("
        UPDATE sync_runs SET
            completed_at = datetime('now', 'localtime'),
            status = 'completed',
            feed_courses_processed = :feed_processed,
            database_courses_checked = :db_checked,
            new_courses = :new,
            updated_courses = :updated,
            reactivated_courses = :reactivated,
            unchanged_courses = :unchanged,
            removed_from_hub = :removed,
            log_file_path = :log_file
        WHERE sync_id = :sync_id
    ");
    $stmt->execute([
        ':sync_id' => $syncId,
        ':feed_processed' => $stats['feed_processed'] ?? 0,
        ':db_checked' => $stats['db_checked'] ?? 0,
        ':new' => $stats['new'] ?? 0,
        ':updated' => $stats['updated'] ?? 0,
        ':reactivated' => $stats['reactivated'] ?? 0,
        ':unchanged' => $stats['unchanged'] ?? 0,
        ':removed' => $stats['removed_from_hub'] ?? 0,
        ':log_file' => $logFile,
    ]);
}

function failSyncRun(PDO $db, int|string|null $syncId, ?string $errorMessage, ?string $logFile = null): void
{
    if ($syncId === null) {
        return;
    }
    $stmt = $db->prepare("
        UPDATE sync_runs SET
            completed_at = datetime('now', 'localtime'),
            status = 'error',
            error_message = :error_message,
            log_file_path = COALESCE(:log_file, log_file_path)
        WHERE sync_id = :sync_id
    ");
    $stmt->execute([
        ':sync_id' => $syncId,
        ':error_message' => substr($errorMessage ?? 'Unknown error', 0, 2000),
        ':log_file' => $logFile,
    ]);
}

function ensureSyncLoggingTables(PDO $db): void
{
    $schemaFile = __DIR__ . '/schema.sql';
    if (!file_exists($schemaFile)) {
        throw new RuntimeException("Sync logging schema file not found at $schemaFile");
    }
    $schemaSql = file_get_contents($schemaFile);
    if ($schemaSql === false) {
        throw new RuntimeException("Unable to read sync logging schema file at $schemaFile");
    }
    $db->exec($schemaSql);
}
