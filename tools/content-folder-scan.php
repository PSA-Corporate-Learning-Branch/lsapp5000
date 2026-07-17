<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

set_time_limit(0);
ini_set('memory_limit', '-1');

/**
 * Content Folder Scanner (thin dispatcher)
 *
 * Scans production content directories and stores file metadata in the content
 * inventory database. The scan is resumable and budgeted: each invocation
 * processes directories for up to --max-seconds, then exits cleanly. A
 * frequently-scheduled task re-invokes until the run completes, so a single
 * process never has to finish the whole ~300k-file tree before the host's
 * process timeout. All logic lives in includes/content_scan_service.php.
 *
 * Usage:
 *   php tools/content-folder-scan.php                       # Budgeted incremental pass (source=learning)
 *   php tools/content-folder-scan.php --source=public       # Scan the public/NonSSO folder
 *   php tools/content-folder-scan.php --full                # Force a fresh full pass now (bypasses daily gate)
 *   php tools/content-folder-scan.php --force               # Start/resume now, ignoring the daily gate
 *   php tools/content-folder-scan.php --loop                # Keep resuming until the run completes (manual)
 *   php tools/content-folder-scan.php --max-seconds=40      # Soft per-invocation time budget (default 40)
 *   php tools/content-folder-scan.php --hour=2              # Daily trigger hour for a fresh pass (default 2)
 *   php tools/content-folder-scan.php --stale-hours=3       # Abandon a wedged run older than N hours (default 3)
 *   php tools/content-folder-scan.php --scan-root=E:\path   # Override scan root
 *   php tools/content-folder-scan.php --batch=2000          # Commit every N files (default 1000)
 *   php tools/content-folder-scan.php --delay=100           # Milliseconds between directories
 *   php tools/content-folder-scan.php --prune-days=365      # Prune scan_changes older than N days (default 0 = keep forever)
 *   php tools/content-folder-scan.php --dry-run             # Preview file count/size without changes
 *
 * Scheduled via the unified task scheduler at a five-minute cadence; a fresh
 * full pass is gated to once per day (default 02:00) inside the scanner.
 *   php C:\path\to\lsapp5000\tools\content-folder-scan.php >> C:\path\to\storage\sync\logs\content-scan.log 2>&1
 */

$options = getopt('', [
    'full', 'force', 'loop', 'dry-run',
    'scan-root:', 'source:', 'batch:', 'delay:',
    'max-seconds:', 'hour:', 'stale-hours:', 'max-dirs:', 'prune-days:',
]);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/content_inventory_db.php';
require_once __DIR__ . '/../includes/content_scan_service.php';

$source = $options['source'] ?? 'learning';
$sourceConfig = getContentInventorySource($source);
if ($sourceConfig === null) {
    echo "ERROR: Unknown source '$source'. Valid sources: " . implode(', ', getContentInventorySourceKeys()) . "\n";
    exit(1);
}

$scanRoot = $options['scan-root'] ?? ($sourceConfig['scan_root'] ?? '');
if ($scanRoot === '') {
    echo "ERROR: No scan root configured for source '$source'.\n";
    echo "       Set it in config.local.php or use --scan-root=PATH\n";
    exit(1);
}
if (!is_dir($scanRoot)) {
    echo "ERROR: Scan root does not exist: $scanRoot\n";
    exit(1);
}

$dryRun = isset($options['dry-run']);
$loop   = isset($options['loop']);

$scanConfig = [
    'source'      => $source,
    'scan_root'   => $scanRoot,
    'scan_type'   => isset($options['full']) ? 'full' : 'incremental',
    'force'       => isset($options['full']) || isset($options['force']),
    'dry_run'     => $dryRun,
    'max_seconds' => isset($options['max-seconds']) ? (int)$options['max-seconds'] : 40,
    'daily_hour'  => isset($options['hour']) ? (int)$options['hour'] : 2,
    'stale_hours' => isset($options['stale-hours']) ? (int)$options['stale-hours'] : 3,
    'batch'       => isset($options['batch']) ? (int)$options['batch'] : 1000,
    'delay_ms'    => isset($options['delay']) ? (int)$options['delay'] : 0,
    'max_dirs'    => isset($options['max-dirs']) ? (int)$options['max-dirs'] : null,
    'prune_days'  => isset($options['prune-days']) ? (int)$options['prune-days'] : 0,
    'logger'      => static function (string $line): void {
        echo $line;
    },
];

$contentDb = getContentInventoryDb();

$timestamp = date('Y-m-d H:i:s');
echo "=== Content Folder Scan — $timestamp ===\n";
echo "Source: $source | Root: $scanRoot\n";
echo 'Mode: ' . ($dryRun ? 'DRY RUN' : ($loop ? 'loop until complete' : 'budgeted (' . $scanConfig['max_seconds'] . 's)')) . "\n\n";

/**
 * Human-readable one-line report for a runOnce result.
 */
$report = static function (array $res): void {
    $action = $res['action'] ?? 'unknown';
    if ($action === 'dry_run') {
        echo sprintf(
            "DRY RUN: %s files, %s (no changes written)%s\n",
            number_format($res['scanned'] ?? 0),
            contentScanFormatSizeHuman((int)($res['total_size_bytes'] ?? 0)),
            ($res['error'] ?? null) ? " — ERROR: {$res['error']}" : ''
        );
        return;
    }
    if ($action === 'noop') {
        echo "No scan due and none in progress.\n";
        return;
    }
    $t = $res['run_totals'] ?? [];
    echo sprintf(
        "%s (run #%d, phase=%s): scanned=%s added=%s updated=%s removed=%s\n",
        strtoupper($action),
        $res['run_id'] ?? 0,
        $res['phase'] ?? '?',
        number_format((int)($t['files_scanned'] ?? 0)),
        number_format((int)($t['files_added'] ?? 0)),
        number_format((int)($t['files_updated'] ?? 0)),
        number_format((int)($t['files_removed'] ?? 0))
    );
    if (!empty($res['message'])) {
        echo '  ' . $res['message'] . "\n";
    }
    if (!empty($res['finalize']['error'])) {
        echo '  WARNING: finalize failed (will retry next run): ' . $res['finalize']['error'] . "\n";
    }
};

$exitCode = 0;
$guard = 0;
do {
    $result = contentScanRunOnce($contentDb, $scanConfig);
    $report($result);

    $action = $result['action'] ?? 'unknown';
    // In loop mode keep resuming the in-progress run until it finishes. After the
    // first pass, drop force/full so we RESUME the run we started rather than
    // abandoning and restarting it each iteration.
    $scanConfig['force'] = false;
    $scanConfig['scan_type'] = 'incremental';
    $keepGoing = $loop && !in_array($action, ['completed', 'noop', 'dry_run'], true) && ++$guard < 10000;

    if (($result['error'] ?? null) && $action === 'dry_run') {
        $exitCode = 1;
    }
} while ($keepGoing);

// Notify-and-stamp sweep for completed-but-unnotified runs (#282). Deliberately
// decoupled from this invocation's own run: the standalone scanner also
// completes runs but cannot email (it has no access to includes/), so this
// driver notifies for whatever finished, from either driver. A failure here
// must never fail the scan — the run stays unstamped and is retried next time.
if (!$dryRun) {
    try {
        require_once __DIR__ . '/../includes/content_inventory_service.php';

        $mainDb = new PDO('sqlite:' . DATABASE_PATH);
        $mainDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $mainDb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $mainDb->exec('PRAGMA busy_timeout = 5000');
        // email_templates carries audit triggers (fired by the email service's
        // template self-repair) — register the functions they call.
        $mainDb->sqliteCreateFunction('audit_actor', fn () => 'content-folder-scan', 0);
        $mainDb->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
        $mainDb->sqliteCreateFunction('audit_diff', fn (?string $oldJson, ?string $newJson): ?string => null, 2);

        $labels = [];
        foreach (getContentInventorySourceKeys() as $key) {
            $labels[$key] = getContentInventorySource($key)['label'] ?? $key;
        }
        foreach (contentScanNotifyPendingRuns($contentDb, $mainDb, $labels) as $outcome) {
            echo sprintf("Change notification: run #%d (%s) -> %s\n", $outcome['run_id'], $outcome['source'], $outcome['status']);
        }
    } catch (Throwable $e) {
        echo "WARNING: change notification sweep failed: {$e->getMessage()}\n";
    }
}

echo "\nDone.\n";
exit($exitCode);
