<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * READ-ONLY diagnostic for a wedged content-inventory scan.
 *
 * Tells you whether a "Learning (Intranet)" run is wedging in the FINALIZE phase
 * (the per-source summary rebuild) or stalling on an oversized DIRECTORY mid-scan,
 * and surfaces the two data conditions that make finalize throw (the NULL/''
 * extension collision) or run long (total rows it must aggregate).
 *
 * Runs only SELECTs — makes no changes. Point it at the production
 * content_inventory.db (the DB the scanner uses).
 *
 *   php tools/diagnose_content_scan.php
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';

$db = getContentInventoryDb();

function h(string $t): void
{
    echo "\n=== $t ===\n";
}

// 1. Recent runs, all sources. phase + error_message + files_removed are the tells.
h('Recent scan_runs (latest 12)');
$rows = $db->query(
    "SELECT id, source, status, phase, started_at, last_progress_at, completed_at,
            files_scanned, files_removed, total_files, error_message
     FROM scan_runs ORDER BY id DESC LIMIT 12"
)->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $r) {
    printf(
        "#%-5d %-9s %-10s phase=%-11s scanned=%-8s removed=%-6s total=%-8s start=%s prog=%s\n         err=%s\n",
        $r['id'],
        $r['source'],
        $r['status'],
        (string)($r['phase'] ?? '-'),
        number_format((int)$r['files_scanned']),
        number_format((int)($r['files_removed'] ?? 0)),
        number_format((int)($r['total_files'] ?? 0)),
        $r['started_at'],
        (string)($r['last_progress_at'] ?? '-'),
        (string)($r['error_message'] ?? '-')
    );
}

// 2. Per-source file totals — how heavy the summary rebuild is per source.
h('files table size per source');
$tot = $db->query("SELECT source, COUNT(*) c, COALESCE(SUM(size_bytes),0) b FROM files GROUP BY source")->fetchAll(PDO::FETCH_ASSOC);
$grand = 0;
foreach ($tot as $t) {
    $grand += (int)$t['c'];
    printf("  %-12s %10s files\n", $t['source'], number_format((int)$t['c']));
}
printf("  %-12s %10s files\n", 'TOTAL', number_format($grand));

// 3. For every still-running run: is scanning done (=> finalize wedge) or is a
//    directory pending (=> possible oversized-dir stall)?
h('Worklist (scan_dirs) state for RUNNING runs');
$running = $db->query("SELECT id, source, phase, started_at, last_progress_at FROM scan_runs WHERE status='running' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
if (!$running) {
    echo "  (no running runs right now — inspect the abandoned rows above; phase survives abandon)\n";
}
$hasScanDirs = (bool)$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='scan_dirs'")->fetchColumn();
foreach ($running as $run) {
    $rid = (int)$run['id'];
    echo "  run #$rid (source={$run['source']}, phase=" . (string)($run['phase'] ?? '-') . ")\n";
    if (!$hasScanDirs) {
        echo "    scan_dirs table missing\n";
        continue;
    }
    $c = $db->prepare("SELECT COUNT(*) total, SUM(done) done, SUM(CASE WHEN error IS NOT NULL THEN 1 ELSE 0 END) errs, MAX(files_seen) maxseen FROM scan_dirs WHERE run_id=?");
    $c->execute([$rid]);
    $s = $c->fetch(PDO::FETCH_ASSOC);
    $pending = (int)$s['total'] - (int)$s['done'];
    printf(
        "    dirs: total=%d done=%d pending=%d errored=%d  largest-done-dir=%s files\n",
        (int)$s['total'],
        (int)$s['done'],
        $pending,
        (int)$s['errs'],
        number_format((int)$s['maxseen'])
    );
    if ($pending === 0) {
        echo "    >>> SCANNING COMPLETE, worklist drained. A run stuck here is WEDGED IN FINALIZE.\n";
    } else {
        $p = $db->prepare("SELECT directory FROM scan_dirs WHERE run_id=? AND done=0 ORDER BY id LIMIT 5");
        $p->execute([$rid]);
        echo "    next pending dirs:\n";
        foreach ($p->fetchAll(PDO::FETCH_COLUMN) as $d) {
            echo "      - $d\n";
        }
    }
}

// 3b. Extension-collision check: the summary_by_extension rebuild maps BOTH NULL
//     and '' extensions to '(none)'. If a source holds both, a naive GROUP BY on
//     the raw extension hits the (source, extension) PRIMARY KEY twice -> finalize
//     throws -> wedge. The fixed engine groups on the normalized key; the
//     migration backfills NULL -> '' so this reads clean afterwards.
h('Extension collision check: does any source hold BOTH NULL and empty extensions?');
$ext = $db->query("SELECT source, SUM(CASE WHEN extension IS NULL THEN 1 ELSE 0 END) null_ext, SUM(CASE WHEN extension='' THEN 1 ELSE 0 END) empty_ext FROM files GROUP BY source")->fetchAll(PDO::FETCH_ASSOC);
foreach ($ext as $e) {
    $collides = ((int)$e['null_ext'] > 0 && (int)$e['empty_ext'] > 0) ? '  <<< both present (legacy collision risk on old code)' : '';
    printf("  %-12s null_ext=%s empty_ext=%s%s\n", $e['source'], number_format((int)$e['null_ext']), number_format((int)$e['empty_ext']), $collides);
}

// 4. Biggest directories on disk (by row count) — an oversized single directory
//    is the intra-dir-resume failure mode; >~50k in one dir strains the 40s budget.
h('Top 10 directories by file count (oversized-dir check)');
$big = $db->query(
    "SELECT source, directory, COUNT(*) c FROM files GROUP BY source, directory ORDER BY c DESC LIMIT 10"
)->fetchAll(PDO::FETCH_ASSOC);
foreach ($big as $b) {
    printf("  %8s files  %-10s %s\n", number_format((int)$b['c']), $b['source'], $b['directory']);
}

echo "\nDone (read-only; no changes made).\n";
