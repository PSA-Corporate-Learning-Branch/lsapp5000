<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: normalize legacy class/course time strings to canonical 24h "HH:MM".
 *
 * classes.start_time/end_time and courses.start_time/end_time hold messy
 * free-text from the legacy import: unpadded hours ("9:00"), 12-hour AM/PM
 * ("10:00AM", "8:30 am"), and — most importantly — bare afternoon times written
 * as low 24h ("04:30" meaning 16:30, "1:00" meaning 13:00). This rewrites them
 * in place via parseClassTime() so every consumer (the iCal feed, class.php,
 * course.php, open access) shows correct, consistent times.
 *
 * classes.times (a denormalized "start - end" display string) is regenerated to
 * match. Junk ("N/A") and otherwise-unparseable values become NULL — a handful
 * of rows; the feed renders those as all-day.
 *
 * Only rows whose values actually change are written, so already-clean rows
 * generate no audit churn. Idempotent — re-running is a no-op.
 *
 * Usage:
 *   php tools/migrate_normalize_class_times.php --dry-run   # preview, no writes
 *   php tools/migrate_normalize_class_times.php             # apply
 */

require_once __DIR__ . '/../includes/db_connection.php';
/** @var PDO $db */

$dryRun = in_array('--dry-run', $argv, true);

echo $dryRun
    ? "DRY RUN — no changes will be written.\n\n"
    : "Normalizing class/course times...\n\n";

/**
 * Read a column value as ?string (PDO TEXT columns come back string|null).
 *
 * @param array<string, mixed> $row
 */
function timeColValue(array $row, string $col): ?string
{
    return isset($row[$col]) ? (string)$row[$col] : null;
}

/** Compare two nullable strings, treating NULL and '' as equivalent "no value". */
function timeValuesEqual(?string $a, ?string $b): bool
{
    return (string)$a === (string)$b;
}

/** Human-readable rendering of a stored value for the transformation summary. */
function timeDisplayValue(?string $v): string
{
    if ($v === null) {
        return '<NULL>';
    }
    if ($v === '') {
        return '<empty>';
    }
    return $v;
}

/** Grouping key for a distinct "column: 'old' => 'new'" transformation. */
function timeMapKey(string $col, ?string $old, ?string $new): string
{
    return $col . ": '" . timeDisplayValue($old) . "' => '" . timeDisplayValue($new) . "'";
}

/**
 * Detect a column's presence (courses has no `times` column; classes does).
 */
function tableHasColumn(PDO $db, string $table, string $col): bool
{
    foreach ($db->query("PRAGMA table_info(" . $table . ")")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if (strcasecmp((string)$c['name'], $col) === 0) {
            return true;
        }
    }
    return false;
}

/**
 * Normalize the time columns of one table.
 *
 * @return array{changed:int, scanned:int, maps:array<string,int>}
 */
function normalizeTimeTable(PDO $db, string $table, string $idCol, bool $hasTimes, bool $dryRun): array
{
    $maps = [];
    $changed = 0;
    $scanned = 0;

    $cols = $hasTimes ? 'start_time, end_time, times' : 'start_time, end_time';
    $rows = $db->query("SELECT $idCol AS id, $cols FROM $table")->fetchAll(PDO::FETCH_ASSOC);

    $upd = $db->prepare($hasTimes
        ? "UPDATE $table SET start_time = :st, end_time = :et, times = :tm WHERE $idCol = :id"
        : "UPDATE $table SET start_time = :st, end_time = :et WHERE $idCol = :id");

    foreach ($rows as $row) {
        $scanned++;
        $oldStart = timeColValue($row, 'start_time');
        $oldEnd = timeColValue($row, 'end_time');
        $newStart = parseClassTime($oldStart);
        $newEnd = parseClassTime($oldEnd);

        $rowChanged = false;
        if (!timeValuesEqual($oldStart, $newStart)) {
            $rowChanged = true;
            $k = timeMapKey('start_time', $oldStart, $newStart);
            $maps[$k] = ($maps[$k] ?? 0) + 1;
        }
        if (!timeValuesEqual($oldEnd, $newEnd)) {
            $rowChanged = true;
            $k = timeMapKey('end_time', $oldEnd, $newEnd);
            $maps[$k] = ($maps[$k] ?? 0) + 1;
        }

        $newTimes = null;
        if ($hasTimes) {
            $oldTimes = timeColValue($row, 'times');
            $newTimes = ($newStart !== null && $newEnd !== null) ? "$newStart - $newEnd" : null;
            if (!timeValuesEqual($oldTimes, $newTimes)) {
                $rowChanged = true;
                $k = timeMapKey('times', $oldTimes, $newTimes);
                $maps[$k] = ($maps[$k] ?? 0) + 1;
            }
        }

        if (!$rowChanged) {
            continue;
        }
        $changed++;

        if (!$dryRun) {
            $params = [':st' => $newStart, ':et' => $newEnd, ':id' => $row['id']];
            if ($hasTimes) {
                $params[':tm'] = $newTimes;
            }
            $upd->execute($params);
        }
    }

    return ['changed' => $changed, 'scanned' => $scanned, 'maps' => $maps];
}

$tables = [
    ['classes', 'class_id'],
    ['courses', 'course_id'],
];

if (!$dryRun) {
    $db->beginTransaction();
}

$allMaps = [];
$totalChanged = 0;
foreach ($tables as [$table, $idCol]) {
    $res = normalizeTimeTable($db, $table, $idCol, tableHasColumn($db, $table, 'times'), $dryRun);
    echo sprintf(
        "%-8s: %d of %d rows %s\n",
        $table,
        $res['changed'],
        $res['scanned'],
        $dryRun ? 'would change' : 'changed'
    );
    foreach ($res['maps'] as $k => $n) {
        $allMaps[$table . '.' . $k] = $n;
    }
    $totalChanged += $res['changed'];
}

if (!$dryRun) {
    $db->commit();
}

if ($allMaps) {
    echo "\nDistinct transformations:\n";
    ksort($allMaps);
    foreach ($allMaps as $k => $n) {
        echo sprintf("  %s  (x%d)\n", $k, $n);
    }
}

echo sprintf("\n%s %d row(s).\n", $dryRun ? 'Would change' : 'Changed', $totalChanged);
if ($dryRun) {
    echo "Re-run without --dry-run to apply.\n";
}
