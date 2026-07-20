<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * One-shot repair: close superseded legacy course-team rows (issue #280).
 *
 * The legacy CSV has no "ended" column — a role change is just a new row with
 * a later date, and legacy treats only the most recent row per (course, role)
 * as current. The importer used to insert every row with ended_at NULL, so
 * every former steward/developer rendered as active (80 courses showed two or
 * more "active" people in one role). The importer now computes ended_at
 * before insert; this migration applies the same rule to databases imported
 * before that fix.
 *
 * Rule: each open row's ended_at becomes the earliest strictly-later date in
 * its (course_id, role) group; the latest row stays active. Rows that already
 * carry an ended_at are untouched. Same-date rows never close each other.
 *
 * RUN THIS BEFORE CUTOVER ONLY. It assumes courses_people is legacy-imported
 * succession data. Once people add concurrent team members through the UI,
 * those are legitimate co-active assignments and this rule would wrongly
 * close the earlier ones. (Databases that keep re-importing nightly don't
 * strictly need it — the fixed importer produces the same result — but it
 * spares waiting for the next import.)
 *
 * Idempotent: a second run finds nothing left to close.
 *
 * Run once:  php tools/migrate_courses_people_close_succession.php
 *            php tools/migrate_courses_people_close_succession.php --dry-run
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

// The audit trigger on courses_people calls these; without them the UPDATE throws.
$db->sqliteCreateFunction('audit_actor', fn () => 'migration:close_succession', 0);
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

$supersededWhere = "
    ended_at IS NULL
    AND EXISTS (
        SELECT 1 FROM courses_people AS next
        WHERE next.course_id = courses_people.course_id
          AND next.role = courses_people.role
          AND next.date > courses_people.date
    )
";

echo "Close superseded course team rows — latest date per (course, role) stays active\n";
echo str_repeat('=', 70) . "\n";
echo $dryRun ? "[DRY RUN] nothing will be written\n\n" : "\n";

$toClose = (int)$db->query("SELECT COUNT(*) FROM courses_people WHERE $supersededWhere")->fetchColumn();
$multiActive = (int)$db->query("
    SELECT COUNT(*) FROM (
        SELECT 1 FROM courses_people WHERE ended_at IS NULL
        GROUP BY course_id, role HAVING COUNT(*) > 1
    )
")->fetchColumn();

echo "Superseded open rows to close: $toClose\n";
echo "Course roles with multiple active people (before): $multiActive\n";

if ($toClose === 0) {
    echo "Nothing to do.\n";
    exit(0);
}

if ($dryRun) {
    $preview = $db->query("
        SELECT cp.course_id, cp.role, p.idir, cp.date,
               (SELECT MIN(next.date) FROM courses_people AS next
                WHERE next.course_id = cp.course_id AND next.role = cp.role
                  AND next.date > cp.date) AS would_end_at
        FROM courses_people cp
        JOIN people p ON p.id = cp.person_id
        WHERE cp.ended_at IS NULL
          AND EXISTS (
            SELECT 1 FROM courses_people AS next
            WHERE next.course_id = cp.course_id AND next.role = cp.role
              AND next.date > cp.date
          )
        ORDER BY cp.course_id, cp.role, cp.date LIMIT 15
    ")->fetchAll();
    foreach ($preview as $row) {
        echo "  would close {$row['course_id']} {$row['role']} {$row['idir']} ({$row['date']} -> {$row['would_end_at']})\n";
    }
    if ($toClose > count($preview)) {
        echo "  ... and " . ($toClose - count($preview)) . " more\n";
    }
    exit(0);
}

$db->beginTransaction();
try {
    $closed = (int)$db->exec("
        UPDATE courses_people
        SET ended_at = (
            SELECT MIN(next.date) FROM courses_people AS next
            WHERE next.course_id = courses_people.course_id
              AND next.role = courses_people.role
              AND next.date > courses_people.date
        )
        WHERE $supersededWhere
    ");
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    throw $e;
}

$multiActiveAfter = (int)$db->query("
    SELECT COUNT(*) FROM (
        SELECT 1 FROM courses_people WHERE ended_at IS NULL
        GROUP BY course_id, role HAVING COUNT(*) > 1
    )
")->fetchColumn();

echo "Closed rows: $closed\n";
echo "Course roles with multiple active people (after): $multiActiveAfter\n";
echo "Done.\n";
