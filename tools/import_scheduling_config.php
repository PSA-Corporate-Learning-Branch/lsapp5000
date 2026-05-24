<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Import/seed course_scheduling_config from JSON.
 *
 * Upserts the course scheduling config rows, mapping legacy free-text fields
 * to the normalized schema:
 *   - `frequency` (string) → scheduling_frequencies.id via slug match
 *     ("1x per month", "weekly", "every other week", ...) — unmatched => NULL
 *   - `who_schedules` (string) → NULL (names like "Jeff Price" or
 *     "Coordinator (Nicole)" don't reliably resolve to IDIRs; admins can
 *     re-set via the course.php scheduling tab)
 *   - `scheduling_notes` (string) → course_scheduling_notes row authored
 *     by the first super-user (resolved at script start). Idempotent:
 *     only inserted if no existing scheduling note exists for that course.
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

$db->sqliteCreateFunction('audit_actor', fn () => 'import', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    if ($oldJson === null || $newJson === null) {
        return null;
    }
    $old = json_decode($oldJson, true) ?? [];
    $new = json_decode($newJson, true) ?? [];
    $diff = [];
    foreach ($old as $k => $v) {
        $nv = $new[$k] ?? null;
        if ((string)($v ?? '') !== (string)($nv ?? '')) {
            $diff[$k] = ['old' => $v, 'new' => $nv];
        }
    }
    foreach ($new as $k => $v) {
        if (!array_key_exists($k, $old)) {
            $diff[$k] = ['old' => null, 'new' => $v];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

// Fail early if the schema hasn't been migrated.
$cols = [];
foreach ($db->query("PRAGMA table_info(course_scheduling_config)") as $r) {
    $cols[] = $r['name'];
}
if (!in_array('frequency_id', $cols, true)) {
    fwrite(STDERR, "course_scheduling_config is not migrated. Run tools/migrate_course_scheduling_config.php first.\n");
    exit(1);
}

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

// Preload frequency slug → id
$freqMap = [];
foreach ($db->query("SELECT id, slug FROM scheduling_frequencies") as $f) {
    $freqMap[$f['slug']] = (int)$f['id'];
}

/**
 * Map a free-text frequency string to a known scheduling_frequencies.slug.
 * Returns null when no mapping applies.
 */
function resolveFrequencySlug(string $freeText): ?string
{
    $t = strtolower($freeText);
    if ($t === '') {
        return null;
    }
    if (str_contains($t, 'bi-week') || str_contains($t, 'biweek') || str_contains($t, 'every other week') || str_contains($t, 'every 2 week')) {
        return 'biweekly';
    }
    if (str_contains($t, 'week')) {
        return 'weekly';
    }
    if (str_contains($t, '1x per month') || str_contains($t, 'once a month') || str_contains($t, 'monthly') || str_contains($t, 'per month')) {
        return 'monthly';
    }
    return null;
}

echo "Importing " . count($data) . " records...\n";

$configStmt = $db->prepare("
    INSERT INTO course_scheduling_config
        (course_id, frequency_id, webinar_platform, tech_support, facilitator_signup, updated_at)
    VALUES (?, ?, ?, ?, ?, datetime('now','localtime'))
    ON CONFLICT(course_id) DO UPDATE SET
        frequency_id       = excluded.frequency_id,
        webinar_platform   = excluded.webinar_platform,
        tech_support       = excluded.tech_support,
        facilitator_signup = excluded.facilitator_signup,
        updated_at         = excluded.updated_at
");
// Resolve an actor person_id for imported notes. Phase 4 made created_by_id
// NOT NULL, so we bind the first super-user at script start. If none exists,
// bail rather than violate the FK.
$importerId = (int)$db->query("SELECT id FROM people WHERE role_level = 2 ORDER BY id LIMIT 1")->fetchColumn();
if (!$importerId) {
    fwrite(STDERR, "No super-user (role_level=2) found in people; cannot attribute imported notes.\n");
    exit(1);
}
// Idempotent: skip seeding if the course already has any scheduling note.
$noteExistsStmt = $db->prepare("SELECT 1 FROM course_scheduling_notes WHERE course_id = ? LIMIT 1");
$noteInsertStmt = $db->prepare("INSERT INTO course_scheduling_notes (course_id, note, created_by_id) VALUES (?, ?, ?)");
$courseExistsStmt = $db->prepare("SELECT 1 FROM courses WHERE course_id = ?");

$imported = 0;
$notesAdded = 0;
$freqUnmatched = [];

foreach ($data as $row) {
    $courseId = $row['CourseID'] ?? '';
    if (!$courseId) {
        continue;
    }

    $courseExistsStmt->execute([$courseId]);
    if (!$courseExistsStmt->fetchColumn()) {
        echo "  SKIP: CourseID $courseId not found (" . ($row['course_ref'] ?? '?') . ")\n";
        continue;
    }

    // Map frequency free-text → id
    $freqText = trim((string)($row['frequency'] ?? ''));
    $slug = resolveFrequencySlug($freqText);
    $frequencyId = $slug !== null ? ($freqMap[$slug] ?? null) : null;
    if ($freqText !== '' && $slug === null) {
        $freqUnmatched[$courseId] = $freqText;
    }

    $configStmt->execute([
        $courseId,
        $frequencyId,
        sanitizeText((string)($row['webinar_platform'] ?? '')) ?: null,
        sanitizeText((string)($row['tech_support'] ?? '')) ?: null,
        sanitizeText((string)($row['facilitator_signup'] ?? '')) ?: null,
    ]);
    $imported++;

    // Seed scheduling notes from legacy scheduling_notes field, once.
    $noteText = sanitizeText((string)($row['scheduling_notes'] ?? ''));
    if ($noteText !== '') {
        $noteExistsStmt->execute([$courseId]);
        if (!$noteExistsStmt->fetchColumn()) {
            $noteInsertStmt->execute([$courseId, $noteText, $importerId]);
            $notesAdded++;
        }
    }

    echo "  OK: " . ($row['course_ref'] ?? $courseId)
        . ($slug ? " [freq: $slug]" : ($freqText !== '' ? " [freq: unmatched]" : ""))
        . "\n";
}

echo "Done. $imported configs imported, $notesAdded scheduling note(s) added.\n";

if ($freqUnmatched) {
    echo "\nUnmatched frequency strings (left NULL):\n";
    foreach ($freqUnmatched as $cid => $txt) {
        echo "  $cid: $txt\n";
    }
    echo "Add/adjust mappings in resolveFrequencySlug() or seed more slugs via scheduling/frequencies.php.\n";
}
