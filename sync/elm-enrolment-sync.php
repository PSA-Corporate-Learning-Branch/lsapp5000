<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();


/**
 * ELM Enrolment Number Synchronization
 *
 * Processes the GBC_CURRENT_COURSE_INFO CSV export from ELM.
 * The raw CSV has multiple rows per class (one per enrollment status).
 * This script collapses them into one record per class, then matches
 * by ItemCode and updates enrollment fields in the classes table.
 *
 * Run via: php elm-enrolment-sync.php
 * Or triggered from the Sync UI (sync/index.php).
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/includes/enrolment_sync_service.php';

$csvPath = SYNC_DIR . 'GBC_CURRENT_COURSE_INFO.csv';

if (!file_exists($csvPath)) {
    echo "Error: GBC_CURRENT_COURSE_INFO.csv not found in " . SYNC_DIR . "\n";
    exit(1);
}

// ── Stage 1: Collapse the multi-row-per-class CSV ──────────────────────

// ELM exports CSVs as Windows-1252 — read whole-file, detect
// encoding, and feed UTF-8 to fgetcsv via an in-memory stream so
// accented characters survive (Métis, Cégep, etc).
$rawContent = @file_get_contents($csvPath);
if ($rawContent === false) {
    echo "Error: Could not open $csvPath\n";
    exit(1);
}
$detectedEncoding = mb_detect_encoding($rawContent, ['UTF-8', 'Windows-1252', 'ISO-8859-1'], true);
if ($detectedEncoding !== false && $detectedEncoding !== 'UTF-8') {
    $rawContent = mb_convert_encoding($rawContent, 'UTF-8', $detectedEncoding);
}
$rawContent = preg_replace('/^\xEF\xBB\xBF/', '', $rawContent);

$f = fopen('php://memory', 'r+');
if (!$f) {
    echo "Error: Could not allocate memory stream for $csvPath\n";
    exit(1);
}
fwrite($f, $rawContent);
rewind($f);

// Pop headers
fgetcsv($f, 0, ',', '"', '');

// Read every data row, then collapse to one record per offering — capturing
// ALL descriptive fields and ALL status buckets (the service owns the layout).
// Nothing is filtered at ingest; that is a downstream (read-side) concern (#375).
$rawRows = [];
while ($row = fgetcsv($f, 0, ',', '"', '')) {
    $rawRows[] = $row;
}

fclose($f);

$offerings = elmCollapseEnrolmentRows($rawRows);

echo "Parsed " . count($offerings) . " offerings from ELM export.\n";

// ── Stage 2: Match by ItemCode and update the database ─────────────────

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Error: Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// Register audit functions so triggers don't fail
$db->sqliteCreateFunction('audit_actor', fn () => 'elm-enrolment-sync', 0);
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
    foreach ($new as $key => $val) {
        if (!array_key_exists($key, $old)) {
            $diff[$key] = ['old' => null, 'new' => $val];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

$db->exec('PRAGMA foreign_keys = ON');

// Record this sync run
$db->prepare("
    INSERT INTO sync_runs (sync_type, started_at, status, classes_parsed)
    VALUES ('enrolment', datetime('now', 'localtime'), 'running', ?)
")->execute([count($offerings)]);
$syncRunId = $db->lastInsertId();

// Land the full feed verbatim — every offering, every status bucket (#375).
// This is the primary new job: the snapshot is the faithful landing zone the
// old match-and-discard sync never kept. External partner offerings included.
// The weekly partner-stats saved query reads elm_course_stats_latest.
$capturedAt = date('Y-m-d H:i:s');
$db->beginTransaction();
$snapshotCount = elmPersistSnapshot($db, (int) $syncRunId, $capturedAt, $offerings);
$db->commit();
echo "$snapshotCount offering(s) captured to elm_course_stats.\n";

$updateStmt = $db->prepare("
    UPDATE classes
    SET enrolled = ?, reserved_seats = ?, pending_approval = ?, waitlisted = ?, dropped = ?
    WHERE class_id = ?
");

$updatedCount = 0;
$logLines = [];

foreach ($offerings as $elmClass) {
    // ELM combines Enrolled + In-Progress (same as legacy)
    $elmEnrolled = $elmClass['enrolled'] + $elmClass['in_progress'];

    // Find matching class by item_code
    $stmt = $db->prepare("
        SELECT class_id, course_name, enrolled, reserved_seats, pending_approval, waitlisted, dropped
        FROM classes WHERE item_code = ?
    ");
    $stmt->execute([$elmClass['item_code']]);
    $dbClasses = $stmt->fetchAll();

    foreach ($dbClasses as $dbClass) {
        // Check if anything actually changed
        if (
            (int)$dbClass['enrolled'] === $elmEnrolled
            && (int)$dbClass['reserved_seats'] === $elmClass['reserved_seats']
            && (int)$dbClass['pending_approval'] === $elmClass['pending_approval']
            && (int)$dbClass['waitlisted'] === $elmClass['waitlisted']
            && (int)$dbClass['dropped'] === $elmClass['dropped']
        ) {
            continue;
        }

        // Build change description
        $changes = [];
        if ((int)$dbClass['enrolled'] !== $elmEnrolled) {
            $changes[] = "Enrolled: {$dbClass['enrolled']} → {$elmEnrolled}";
        }
        if ((int)$dbClass['reserved_seats'] !== $elmClass['reserved_seats']) {
            $changes[] = "Reserved: {$dbClass['reserved_seats']} → {$elmClass['reserved_seats']}";
        }
        if ((int)$dbClass['pending_approval'] !== $elmClass['pending_approval']) {
            $changes[] = "Pending: {$dbClass['pending_approval']} → {$elmClass['pending_approval']}";
        }
        if ((int)$dbClass['waitlisted'] !== $elmClass['waitlisted']) {
            $changes[] = "Waitlist: {$dbClass['waitlisted']} → {$elmClass['waitlisted']}";
        }
        if ((int)$dbClass['dropped'] !== $elmClass['dropped']) {
            $changes[] = "Dropped: {$dbClass['dropped']} → {$elmClass['dropped']}";
        }

        $updateStmt->execute([
            $elmEnrolled,
            $elmClass['reserved_seats'],
            $elmClass['pending_approval'],
            $elmClass['waitlisted'],
            $elmClass['dropped'],
            $dbClass['class_id'],
        ]);

        $updatedCount++;
        $logLines[] = "Updated {$dbClass['course_name']} ({$elmClass['item_code']}): " . implode(', ', $changes);
    }
}

// ── Write log file ─────────────────────────────────────────────────────

$logDir = SYNC_LOGS_DIR;
if (!is_dir($logDir)) {
    mkdir($logDir, 0755, true);
}

$logFile = $logDir . 'enrolment_sync_' . date('Y-m-d_His') . '.txt';
$logContent = "ELM Enrolment Sync — " . date('Y-m-d H:i:s') . "\n";
$logContent .= str_repeat('=', 60) . "\n";
$logContent .= "Offerings in ELM export: " . count($offerings) . " (captured to elm_course_stats)\n";
$logContent .= "Classes updated: $updatedCount\n";
$logContent .= str_repeat('-', 60) . "\n\n";

if (empty($logLines)) {
    $logContent .= "No changes detected.\n";
} else {
    $logContent .= implode("\n", $logLines) . "\n";
}

file_put_contents($logFile, $logContent);

// Complete the sync run record
$db->prepare("
    UPDATE sync_runs SET
        completed_at = datetime('now', 'localtime'),
        status = 'completed',
        classes_updated = ?,
        log_file_path = ?
    WHERE sync_id = ?
")->execute([$updatedCount, basename($logFile), $syncRunId]);

echo "$updatedCount class(es) updated.\n";
echo "Log written to $logFile\n";

// Heartbeat to the Telemetry Monitoring function group (#318): fires on
// EVERY run — its absence is the signal the enrolment sync stopped running.
// Never fails the sync.
$exportMtime = @filemtime($csvPath);
$heartbeat = notifyEnrolmentSyncRun(
    $db,
    count($offerings),
    $updatedCount,
    $exportMtime !== false ? date('Y-m-d H:i:s', $exportMtime) : null,
    date('Y-m-d H:i:s')
);
if ($heartbeat['heartbeat'] > 0) {
    echo "Heartbeat queued to Telemetry Monitoring.\n";
}
