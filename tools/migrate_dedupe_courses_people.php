<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: one active assignment per (course, person, role).
 *
 * courses_people is keyed PRIMARY KEY (course_id, person_id, role, date), so
 * `date` participates in identity — re-adding someone already on a team does
 * not conflict, it inserts a second row. Nothing prevented two concurrently
 * active rows for the same person in the same role, and course.php reads the
 * team with no DISTINCT, so the duplicate renders the person twice on the
 * course page and is counted twice for required-role warnings.
 *
 * Prod carried 11 such groups (2026-07-15): an original row dated 2024-04-09 or
 * 2024-05-09 (import batches) plus a later re-add.
 *
 * Resolution, per the product decision: THE LATEST DATE WINS. The re-add is
 * the more recent statement of intent, and `date` is what the course page
 * sorts and displays.
 *
 * The new index is on (course_id, person_id, role), NOT the existing
 * idx_courses_people_active — that one is (course_id, role) and making it
 * unique would cap each course role at one person, which would reject the 80
 * courses that already share a role between two people. `role` is in the key
 * because one person can hold several roles on a course.
 *
 * Partial on `ended_at IS NULL`, so a retired row leaves the index entirely:
 * steward -> retire -> return years later keeps every stint and is unaffected.
 * Only concurrent duplicates are rejected.
 *
 * Deletes are recorded by the existing audit_courses_people_del trigger.
 *
 * Idempotent. Refuses if a duplicate would survive the dedup.
 *
 * Run once:  php tools/migrate_dedupe_courses_people.php
 *            php tools/migrate_dedupe_courses_people.php --dry-run
 */

require_once __DIR__ . '/../includes/config.php';

$options = getopt('', ['dry-run', 'db:']);
$dryRun = isset($options['dry-run']);
$dbFile = $options['db'] ?? DATABASE_PATH;

if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

// The audit trigger on courses_people calls these; without them the DELETEs throw.
$db->sqliteCreateFunction('audit_actor', fn () => 'migration:dedupe_courses_people', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $o, ?string $n): ?string {
    if ($o === null || $n === null) {
        return null;
    }
    $old = json_decode($o, true) ?? [];
    $new = json_decode($n, true) ?? [];
    $diff = [];
    foreach ($old as $k => $v) {
        if ((string)($v ?? '') !== (string)($new[$k] ?? '')) {
            $diff[$k] = ['old' => $v, 'new' => $new[$k] ?? null];
        }
    }
    foreach ($new as $k => $v) {
        if (!array_key_exists($k, $old)) {
            $diff[$k] = ['old' => null, 'new' => $v];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

$indexExists = static fn (PDO $db, string $name): bool => (bool)$db->query(
    "SELECT 1 FROM sqlite_master WHERE type='index' AND name = " . $db->quote($name)
)->fetchColumn();

if ($indexExists($db, 'idx_courses_people_one_active') && $indexExists($db, 'idx_classes_people_one_active')) {
    echo "Unique active-assignment indexes already present; nothing to do.\n";
    exit(0);
}

echo "Dedupe course/class team assignments — latest date wins\n";
echo str_repeat('=', 70) . "\n";
echo $dryRun ? "[DRY RUN] nothing will be written\n\n" : "\n";

$plan = [
    'courses_people' => ['own' => 'course_id', 'index' => 'idx_courses_people_one_active'],
    'classes_people' => ['own' => 'class_id',  'index' => 'idx_classes_people_one_active'],
];

$db->beginTransaction();

try {
    foreach ($plan as $table => $meta) {
        $own = $meta['own'];

        // Everything except the newest row in each active group. Ties on date
        // fall back to rowid so the choice is deterministic, not arbitrary.
        $doomed = $db->query("
            WITH ranked AS (
                SELECT rowid AS rid, $own, person_id, role, date,
                       ROW_NUMBER() OVER (
                           PARTITION BY $own, person_id, role
                           ORDER BY date DESC, rowid DESC
                       ) AS rn
                FROM $table
                WHERE ended_at IS NULL
            )
            SELECT rid, $own AS parent_id, person_id, role, date FROM ranked WHERE rn > 1
        ")->fetchAll();

        echo "$table: " . count($doomed) . " superseded row(s)\n";
        foreach ($doomed as $d) {
            echo "  - {$d['parent_id']}  person {$d['person_id']}  {$d['role']}  date {$d['date']}\n";
        }

        if ($doomed && !$dryRun) {
            $del = $db->prepare("DELETE FROM $table WHERE rowid = ?");
            foreach ($doomed as $d) {
                $del->execute([$d['rid']]);
            }
        }

        // Prove the table is clean before constraining it — a failed CREATE
        // UNIQUE INDEX mid-migration is a worse place to find out.
        $left = (int)$db->query("
            SELECT COUNT(*) FROM (
                SELECT 1 FROM $table WHERE ended_at IS NULL
                GROUP BY $own, person_id, role HAVING COUNT(*) > 1
            )
        ")->fetchColumn();

        if ($left > 0 && !$dryRun) {
            throw new RuntimeException("$table still has $left duplicate group(s) after dedupe");
        }

        if (!$dryRun && !$indexExists($db, $meta['index'])) {
            $db->exec("CREATE UNIQUE INDEX {$meta['index']} ON $table($own, person_id, role) WHERE ended_at IS NULL");
            echo "  created {$meta['index']}\n";
        }
        echo "\n";
    }

    if ($dryRun) {
        $db->rollBack();
        echo "[DRY RUN] rolled back. Re-run without --dry-run to apply.\n";
        exit(0);
    }

    $db->commit();
    echo "Done. Retire/return history is untouched — the indexes are partial on\n";
    echo "ended_at IS NULL, so only concurrent duplicates are constrained.\n";
} catch (\Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    fwrite(STDERR, "Database unchanged.\n");
    exit(1);
}
