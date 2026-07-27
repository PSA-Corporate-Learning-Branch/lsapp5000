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

$classes = [];
$currentCode = null;
$current = null;

while ($row = fgetcsv($f, 0, ',', '"', '')) {
    $code = $row[1] ?? '';
    if (!$code) {
        continue;
    }

    // New class code — save the previous one
    if ($code !== $currentCode) {
        if ($current !== null) {
            $classes[$currentCode] = $current;
        }
        $current = [
            'CourseName'  => $row[0] ?? '',
            'ItemCode'    => $code,
            'Status'      => $row[6] ?? '',
            'Enrolled'    => 0,
            'Reserved'    => (int)($row[10] ?? 0),
            'Pending'     => 0,
            'Waitlisted'  => 0,
            'Dropped'     => 0,
            'InProgress'  => 0,
        ];
        $currentCode = $code;
    }

    // Accumulate enrollment numbers by status
    $enrollmentStatus = $row[9] ?? '';
    $count = (int)($row[11] ?? 0);

    switch ($enrollmentStatus) {
        case 'Enrolled':
            $current['Enrolled'] = $count;
            break;
        case 'Pending Approval':
            $current['Pending'] = $count;
            break;
        case 'Waitlisted':
            $current['Waitlisted'] = $count;
            break;
        case 'Dropped':
            $current['Dropped'] = $count;
            break;
        case 'In-Progress':
            $current['InProgress'] = $count;
            break;
    }
}

// Don't forget the last class
if ($current !== null) {
    $classes[$currentCode] = $current;
}

fclose($f);

echo "Parsed " . count($classes) . " classes from ELM export.\n";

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
")->execute([count($classes)]);
$syncRunId = $db->lastInsertId();

$updateStmt = $db->prepare("
    UPDATE classes
    SET enrolled = ?, reserved_seats = ?, pending_approval = ?, waitlisted = ?, dropped = ?
    WHERE class_id = ?
");

$updatedCount = 0;
$logLines = [];

foreach ($classes as $elmClass) {
    // ELM combines Enrolled + In-Progress (same as legacy)
    $elmEnrolled = $elmClass['Enrolled'] + $elmClass['InProgress'];

    // Find matching class by item_code
    $stmt = $db->prepare("
        SELECT class_id, course_name, enrolled, reserved_seats, pending_approval, waitlisted, dropped
        FROM classes WHERE item_code = ?
    ");
    $stmt->execute([$elmClass['ItemCode']]);
    $dbClasses = $stmt->fetchAll();

    foreach ($dbClasses as $dbClass) {
        // Check if anything actually changed
        if (
            (int)$dbClass['enrolled'] === $elmEnrolled
            && (int)$dbClass['reserved_seats'] === $elmClass['Reserved']
            && (int)$dbClass['pending_approval'] === $elmClass['Pending']
            && (int)$dbClass['waitlisted'] === $elmClass['Waitlisted']
            && (int)$dbClass['dropped'] === $elmClass['Dropped']
        ) {
            continue;
        }

        // Build change description
        $changes = [];
        if ((int)$dbClass['enrolled'] !== $elmEnrolled) {
            $changes[] = "Enrolled: {$dbClass['enrolled']} → {$elmEnrolled}";
        }
        if ((int)$dbClass['reserved_seats'] !== $elmClass['Reserved']) {
            $changes[] = "Reserved: {$dbClass['reserved_seats']} → {$elmClass['Reserved']}";
        }
        if ((int)$dbClass['pending_approval'] !== $elmClass['Pending']) {
            $changes[] = "Pending: {$dbClass['pending_approval']} → {$elmClass['Pending']}";
        }
        if ((int)$dbClass['waitlisted'] !== $elmClass['Waitlisted']) {
            $changes[] = "Waitlist: {$dbClass['waitlisted']} → {$elmClass['Waitlisted']}";
        }
        if ((int)$dbClass['dropped'] !== $elmClass['Dropped']) {
            $changes[] = "Dropped: {$dbClass['dropped']} → {$elmClass['Dropped']}";
        }

        $updateStmt->execute([
            $elmEnrolled,
            $elmClass['Reserved'],
            $elmClass['Pending'],
            $elmClass['Waitlisted'],
            $elmClass['Dropped'],
            $dbClass['class_id'],
        ]);

        $updatedCount++;
        $logLines[] = "Updated {$dbClass['course_name']} ({$elmClass['ItemCode']}): " . implode(', ', $changes);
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
$logContent .= "Classes in ELM export: " . count($classes) . "\n";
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
require_once __DIR__ . '/includes/enrolment_sync_service.php';
$exportMtime = @filemtime($csvPath);
$heartbeat = notifyEnrolmentSyncRun(
    $db,
    count($classes),
    $updatedCount,
    $exportMtime !== false ? date('Y-m-d H:i:s', $exportMtime) : null,
    date('Y-m-d H:i:s')
);
if ($heartbeat['heartbeat'] > 0) {
    echo "Heartbeat queued to Telemetry Monitoring.\n";
}
