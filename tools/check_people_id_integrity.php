<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Read-only diagnostic: do child rows still point at real people?
 *
 * people.id is a surrogate (INTEGER PRIMARY KEY AUTOINCREMENT) and ~27 tables
 * reference it. A table rebuild that re-inserts rows without preserving their
 * ids hands every person a new id and silently orphans every child row — FKs
 * do not catch this, because PRAGMA foreign_keys = ON only validates NEW
 * writes and never re-checks rows already on disk. Nothing at runtime reports
 * it either: a join to people simply returns nothing, so a facilitator quietly
 * disappears from a class rather than erroring.
 *
 * Dev showed exactly this in July 2026 — 4,568 of 9,171 classes_people rows
 * pointing at pre-rebuild ids, while courses_people was clean. This tells you
 * whether a given database has the same problem.
 *
 * Writes nothing. Opens read-only where the driver allows it.
 *
 * Usage:
 *   php tools/check_people_id_integrity.php
 *   php tools/check_people_id_integrity.php --db="D:\path\to\course_management.db"
 */

$options = getopt('', ['db:']);

$dbFile = $options['db'] ?? null;
if ($dbFile === null) {
    require_once __DIR__ . '/../includes/config.php';
    $dbFile = DATABASE_PATH;
    $source = 'config.php (DATABASE_PATH)';
} else {
    $source = '--db argument';
}

echo "People ID Integrity Check\n";
echo str_repeat('=', 70) . "\n";
echo "Database : $dbFile\n";
echo "Resolved from: $source\n";

if (!file_exists($dbFile)) {
    fwrite(STDERR, "\nERROR: no database at that path.\n");
    fwrite(STDERR, "If this is a web-server box, config may come from FastCGI env vars the\n");
    fwrite(STDERR, "CLI does not inherit. Re-run with --db=\"<full path to .db>\".\n");
    exit(1);
}

echo "Size     : " . number_format((int)filesize($dbFile)) . " bytes\n";
echo "Modified : " . date('Y-m-d H:i:s', (int)filemtime($dbFile)) . "\n\n";

// Read-only where supported; fall back to a normal open (we only ever SELECT).
try {
    $db = new PDO('sqlite:file:' . str_replace('\\', '/', $dbFile) . '?mode=ro');
} catch (\Throwable $e) {
    $db = new PDO('sqlite:' . $dbFile);
}
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// ── people ────────────────────────────────────────────────────────────

$people = $db->query("SELECT COUNT(*) c, MIN(id) lo, MAX(id) hi FROM people")->fetch(PDO::FETCH_ASSOC);
$seq = $db->query("SELECT seq FROM sqlite_sequence WHERE name = 'people'")->fetchColumn();

$count = (int)$people['c'];
$lo = (int)$people['lo'];
$hi = (int)$people['hi'];
$gaps = ($hi - $lo + 1) - $count;

echo "people\n";
echo "  rows            : $count\n";
echo "  id range        : $lo .. $hi\n";
echo "  gaps in range   : $gaps\n";
echo "  AUTOINCREMENT   : " . ($seq === false ? '(no sqlite_sequence row)' : $seq) . "\n";
if ($lo > 1) {
    echo "  NOTE: ids do not start at 1. Normal if early people were deleted;\n";
    echo "        suspicious if combined with orphans below.\n";
}
echo "\n";

// ── every table with an FK to people(id) ──────────────────────────────

$tables = $db->query("
    SELECT name FROM sqlite_master
    WHERE type = 'table' AND name NOT LIKE 'sqlite_%'
    ORDER BY name
")->fetchAll(PDO::FETCH_COLUMN);

$report = [];
foreach ($tables as $table) {
    foreach ($db->query("PRAGMA foreign_key_list(" . $db->quote($table) . ")")->fetchAll(PDO::FETCH_ASSOC) as $fk) {
        if (strcasecmp((string)$fk['table'], 'people') !== 0) {
            continue;
        }
        $col = $fk['from'];

        $total = (int)$db->query("SELECT COUNT(*) FROM \"$table\"")->fetchColumn();
        $orphans = (int)$db->query("
            SELECT COUNT(*) FROM \"$table\" t
            WHERE t.\"$col\" IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM people p WHERE p.id = t.\"$col\")
        ")->fetchColumn();

        $report[] = ['table' => $table, 'column' => $col, 'total' => $total, 'orphans' => $orphans];
    }
}

printf("%-32s %-18s %10s %10s\n", 'TABLE', 'COLUMN', 'ROWS', 'ORPHANED');
echo str_repeat('-', 74) . "\n";

$totalOrphans = 0;
foreach ($report as $r) {
    $totalOrphans += $r['orphans'];
    printf(
        "%-32s %-18s %10s %10s%s\n",
        $r['table'],
        $r['column'],
        number_format($r['total']),
        number_format($r['orphans']),
        $r['orphans'] > 0 ? '  <-- BROKEN' : ''
    );
}

echo str_repeat('-', 74) . "\n";
echo "Total orphaned references to people: " . number_format($totalOrphans) . "\n\n";

// ── verdict ───────────────────────────────────────────────────────────

if ($totalOrphans === 0) {
    echo "VERDICT: CLEAN. Every child row resolves to a real person.\n";
    exit(0);
}

echo "VERDICT: BROKEN — " . number_format($totalOrphans) . " row(s) reference a person who does not exist.\n\n";

// Is this a uniform id shift (the rebuild signature) or scattered rot?
//
// Counting how many orphans "resolve" at some offset is a trap: it only proves
// a row EXISTS at the target id, not that it is the right person. Any offset
// that lands every orphan inside the people id range scores 100%. So compute
// the full set of offsets consistent with the data instead — if more than one
// qualifies, the ids alone cannot tell you the mapping, whatever the score.
echo "Diagnosis\n";
echo "  people ids occupy [$lo..$hi]" . ($gaps === 0 ? ' with no gaps' : " with $gaps gap(s)") . ".\n\n";

foreach ($report as $r) {
    if ($r['orphans'] === 0) {
        continue;
    }
    ['table' => $table, 'column' => $col] = $r;

    $bounds = $db->query("
        SELECT MIN(t.\"$col\") lo, MAX(t.\"$col\") hi FROM \"$table\" t
        WHERE t.\"$col\" IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM people p WHERE p.id = t.\"$col\")
    ")->fetch(PDO::FETCH_ASSOC);
    $orphanLo = (int)$bounds['lo'];
    $orphanHi = (int)$bounds['hi'];

    // For orphan o to land on a real person, offset K must satisfy
    // lo <= o + K <= hi. Across every orphan that intersects to:
    $kMin = $lo - $orphanLo;
    $kMax = $hi - $orphanHi;

    echo "  $table.$col\n";
    echo "    orphans          : " . number_format($r['orphans']) . " of " . number_format($r['total']) . "\n";
    echo "    orphan id range  : $orphanLo .. $orphanHi\n";

    if ($kMax < $kMin) {
        echo "    -> NO single offset maps every orphan onto a person.\n";
        echo "       Not a uniform shift — scattered orphans, mixed causes.\n\n";
        continue;
    }

    $candidates = $kMax - $kMin + 1;
    if ($candidates === 1) {
        echo "    -> uniform shift, and only ONE offset (+$kMin) is consistent with\n";
        echo "       the data. Strong evidence a rebuild reassigned ids.\n";
        echo "       Still NOT proof: it shows the shift is arithmetically forced,\n";
        echo "       not that person o+$kMin is who that row originally meant.\n\n";
    } else {
        echo "    -> AMBIGUOUS: $candidates different offsets (+$kMin..+$kMax) all map\n";
        echo "       every orphan onto some real person. The ids cannot tell you\n";
        echo "       which is correct — any of them would score '100% resolved'.\n\n";
    }
}

echo "Nothing was modified. Send this whole output back for triage.\n";
echo "Do not apply an offset based on this report alone — a wrong mapping\n";
echo "reassigns real records to the wrong people and looks fixed.\n";
exit(2);
