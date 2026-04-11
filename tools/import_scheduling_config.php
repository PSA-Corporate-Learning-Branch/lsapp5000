<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Import/seed course_scheduling_config from JSON.
 *
 * Creates the table if it doesn't exist, then upserts from
 * import-data/course_scheduling_config.json. Safe to re-run — existing
 * rows are updated, new rows are inserted.
 *
 * Run:  php tools/import_scheduling_config.php
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Register audit functions (table may have triggers in the future)
$db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $a, ?string $b): ?string {
    return null;
}, 2);

echo "Creating table if not exists...\n";

$db->exec("
CREATE TABLE IF NOT EXISTS course_scheduling_config (
    CourseID TEXT PRIMARY KEY,
    scheduling_notes TEXT,
    who_schedules TEXT,
    frequency TEXT,
    webinar_platform TEXT,
    tech_support TEXT,
    facilitator_signup TEXT,
    updated_at TEXT,
    FOREIGN KEY (CourseID) REFERENCES courses(CourseID)
)
");

$jsonPath = __DIR__ . '/../import-data/course_scheduling_config.json';
if (!file_exists($jsonPath)) {
    echo "Seed file not found: $jsonPath\n";
    exit(1);
}

$data = json_decode(file_get_contents($jsonPath), true);
if (!is_array($data)) {
    echo "Invalid JSON in seed file\n";
    exit(1);
}

echo "Importing " . count($data) . " records...\n";

$stmt = $db->prepare("
    INSERT OR REPLACE INTO course_scheduling_config
        (CourseID, scheduling_notes, who_schedules, frequency,
         webinar_platform, tech_support, facilitator_signup, updated_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, datetime('now', 'localtime'))
");

$imported = 0;
foreach ($data as $row) {
    $courseId = $row['CourseID'] ?? '';
    if (!$courseId) {
        continue;
    }

    // Verify the course exists
    $exists = $db->prepare("SELECT 1 FROM courses WHERE CourseID = ?");
    $exists->execute([$courseId]);
    if (!$exists->fetchColumn()) {
        echo "  SKIP: CourseID $courseId not found (" . ($row['course_ref'] ?? '?') . ")\n";
        continue;
    }

    $stmt->execute([
        $courseId,
        $row['scheduling_notes'] ?? null,
        $row['who_schedules'] ?? null,
        $row['frequency'] ?? null,
        $row['webinar_platform'] ?? null,
        $row['tech_support'] ?? null,
        $row['facilitator_signup'] ?? null,
    ]);
    echo "  OK: " . ($row['course_ref'] ?? $courseId) . "\n";
    $imported++;
}

echo "Done. $imported records imported.\n";
