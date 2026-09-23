<?php

/**
 * Front-end analytics engine (#424).
 *
 * Turns IIS W3C access-log lines (and, later, beacon lines recorded in those
 * same logs) into `hits` rows in the analytics database, attributes each hit
 * to a course by longest path-prefix match, and answers the aggregate queries
 * the course "Front-end Stats" tab and the analytics/ sub-app render.
 *
 * Design: docs/development/analytics-design.md. The load-bearing privacy rule
 * is enforced here: the plaintext username read from a log line is used to
 * derive an HMAC visitor key and, for authenticated sources, parked in
 * `visitors.idir_pending` for the demographic resolver — it is never written to
 * `hits`, and `cs(Cookie)` / `c-ip` never leave the parser at all.
 *
 * Layers (top to bottom), pure unless they take a PDO:
 *   - analyticsParseFieldsDirective / analyticsParseLogLine  — W3C format
 *   - analyticsNormalizePath / analyticsClassifyPath / analyticsIsBot / analyticsVisitorKey
 *   - analyticsBuildHit                                     — one log row → hit or drop reason
 *   - analyticsCompileRules / analyticsAttribute            — hit → course_id
 *   - analyticsUrlToHostPrefix / analyticsDeriveCoursePathRules — course fields → auto rules
 *   - analyticsIngestRunOnce                                — budgeted, resumable runner
 *   - analyticsCourse* / analyticsOverview* / analyticsTopPages …  — read side
 */

// config.php auto-loads helpers.php, which is where coursePublishSlug() lives —
// the single source of truth for where a published course site lands, so the
// auto:published rule cannot drift from the publisher again.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/analytics_lifecycle.php';

// How long after a month ends we still treat it as possibly filling, before
// freezing it regardless. Bounds the freeze-eligibility wait so a dormant
// source can never stall de-identification indefinitely.
if (!defined('ANALYTICS_FREEZE_GRACE_DAYS')) {
    define('ANALYTICS_FREEZE_GRACE_DAYS', 7);
}

// ---------------------------------------------------------------------------
// Schema
// ---------------------------------------------------------------------------

/**
 * Create the analytics tables if missing. Idempotent; safe on every connect.
 */
function analyticsEnsureSchema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS hits (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        source TEXT NOT NULL,
        via TEXT NOT NULL DEFAULT 'log' CHECK(via IN ('log', 'beacon')),
        ts_utc TEXT NOT NULL,
        date_local TEXT NOT NULL,
        host TEXT NOT NULL,
        path TEXT NOT NULL,
        hit_type TEXT NOT NULL CHECK(hit_type IN ('page', 'download')),
        status INTEGER NOT NULL,
        title TEXT,
        referrer_host TEXT,
        referrer_path TEXT,
        site_key TEXT,
        course_id TEXT,
        visitor_key TEXT,
        ministry TEXT,
        division TEXT,
        branch TEXT,
        ua_browser TEXT,
        ua_os TEXT,
        ua_device TEXT
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hits_course_date ON hits(course_id, date_local)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hits_date_source ON hits(date_local, source)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hits_host_path_date ON hits(host, path, date_local)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hits_visitor ON hits(visitor_key)");

    $db->exec("CREATE TABLE IF NOT EXISTS visitors (
        visitor_key TEXT PRIMARY KEY,
        idir_pending TEXT,
        idir_pending_since TEXT,
        ministry TEXT,
        division TEXT,
        branch TEXT,
        classification TEXT,
        empl_status TEXT,
        resolved_at TEXT,
        resolve_attempts INTEGER NOT NULL DEFAULT 0,
        last_error TEXT,
        first_seen TEXT NOT NULL,
        last_seen TEXT NOT NULL
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_visitors_pending ON visitors(idir_pending) WHERE idir_pending IS NOT NULL");
    // Phase 2 column on a Phase 1 database.
    analyticsEnsureColumn($db, 'visitors', 'idir_pending_since', 'TEXT');

    // Period rollups: unique-visitor counts computed while hits are still
    // identifiable, so the numbers survive de-identification. Month rollups per
    // site/source/course/page/ministry; day rollups per site/source/course.
    $db->exec("CREATE TABLE IF NOT EXISTS rollups (
        period_type TEXT NOT NULL CHECK(period_type IN ('day', 'month')),
        period_key TEXT NOT NULL,
        scope_type TEXT NOT NULL CHECK(scope_type IN ('site', 'source', 'course', 'page', 'ministry')),
        scope_key TEXT NOT NULL,
        hits INTEGER NOT NULL DEFAULT 0,
        page_hits INTEGER NOT NULL DEFAULT 0,
        download_hits INTEGER NOT NULL DEFAULT 0,
        visitors INTEGER NOT NULL DEFAULT 0,
        computed_at TEXT NOT NULL,
        PRIMARY KEY (period_type, period_key, scope_type, scope_key)
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_rollups_scope ON rollups(scope_type, scope_key, period_type, period_key)");

    // Background job history (resolver, maintenance): one row per run.
    $db->exec("CREATE TABLE IF NOT EXISTS job_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        job TEXT NOT NULL,
        ran_at TEXT NOT NULL,
        summary_json TEXT
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_job_runs_job ON job_runs(job, id)");

    $db->exec("CREATE TABLE IF NOT EXISTS course_paths (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        course_id TEXT NOT NULL,
        host TEXT NOT NULL,
        path_prefix TEXT NOT NULL,
        origin TEXT NOT NULL DEFAULT 'manual',
        created_by_id INTEGER,
        created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        UNIQUE(host, path_prefix, course_id)
    )");
    analyticsEnsureColumn($db, 'course_paths', 'match_type', "TEXT NOT NULL DEFAULT 'prefix'");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_course_paths_course ON course_paths(course_id)");

    $db->exec("CREATE TABLE IF NOT EXISTS log_files (
        source TEXT NOT NULL,
        filename TEXT NOT NULL,
        byte_offset INTEGER NOT NULL DEFAULT 0,
        size_seen INTEGER NOT NULL DEFAULT 0,
        fields_json TEXT,
        last_ts TEXT,
        completed_at TEXT,
        updated_at TEXT,
        PRIMARY KEY (source, filename)
    )");
    // 'too_old' marks a file closed out WITHOUT being read, so widening
    // --ignore-before can reopen it. A file read to the end stays closed.
    analyticsEnsureColumn($db, 'log_files', 'skip_reason', 'TEXT');
    analyticsMigrateLogFilesKey($db);

    $db->exec("CREATE TABLE IF NOT EXISTS ingest_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        started_at TEXT NOT NULL,
        finished_at TEXT,
        source TEXT NOT NULL,
        lines_read INTEGER NOT NULL DEFAULT 0,
        hits_stored INTEGER NOT NULL DEFAULT 0,
        dropped_status INTEGER NOT NULL DEFAULT 0,
        dropped_method INTEGER NOT NULL DEFAULT 0,
        dropped_asset INTEGER NOT NULL DEFAULT 0,
        dropped_bot INTEGER NOT NULL DEFAULT 0,
        dropped_ignored INTEGER NOT NULL DEFAULT 0,
        dropped_beacon INTEGER NOT NULL DEFAULT 0,
        dropped_malformed INTEGER NOT NULL DEFAULT 0,
        partial_206 INTEGER NOT NULL DEFAULT 0,
        files_touched INTEGER NOT NULL DEFAULT 0,
        budget_exhausted INTEGER NOT NULL DEFAULT 0,
        error TEXT
    )");

    analyticsEnsureColumn($db, 'ingest_runs', 'log_dir', 'TEXT');

    // Per-month freeze state. A month's `visitors` figures stop being
    // recomputable the moment its keys are destroyed, so "is this month
    // frozen?" must be a fact recorded about the data — never re-derived from
    // whatever the horizon setting happens to say today, which would let a
    // settings change resurrect and overwrite unrecoverable history.
    //   max_hit_id      the hits.id watermark the rollup was computed from, so
    //                   a row that arrived later is never stripped before it
    //                   has been counted
    //   deidentified_at set the first time any key in the month is destroyed
    //   stale_reason    set by re-attribution; cleared when acted on
    $db->exec("CREATE TABLE IF NOT EXISTS month_state (
        period_key TEXT PRIMARY KEY,
        rolled_at TEXT,
        max_hit_id INTEGER NOT NULL DEFAULT 0,
        deidentified_at TEXT,
        stale_reason TEXT
    )");
    // 0 = this figure could not be recomputed after the data behind it changed.
    // Rendered as "unknown", never as a number we know to be wrong.
    analyticsEnsureColumn($db, 'rollups', 'visitors_known', 'INTEGER NOT NULL DEFAULT 1');

    analyticsEnsureLifecycleSchema($db);
    analyticsBackfillMonthState($db);
}

/**
 * Bring `log_files` onto a per-directory key.
 *
 * The cursor was keyed (source, filename), so repointing a source's log_dir at
 * a folder using the same daily filenames made every file look already-read:
 * the historical window was silently skipped while new dailies ingested
 * normally, so the source looked healthy. Keying on the directory as well
 * fixes that, and also makes repointing reversible instead of re-reading (and
 * duplicating) whatever the other directory already yielded.
 *
 * Existing cursors are stamped with their source's CURRENTLY configured
 * directory — which is by definition the directory they were read from. Losing
 * that association would reset every cursor to zero and re-ingest every log,
 * and `hits` has no unique constraint to catch the duplicates.
 *
 * @param array<string, string>|null $dirs source key => log_dir, for callers
 *        running against injected sources rather than the configured ones.
 */
function analyticsMigrateLogFilesKey(PDO $db, ?array $dirs = null): void
{
    // Self-contained: a table predating skip_reason must still migrate.
    analyticsEnsureColumn($db, 'log_files', 'skip_reason', 'TEXT');

    $info = $db->query('PRAGMA table_info("log_files")')->fetchAll(PDO::FETCH_ASSOC);
    $pk = [];
    foreach ($info as $c) {
        if ((int)$c['pk'] > 0) {
            $pk[(int)$c['pk']] = (string)$c['name'];
        }
    }
    if (in_array('log_dir', $pk, true)) {
        return; // already migrated
    }

    if ($dirs === null) {
        $dirs = [];
        foreach (analyticsLogSources() as $key => $src) {
            $dirs[(string)$key] = rtrim((string)$src['log_dir'], '/\\');
        }
    }

    $db->exec("CREATE TABLE log_files_new (
        source TEXT NOT NULL,
        log_dir TEXT NOT NULL DEFAULT '',
        filename TEXT NOT NULL,
        byte_offset INTEGER NOT NULL DEFAULT 0,
        size_seen INTEGER NOT NULL DEFAULT 0,
        fields_json TEXT,
        last_ts TEXT,
        completed_at TEXT,
        updated_at TEXT,
        skip_reason TEXT,
        PRIMARY KEY (source, log_dir, filename)
    )");
    $rows = $db->query("SELECT source, filename, byte_offset, size_seen, fields_json, last_ts, completed_at, updated_at, skip_reason FROM log_files")->fetchAll(PDO::FETCH_ASSOC);
    $ins = $db->prepare("INSERT OR REPLACE INTO log_files_new (source, log_dir, filename, byte_offset, size_seen, fields_json, last_ts, completed_at, updated_at, skip_reason)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    foreach ($rows as $r) {
        $ins->execute([$r['source'], $dirs[(string)$r['source']] ?? '', $r['filename'], (int)$r['byte_offset'], (int)$r['size_seen'],
            $r['fields_json'], $r['last_ts'], $r['completed_at'], $r['updated_at'], $r['skip_reason'] ?? null]);
    }
    $db->exec("DROP TABLE log_files");
    $db->exec("ALTER TABLE log_files_new RENAME TO log_files");
}

/**
 * Reconstruct `month_state` for a database that rolled months up before the
 * table existed. Without this, every historical month would look recomputable
 * on the next maintenance pass — and would be rewritten from destroyed keys to
 * zero.
 *
 * The freeze fact is recoverable from the data alone: a month is frozen iff its
 * stored unique count EXCEEDS what can still be recounted from its hits.
 * Destroying keys can only lower a COUNT(DISTINCT visitor_key), so a stored
 * figure larger than today's recount is proof that keys are gone; equality is
 * proof that none are.
 *
 * Note the tempting wrong test: "the month has a hit with a NULL key". Hits
 * from an unauthenticated source (the public NonSSO host) are never keyed in
 * the first place, so that would mark every public-traffic month frozen and
 * freeze months that are perfectly safe to recompute.
 *
 * Idempotent, and never overwrites state that is already recorded.
 */
function analyticsBackfillMonthState(PDO $db): void
{
    $rolled = $db->query("SELECT period_key, MAX(computed_at) AS computed_at FROM rollups WHERE period_type = 'month' AND scope_type = 'site' GROUP BY period_key")->fetchAll(PDO::FETCH_ASSOC);
    if ($rolled === []) {
        return;
    }
    $seen = $db->query("SELECT period_key FROM month_state");
    $known = array_fill_keys(array_map('strval', $seen->fetchAll(PDO::FETCH_COLUMN)), true);
    $ins = $db->prepare("INSERT INTO month_state (period_key, rolled_at, max_hit_id, deidentified_at) VALUES (?, ?, ?, ?)");
    $probe = $db->prepare("SELECT COALESCE(MAX(id), 0) AS max_id, COUNT(DISTINCT visitor_key) AS recountable FROM hits WHERE substr(date_local, 1, 7) = ?");
    $stored = $db->prepare("SELECT COALESCE(MAX(visitors), 0) FROM rollups WHERE period_type = 'month' AND scope_type = 'site' AND period_key = ?");
    foreach ($rolled as $row) {
        $m = (string)$row['period_key'];
        if (isset($known[$m])) {
            continue;
        }
        $probe->execute([$m]);
        $p = $probe->fetch(PDO::FETCH_ASSOC) ?: ['max_id' => 0, 'recountable' => 0];
        $stored->execute([$m]);
        $lost = (int)$stored->fetchColumn() > (int)$p['recountable'];
        $ins->execute([$m, $row['computed_at'], (int)$p['max_id'], $lost ? (string)$row['computed_at'] : null]);
    }
}

/**
 * Per-month freeze state, keyed by 'YYYY-MM'.
 *
 * @return array<string, array{rolled_at: ?string, max_hit_id: int, deidentified_at: ?string, stale_reason: ?string}>
 */
function analyticsMonthStateMap(PDO $db): array
{
    $out = [];
    $st = $db->query("SELECT period_key, rolled_at, max_hit_id, deidentified_at, stale_reason FROM month_state");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(string)$r['period_key']] = [
            'rolled_at' => $r['rolled_at'] !== null ? (string)$r['rolled_at'] : null,
            'max_hit_id' => (int)$r['max_hit_id'],
            'deidentified_at' => $r['deidentified_at'] !== null ? (string)$r['deidentified_at'] : null,
            'stale_reason' => $r['stale_reason'] !== null ? (string)$r['stale_reason'] : null,
        ];
    }
    return $out;
}

/**
 * Flag months whose hits were mutated (re-attribution) so the next maintenance
 * pass either recomputes them or, if they are already frozen, marks the figures
 * it can no longer recompute as unknown.
 *
 * @param list<string> $months 'YYYY-MM' keys
 */
function analyticsMarkMonthsStale(PDO $db, array $months, string $reason): void
{
    $months = array_values(array_unique(array_filter($months)));
    if ($months === []) {
        return;
    }
    $ins = $db->prepare("INSERT INTO month_state (period_key, max_hit_id, stale_reason) VALUES (?, 0, ?)
        ON CONFLICT(period_key) DO UPDATE SET stale_reason = excluded.stale_reason");
    foreach ($months as $m) {
        $ins->execute([$m, $reason]);
    }
}

/**
 * Record that a source has nothing left to read.
 *
 * Quiet no-op ticks are deliberately kept out of the run log, but that left no
 * way to STOP being behind: a pass that stopped exactly on the batch boundary
 * records budget_exhausted = 1 even though it finished the file, and every
 * later pass is a no-op that writes nothing — so the exhausted row stays the
 * most recent one forever and blocks rollups, de-identification and the
 * content feed for a source that is in fact caught up.
 *
 * Updates a successful observation or writes a closing row after an error.
 * A first quiet observation is recorded too; no traffic is still an observation.
 */
function analyticsRecordCaughtUp(PDO $aDb, string $source, ?string $logDir = null): void
{
    $st = $aDb->prepare("SELECT id, budget_exhausted, error, finished_at FROM ingest_runs WHERE source = ? ORDER BY id DESC LIMIT 1");
    $st->execute([$source]);
    $last = $st->fetch(PDO::FETCH_ASSOC);
    $now = gmdate('Y-m-d H:i:s');
    if ($last && (int)$last['budget_exhausted'] === 0 && $last['error'] === null && $last['finished_at'] !== null) {
        // Refresh the observation without growing the history on every quiet tick.
        $aDb->prepare('UPDATE ingest_runs SET finished_at = ?, log_dir = ? WHERE id = ?')->execute([$now, $logDir, $last['id']]);
        return;
    }
    $aDb->prepare("INSERT INTO ingest_runs (started_at, finished_at, source, log_dir, budget_exhausted)
        VALUES (?, ?, ?, ?, 0)")->execute([$now, $now, $source, $logDir]);
}

/**
 * Require a successful observation within three five-minute scheduler ticks.
 * A configured directory must still match that observation and its cursors:
 * new files, changed directories and growth invalidate the previous success.
 *
 * @param array<string, array<string, mixed>>|list<string>|null $configured source registry, or explicit source keys for callers with no filesystem registry
 * @return list<string>
 */
function analyticsSourcesBehind(PDO $db, ?array $configured = null, ?int $now = null): array
{
    $now ??= time();
    $configured ??= analyticsLogSources();
    $registry = [];
    foreach ($configured as $key => $source) {
        if (is_string($source)) {
            $registry[$source] = null;
        } else {
            $registry[(string)$key] = $source;
        }
    }
    $behind = [];
    $latest = $db->prepare('SELECT * FROM ingest_runs WHERE source = ? ORDER BY id DESC LIMIT 1');
    foreach ($registry as $key => $src) {
        if (is_array($src) && trim((string)($src['log_dir'] ?? '')) === '') {
            continue; // Disabled sources never block privacy housekeeping.
        }
        $latest->execute([$key]);
        $last = $latest->fetch(PDO::FETCH_ASSOC);
        $observed = $last ? strtotime((string)$last['finished_at'] . ' UTC') : false;
        $ok = $last && $last['finished_at'] !== null && $last['error'] === null
            && (int)$last['budget_exhausted'] === 0 && $observed !== false
            && $observed <= $now + 60 && $observed >= $now - 900;
        if ($ok && is_array($src)) {
            $dir = rtrim((string)$src['log_dir'], '/\\');
            $ok = $last['log_dir'] === $dir && analyticsSourceCursorsCurrent($db, (string)$key, $dir);
        }
        if (!$ok) {
            $behind[] = (string)$key;
        }
    }
    return $behind;
}

function analyticsSourceCursorsCurrent(PDO $db, string $source, string $dir): bool
{
    if (!is_dir($dir) || !is_readable($dir)) {
        return false;
    }
    $st = $db->prepare('SELECT byte_offset, size_seen, skip_reason FROM log_files WHERE source = ? AND log_dir = ? AND filename = ?');
    foreach (analyticsListLogFiles($dir) as $file) {
        clearstatcache(true, $dir . DIRECTORY_SEPARATOR . $file);
        $size = @filesize($dir . DIRECTORY_SEPARATOR . $file);
        $st->execute([$source, $dir, $file]);
        $cursor = $st->fetch(PDO::FETCH_ASSOC);
        if (!$cursor || $size === false || (int)$cursor['size_seen'] !== $size
            || ($cursor['skip_reason'] !== 'too_old' && (int)$cursor['byte_offset'] !== $size)) {
            return false;
        }
    }
    return true;
}

/**
 * May $month be frozen yet?
 *
 * A month that is still filling must not be frozen — freezing strips keys, and
 * a row that arrives afterwards can never be counted into the uniques. So the
 * normal answer is "once every source has demonstrably ingested past the month
 * end".
 *
 * That test alone would stall forever, though: a decommissioned source's
 * MAX(date_local) stops advancing, and every later month would be blocked
 * behind it — keys retained indefinitely, which is the privacy failure this
 * whole subsystem exists to prevent. $graceDays bounds the wait: once a month
 * ended longer ago than that, it freezes regardless. The guard delays, it
 * never stalls.
 */
function analyticsMonthFreezeEligible(PDO $db, string $month, string $today, int $graceDays = ANALYTICS_FREEZE_GRACE_DAYS): bool
{
    $monthEnd = date('Y-m-t', (int)strtotime($month . '-01'));
    if ($today > date('Y-m-d', (int)strtotime($monthEnd . ' +' . max(0, $graceDays) . ' days'))) {
        return true;
    }
    $latest = $db->query("SELECT source, MAX(date_local) AS latest FROM hits GROUP BY source");
    $rows = $latest->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        if ((string)$r['latest'] <= $monthEnd) {
            return false;
        }
    }
    return $rows !== [];
}

/**
 * ALTER TABLE ADD COLUMN if the column is missing (SQLite has no IF NOT EXISTS
 * for columns). Used to carry Phase-1 databases forward.
 */
function analyticsEnsureColumn(PDO $db, string $table, string $column, string $definition): void
{
    // Identifiers cannot be bound in SQLite. Callers pass internal literals,
    // but validate and quote them anyway so this can never become a vector.
    foreach ([$table, $column] as $ident) {
        if (!preg_match('/^[a-z_][a-z0-9_]{0,63}$/', $ident)) {
            throw new InvalidArgumentException("Invalid SQL identifier: $ident");
        }
    }
    if (!preg_match('/^[A-Za-z0-9 _()\'.-]{1,80}$/', $definition)) {
        throw new InvalidArgumentException("Invalid column definition: $definition");
    }
    $pragma = sprintf('PRAGMA table_info("%s")', $table);
    $cols = array_column($db->query($pragma)->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array($column, $cols, true)) {
        $ddl = sprintf('ALTER TABLE "%s" ADD COLUMN "%s" %s', $table, $column, $definition);
        try {
            $db->exec($ddl);
        } catch (PDOException $e) {
            // PRAGMA-then-ALTER is check-then-act and SQLite offers no atomic
            // form. analyticsEnsureSchema() runs on every connection, web and
            // CLI, so two workers upgrading the same database concurrently can
            // both see the column missing — and the loser threw. Losing the
            // race means the column now exists, which is the desired end state.
            if (!str_contains(strtolower($e->getMessage()), 'duplicate column')) {
                throw $e;
            }
        }
    }
}

// ---------------------------------------------------------------------------
// Configuration
// ---------------------------------------------------------------------------

/**
 * Read an array-valued config constant defensively (config.local.php may
 * override the defaults with anything), as a wide type.
 *
 * @return array<string, mixed>
 */
function analyticsConfigArray(string $name): array
{
    if (!defined($name)) {
        return [];
    }
    $v = constant($name);
    return is_array($v) ? $v : [];
}

/**
 * Registered log sources (ANALYTICS_LOG_SOURCES), keyed by source key.
 *
 * @return array<string, array{label: string, host: string, log_dir: string, authenticated: bool}>
 */
function analyticsLogSources(): array
{
    $sources = analyticsConfigArray('ANALYTICS_LOG_SOURCES');
    $out = [];
    foreach ($sources as $key => $cfg) {
        if (!is_array($cfg)) {
            continue;
        }
        $out[(string)$key] = [
            'label' => (string)($cfg['label'] ?? $key),
            'host' => strtolower(trim((string)($cfg['host'] ?? ''))),
            'log_dir' => (string)($cfg['log_dir'] ?? ''),
            'authenticated' => !empty($cfg['authenticated']),
        ];
    }
    return $out;
}

/**
 * Hosts we serve ourselves — used to keep referrer paths for internal referrers
 * and to recognise "our" URLs when deriving attribution rules.
 *
 * @return list<string>
 */
function analyticsOwnHosts(): array
{
    $hosts = [];
    foreach (analyticsLogSources() as $s) {
        if ($s['host'] !== '') {
            $hosts[] = $s['host'];
        }
    }
    return array_values(array_unique($hosts));
}

/**
 * Filter/classification defaults. Overridable per call (tests) or, later, from
 * settings. Everything is matched against the *normalized* (lowercased) path.
 *
 * @return array<string, mixed>
 */
function analyticsDefaultOptions(): array
{
    $base = defined('APP_BASE_PATH') ? rtrim((string)APP_BASE_PATH, '/') : '';
    $beaconUrls = analyticsBeaconUrls();
    $publicCollectorPath = $beaconUrls !== null ? parse_url($beaconUrls['collect_url'], PHP_URL_PATH) : null;
    return [
        'countable_statuses' => [200, 304],
        'page_extensions' => ['', 'htm', 'html', 'xhtml', 'shtml', 'aspx', 'asp', 'php', 'cshtml', 'jsp'],
        'download_extensions' => [
            'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'pps', 'ppsx', 'csv', 'zip', '7z', 'rar',
            'mp4', 'm4v', 'mp3', 'm4a', 'mov', 'wmv', 'avi', 'webm', 'ogg', 'ogv', 'wav',
            'epub', 'rtf', 'pub', 'vsd', 'vsdx', 'xps', 'odt', 'ods', 'odp', 'one', 'msg', 'ics',
        ],
        // Substrings (case-insensitive) that mark machine traffic. An empty UA is machine traffic too.
        'bot_patterns' => [
            'bot', 'crawl', 'spider', 'slurp', 'monitor', 'pingdom', 'uptime', 'headless', 'phantomjs',
            'python-requests', 'python/', 'curl/', 'wget', 'go-http-client', 'java/', 'okhttp', 'libwww',
            'siteimprove', 'facebookexternalhit', 'microsoft exchange', 'microsoft office', 'ms-office',
            'outlook', 'scan', 'lighthouse', 'axios', 'node-fetch', 'powershell', 'winhttp',
        ],
        // Path prefixes never counted (matched on the normalized path). LSApp itself is
        // a different question from content reach — decided 2026-08-15.
        'ignore_path_prefixes' => [($base !== '' ? $base : '/lsapp') . '/'],
        // Normalized usernames (domain\user, lowercase) never counted — service accounts.
        'ignore_usernames' => [],
        // Request paths whose query string carries a beacon (plane B).
        'collector_paths' => array_values(array_unique(array_filter([
            ($base !== '' ? $base : '/lsapp') . '/analytics/collect.php',
            ($base !== '' ? $base : '/lsapp') . '/analytics/collect.gif',
            is_string($publicCollectorPath) ? analyticsNormalizePath($publicCollectorPath) : null,
        ]))),
        'stale_visitor_days' => 180,
        'timezone' => 'America/Vancouver',
    ];
}

/**
 * Tunables kept in app_settings (edited on settings/analytics.php).
 *
 * @return array{horizon_days: int, retention_days: int, ignore_usernames: list<string>, ignore_paths: list<string>}
 */
function analyticsSettingsDefaults(): array
{
    return ['horizon_days' => 35, 'retention_days' => 400, 'ignore_usernames' => [], 'ignore_paths' => []];
}

/**
 * Split a newline-separated setting into a clean, lowercased, unique list.
 *
 * @return list<string>
 */
function analyticsSettingLines(?string $raw): array
{
    if ($raw === null || trim($raw) === '') {
        return [];
    }
    $out = [];
    foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
        $line = strtolower(trim($line));
        if ($line !== '') {
            $out[] = $line;
        }
    }
    return array_values(array_unique($out));
}

/**
 * Settings from app_settings with defaults (needs the main DB connection).
 *
 * @return array{horizon_days: int, retention_days: int, ignore_usernames: list<string>, ignore_paths: list<string>}
 */
function analyticsLoadSettings(): array
{
    require_once __DIR__ . '/app_settings.php';
    $d = analyticsSettingsDefaults();
    $h = getAppSetting('analytics_horizon_days');
    $r = getAppSetting('analytics_retention_days');
    return [
        'horizon_days' => ($h !== null && ctype_digit($h) && (int)$h >= 1) ? (int)$h : $d['horizon_days'],
        'retention_days' => ($r !== null && ctype_digit($r) && (int)$r >= 30) ? (int)$r : $d['retention_days'],
        'ignore_usernames' => analyticsSettingLines(getAppSetting('analytics_ignore_usernames')),
        'ignore_paths' => analyticsSettingLines(getAppSetting('analytics_ignore_paths')),
    ];
}

/**
 * Persist settings (validated) to app_settings.
 *
 * @param array<string, mixed> $input
 * @return array{message: string, type: string}
 */
function analyticsSaveSettings(array $input): array
{
    require_once __DIR__ . '/app_settings.php';
    $horizon = validateInt($input['horizon_days'] ?? '', 1, 3650);
    $retention = validateInt($input['retention_days'] ?? '', 30, 36500);
    if ($horizon === null || $retention === null) {
        return ['message' => 'Horizon must be 1–3650 days and retention at least 30 days.', 'type' => 'danger'];
    }
    if ($retention < $horizon) {
        return ['message' => 'Retention must be at least as long as the de-identification horizon.', 'type' => 'danger'];
    }
    setAppSetting('analytics_horizon_days', (string)$horizon);
    setAppSetting('analytics_retention_days', (string)$retention);
    setAppSetting('analytics_ignore_usernames', implode("\n", analyticsSettingLines((string)($input['ignore_usernames'] ?? ''))));
    setAppSetting('analytics_ignore_paths', implode("\n", analyticsSettingLines((string)($input['ignore_paths'] ?? ''))));
    return ['message' => 'Analytics settings saved.', 'type' => 'success'];
}

/**
 * Ingest options with the settings' ignore lists merged into the defaults.
 *
 * @param array{ignore_usernames?: list<string>, ignore_paths?: list<string>} $settings
 * @return array<string, mixed>
 */
function analyticsIngestOptionsFromSettings(array $settings): array
{
    $opts = analyticsDefaultOptions();
    $opts['ignore_usernames'] = array_values(array_unique(array_merge($opts['ignore_usernames'], $settings['ignore_usernames'] ?? [])));
    $opts['ignore_path_prefixes'] = array_values(array_unique(array_merge($opts['ignore_path_prefixes'], $settings['ignore_paths'] ?? [])));
    return $opts;
}

/**
 * First local date whose hits still carry visitor keys: today minus the
 * de-identification horizon. Before it, unique visitors come from the frozen
 * rollups (approximate); from it onward the count is exact.
 */
function analyticsIdentifiableFrom(?string $today = null, ?int $horizonDays = null): string
{
    $today ??= date('Y-m-d');
    $horizonDays ??= analyticsLoadSettings()['horizon_days'];
    return date('Y-m-d', strtotime($today . ' -' . max(1, $horizonDays) . ' days'));
}

// ---------------------------------------------------------------------------
// W3C parsing
// ---------------------------------------------------------------------------

/**
 * '#Fields: date time cs-method …' → ['date', 'time', 'cs-method', …]. Any other
 * directive (or a data line) yields [].
 *
 * @return list<string>
 */
function analyticsParseFieldsDirective(string $line): array
{
    if (!str_starts_with($line, '#Fields:')) {
        return [];
    }
    $rest = trim(substr($line, strlen('#Fields:')));
    if ($rest === '') {
        return [];
    }
    return array_values(array_filter(preg_split('/\s+/', $rest) ?: [], fn($f) => $f !== ''));
}

/**
 * Split one W3C data line into field => value using the current #Fields layout.
 *
 * W3C values are single-space delimited; IIS writes '+' for spaces inside a
 * value and '-' for empty. Returns null for directive lines, blank lines, or a
 * token count that does not match the layout (a truncated line mid-write, or a
 * layout change we have not seen the directive for yet).
 *
 * `cs(Cookie)` and `c-ip` are deliberately dropped here — session tokens and
 * client addresses never reach the hit builder, so no downstream code path can
 * persist them.
 *
 * @param list<string> $fields
 * @return array<string, string|null>|null
 */
function analyticsParseLogLine(string $line, array $fields): ?array
{
    $line = rtrim($line, "\r\n");
    if ($line === '' || $line[0] === '#' || $fields === []) {
        return null;
    }
    $parts = explode(' ', $line);
    if (count($parts) !== count($fields)) {
        return null;
    }
    $row = [];
    foreach ($fields as $i => $name) {
        if ($name === 'cs(Cookie)' || $name === 'c-ip') {
            continue;
        }
        $v = $parts[$i];
        if ($v === '-' || $v === '') {
            $row[$name] = null;
            continue;
        }
        // IIS substitutes '+' for a space inside any logged value.
        if ($name === 'cs(User-Agent)' || $name === 'cs(Referer)') {
            $v = str_replace('+', ' ', $v);
        }
        $row[$name] = $v;
    }
    return $row;
}

// ---------------------------------------------------------------------------
// Normalization / classification
// ---------------------------------------------------------------------------

/**
 * Canonical page path for grouping and attribution: percent-decoded, lowercased
 * (IIS is case-insensitive), duplicate slashes collapsed, query dropped, and a
 * default document folded into its folder.
 */
function analyticsNormalizePath(string $path, bool $foldDefaultDocument = true): string
{
    $path = trim($path);
    if (($q = strpos($path, '?')) !== false) {
        $path = substr($path, 0, $q);
    }
    if (($h = strpos($path, '#')) !== false) {
        $path = substr($path, 0, $h);
    }
    $path = str_replace('+', ' ', rawurldecode($path));
    $path = str_replace('\\', '/', $path);
    $path = preg_replace('#/{2,}#', '/', $path) ?? $path;
    $path = strtolower($path);
    if ($path === '' || $path[0] !== '/') {
        $path = '/' . $path;
    }
    // Control characters have no business in a path; strip rather than store.
    $path = preg_replace('/[\x00-\x1F\x7F]/', '', $path) ?? $path;
    if ($foldDefaultDocument) {
        $path = preg_replace('#/(index|default)\.(html?|aspx?|php)$#', '/', $path) ?? $path;
    }
    return $path;
}

/**
 * 'page' | 'download' | 'asset' from the normalized path's extension.
 *
 * @param array<string, mixed> $opts
 */
function analyticsClassifyPath(string $path, array $opts): string
{
    if ($path === '' || str_ends_with($path, '/')) {
        return 'page';
    }
    $last = substr($path, strrpos($path, '/') + 1);
    $dot = strrpos($last, '.');
    $ext = $dot === false ? '' : strtolower(substr($last, $dot + 1));
    if (in_array($ext, $opts['page_extensions'] ?? [], true)) {
        return 'page';
    }
    if (in_array($ext, $opts['download_extensions'] ?? [], true)) {
        return 'download';
    }
    return 'asset';
}

/**
 * Machine traffic by user agent. No UA at all counts as machine traffic.
 *
 * @param array<string, mixed> $opts
 */
function analyticsIsBot(?string $ua, array $opts): bool
{
    if ($ua === null || trim($ua) === '') {
        return true;
    }
    $needle = strtolower($ua);
    foreach ($opts['bot_patterns'] ?? [] as $p) {
        if ($p !== '' && str_contains($needle, strtolower($p))) {
            return true;
        }
    }
    return false;
}

/**
 * Coarse browser / OS / device from a user agent. Deliberately small: enough
 * for "are people on mobile?" and "is anyone still on IE?", nothing more.
 *
 * @return array{browser: ?string, os: ?string, device: ?string}
 */
function analyticsClassifyUserAgent(?string $ua): array
{
    if ($ua === null || trim($ua) === '') {
        return ['browser' => null, 'os' => null, 'device' => null];
    }
    $device = 'desktop';
    if (preg_match('/ipad|tablet|kindle|silk|playbook/i', $ua) || (stripos($ua, 'android') !== false && stripos($ua, 'mobile') === false)) {
        $device = 'tablet';
    } elseif (preg_match('/mobile|iphone|ipod|windows phone|blackberry|opera mini/i', $ua)) {
        $device = 'mobile';
    }
    $os = match (true) {
        (bool)preg_match('/iphone|ipad|ipod/i', $ua) => 'iOS',
        stripos($ua, 'android') !== false => 'Android',
        stripos($ua, 'windows') !== false => 'Windows',
        (bool)preg_match('/macintosh|mac os x/i', $ua) => 'macOS',
        stripos($ua, 'cros') !== false => 'ChromeOS',
        stripos($ua, 'linux') !== false => 'Linux',
        default => 'Other',
    };
    $browser = match (true) {
        (bool)preg_match('#\bEdg(e|A|iOS)?/#', $ua) => 'Edge',
        (bool)preg_match('#\bOPR/|Opera#', $ua) => 'Opera',
        stripos($ua, 'firefox/') !== false || stripos($ua, 'fxios/') !== false => 'Firefox',
        (bool)preg_match('#MSIE |Trident/#', $ua) => 'Internet Explorer',
        stripos($ua, 'chrome/') !== false || stripos($ua, 'crios/') !== false => 'Chrome',
        stripos($ua, 'safari/') !== false => 'Safari',
        default => 'Other',
    };
    return ['browser' => $browser, 'os' => $os, 'device' => $device];
}

/**
 * 'IDIR\AHaggett' → 'idir\ahaggett'; '-'/empty → null.
 */
function analyticsNormalizeUsername(?string $raw): ?string
{
    if ($raw === null) {
        return null;
    }
    $raw = trim($raw);
    if ($raw === '' || $raw === '-') {
        return null;
    }
    return strtolower(str_replace('/', '\\', $raw));
}

/**
 * The bare IDIR from a normalized username, or null when the account is not in
 * the IDIR domain (service accounts, other domains, domain-less names).
 */
function analyticsIdirFromUsername(?string $normalized): ?string
{
    if ($normalized === null) {
        return null;
    }
    if (!str_starts_with($normalized, 'idir\\')) {
        return null;
    }
    $idir = substr($normalized, 5);
    return $idir !== '' ? $idir : null;
}

/**
 * Pseudonymous, stable visitor key: HMAC-SHA256(pepper, normalized username).
 * The pepper is a secret so a low-entropy IDIR cannot be dictionary-reversed
 * from the key alone; rotating it orphans every existing key.
 */
function analyticsVisitorKey(string $pepper, ?string $rawUsername): ?string
{
    $u = analyticsNormalizeUsername($rawUsername);
    if ($u === null) {
        return null;
    }
    return hash_hmac('sha256', $u, $pepper);
}

/**
 * Local calendar date for a UTC W3C timestamp.
 */
function analyticsLocalDate(string $date, string $time, string $tz): string
{
    static $cache = [];
    $key = $date . ' ' . substr($time, 0, 5) . '|' . $tz;
    if (!isset($cache[$key])) {
        try {
            $dt = new DateTimeImmutable($date . ' ' . $time, new DateTimeZone('UTC'));
            $cache[$key] = $dt->setTimezone(new DateTimeZone($tz))->format('Y-m-d');
        } catch (Exception $e) {
            $cache[$key] = $date;
        }
        if (count($cache) > 5000) {
            $cache = [$key => $cache[$key]];
        }
    }
    return $cache[$key];
}

/**
 * Keep only the referrer host. Paths are discarded for every origin.
 *
 * @param list<string> $ownHosts
 * @return array{0: string|null, 1: string|null}
 */
function analyticsSplitReferrer(?string $referer, array $ownHosts): array
{
    if ($referer === null || $referer === '') {
        return [null, null];
    }
    $parts = @parse_url($referer);
    if (!is_array($parts) || empty($parts['host'])) {
        return [null, null];
    }
    $host = strtolower($parts['host']);
    if (in_array($host, $ownHosts, true)) {
        return [$host, null];
    }
    return [$host, null];
}

// ---------------------------------------------------------------------------
// Hit building
// ---------------------------------------------------------------------------

/**
 * Accept only a hostname, never a URL. Matches the beacon's browser-side
 * validation; IDNs arrive as ASCII/punycode from URL.hostname. IPv6 literals
 * and malformed values are left unknown. Full-URL r= payloads are never used.
 */
function analyticsBeaconReferrerHostname(mixed $value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $hostname = strtolower(preg_replace('/\.$/', '', $value) ?? '');
    if (strlen($hostname) > 253 || !preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/', $hostname)) {
        return null;
    }
    return $hostname;
}

/**
 * One parsed log row → ['hit' => [...]] or ['drop' => reason].
 *
 * Drop reasons (each counted separately by the runner): 'malformed', 'method',
 * 'status', 'ignored', 'asset', 'bot', 'beacon'. The 'hit' carries a transient
 * 'username' (normalized) that the runner uses for the visitors upsert and
 * never inserts into `hits`.
 *
 * @param array<string, string|null>|null $row
 * @param array{label: string, host: string, log_dir: string, authenticated: bool} $source
 * @param array<string, mixed> $opts
 * @return array{hit?: array<string, mixed>, drop?: string, status?: int}
 */
function analyticsBuildHit(?array $row, string $sourceKey, array $source, array $opts, string $pepper): array
{
    if ($row === null) {
        return ['drop' => 'malformed'];
    }
    $method = strtoupper((string)($row['cs-method'] ?? ''));
    $status = (int)($row['sc-status'] ?? 0);
    $stem = (string)($row['cs-uri-stem'] ?? '');
    if ($stem === '') {
        return ['drop' => 'malformed'];
    }

    if ($method !== 'GET') {
        return ['drop' => 'method', 'status' => $status];
    }
    if (!in_array($status, $opts['countable_statuses'] ?? [200, 304], true)) {
        return ['drop' => 'status', 'status' => $status];
    }

    $ownHosts = analyticsOwnHosts();
    if ($source['host'] !== '' && !in_array($source['host'], $ownHosts, true)) {
        $ownHosts[] = $source['host'];
    }

    $requestPath = analyticsNormalizePath($stem);
    $isBeacon = false;
    foreach ($opts['collector_paths'] ?? [] as $cp) {
        if ($requestPath === strtolower($cp)) {
            $isBeacon = true;
            break;
        }
    }

    // Explicit ignore rules win over heuristics, so their counters stay honest.
    if (!$isBeacon) {
        foreach ($opts['ignore_path_prefixes'] ?? [] as $prefix) {
            if ($prefix !== '' && str_starts_with($requestPath, strtolower($prefix))) {
                return ['drop' => 'ignored'];
            }
        }
    }
    $username = analyticsNormalizeUsername($row['cs-username'] ?? null);
    if ($username !== null && in_array($username, $opts['ignore_usernames'] ?? [], true)) {
        return ['drop' => 'ignored'];
    }

    $ua = $row['cs(User-Agent)'] ?? null;
    if (analyticsIsBot($ua, $opts)) {
        return ['drop' => 'bot'];
    }

    $via = 'log';
    $title = null;
    $siteKey = null;
    $refHost = null;
    $refPath = null;

    if ($isBeacon) {
        $via = 'beacon';
        $q = [];
        parse_str((string)($row['cs-uri-query'] ?? ''), $q);
        $u = is_string($q['u'] ?? null) ? trim($q['u']) : '';
        if ($u !== '') {
            $parts = @parse_url($u);
            if (!is_array($parts) || empty($parts['host'])
                || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
                || in_array(strtolower($parts['host']), $ownHosts, true)) {
                return ['drop' => 'beacon'];
            }
        }
        $s = is_string($q['s'] ?? null) ? trim($q['s']) : '';
        if (!preg_match('/^[A-Za-z0-9._:-]{1,80}$/', $s)) {
            return ['drop' => 'beacon'];
        }
        $siteKey = $s;
        // External access is course-level only. The new rh= field is a hostname
        // already minimized in the browser; full-URL r= payloads are discarded.
        // Never substitute the collector request's Referer (the course page).
        $refHost = analyticsBeaconReferrerHostname($q['rh'] ?? null);
        $host = 'beacon';
        $path = '/';
    } else {
        $host = strtolower(trim((string)($row['cs-host'] ?? '')));
        if ($host === '') {
            $host = $source['host'];
        }
        // Strip a port if a proxy put one on cs-host.
        if (($c = strpos($host, ':')) !== false) {
            $host = substr($host, 0, $c);
        }
        $path = $requestPath;
        [$refHost, $refPath] = analyticsSplitReferrer($row['cs(Referer)'] ?? null, $ownHosts);
    }

    $type = analyticsClassifyPath($path, $opts);
    if ($type === 'asset') {
        return ['drop' => 'asset'];
    }

    $date = (string)($row['date'] ?? '');
    $time = (string)($row['time'] ?? '00:00:00');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}:\d{2}$/', $time)) {
        return ['drop' => 'malformed'];
    }

    $uaClass = analyticsClassifyUserAgent($ua);
    return ['hit' => [
        'source' => $sourceKey,
        'via' => $via,
        'ts_utc' => $date . ' ' . $time,
        'date_local' => analyticsLocalDate($date, $time, (string)($opts['timezone'] ?? 'America/Vancouver')),
        'host' => $host,
        'path' => $path,
        'hit_type' => $type,
        'status' => $status,
        'title' => $title,
        'referrer_host' => $refHost,
        'referrer_path' => $refPath,
        'site_key' => $siteKey,
        'visitor_key' => analyticsVisitorKey($pepper, $username),
        'ua_browser' => $uaClass['browser'],
        'ua_os' => $uaClass['os'],
        'ua_device' => $uaClass['device'],
        'username' => $username,
        'authenticated' => $source['authenticated'],
    ]];
}

// ---------------------------------------------------------------------------
// Attribution
// ---------------------------------------------------------------------------

/**
 * Compile course_paths rows into a lookup: host → list of [prefix, course_id]
 * sorted exact-file first, then longest-prefix first; the '*' host holds beacon site keys.
 *
 * @param list<array{course_id: string, host: string, path_prefix: string, origin?: string, match_type?: string}> $rows
 * @return array<string, list<array{0: string, 1: string, 2: int, 3: bool}>> path, course_id, origin rank (0 = manual), exact match
 */
function analyticsCompileRules(array $rows): array
{
    $byHost = [];
    foreach ($rows as $r) {
        $host = strtolower((string)$r['host']);
        $exact = $host !== '*' && ($r['match_type'] ?? 'prefix') === 'exact';
        $prefix = $exact ? analyticsNormalizePath((string)$r['path_prefix']) : (string)$r['path_prefix'];
        if ($host !== '*') {
            $prefix = strtolower($prefix);
        }
        // A hand-written rule outranks a derived one for the same prefix. Two
        // courses really can share a folder, so *some* arbitration is
        // unavoidable — but without origin in the sort the tie broke on
        // whichever course_id sorted first, and an admin adding a manual rule
        // to correct it had no lever at all.
        $manual = ((string)($r['origin'] ?? 'manual')) === 'manual' ? 0 : 1;
        $byHost[$host][] = [$prefix, (string)$r['course_id'], $manual, $exact];
    }
    foreach ($byHost as &$list) {
        // Exact files first, then specificity (a longer prefix beats a
        // hand-written broader one), then origin, then course_id so the result
        // never depends on row order.
        usort($list, fn($a, $b) => ($b[3] <=> $a[3])
            ?: strlen($b[0]) <=> strlen($a[0])
            ?: strcmp($a[0], $b[0])
            ?: ($a[2] <=> $b[2])
            ?: strcmp($a[1], $b[1]));
    }
    unset($list);
    return $byHost;
}

/**
 * Course for a hit: exact site-key match first, then an exact file, then the longest matching path
 * prefix on the hit's host. Null when nothing matches.
 *
 * @param array<string, list<array{0: string, 1: string, 2?: int, 3?: bool}>> $rules
 */
function analyticsAttribute(string $host, string $path, ?string $siteKey, array $rules): ?string
{
    if ($siteKey !== null && $siteKey !== '' && isset($rules['*'])) {
        foreach ($rules['*'] as [$key, $courseId]) {
            if ($key === $siteKey) {
                return $courseId;
            }
        }
    }
    $host = strtolower($host);
    if (!isset($rules[$host])) {
        return null;
    }
    $path = strtolower($path);
    foreach ($rules[$host] as $rule) {
        [$prefix, $courseId] = $rule;
        if (($rule[3] ?? false) ? $path === $prefix : str_starts_with($path, $prefix)) {
            return $courseId;
        }
    }
    return null;
}

/**
 * Load and compile the current rules.
 *
 * @return array<string, list<array{0: string, 1: string, 2: int, 3: bool}>> path, course_id, origin rank (0 = manual), exact match
 */
function analyticsLoadRules(PDO $aDb): array
{
    $st = $aDb->query("SELECT course_id, host, path_prefix, origin, match_type FROM course_paths");
    return analyticsCompileRules($st->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Normalize a user-entered or derived prefix: lowercase, leading and trailing
 * slash. Returns null when it would be too broad to be a rule (bare '/').
 */
function analyticsNormalizePrefix(string $prefix): ?string
{
    $p = analyticsNormalizePath($prefix);
    if (!str_ends_with($p, '/')) {
        $last = substr($p, strrpos($p, '/') + 1);
        if (preg_match('/\.[a-z0-9]{1,5}$/', $last)) {
            // A file was given: attribute its folder.
            $p = substr($p, 0, strrpos($p, '/') + 1);
        } else {
            // A folder without its trailing slash.
            $p .= '/';
        }
    }
    if ($p === '/' || $p === '') {
        return null;
    }
    return $p;
}

/**
 * URL/UNC/filesystem-path aliases used to turn what a course record already
 * holds into (host, prefix). Config-supplied ANALYTICS_PATH_ALIASES first, then
 * the content-inventory sources (scan_root ↔ base_url), then bare host roots.
 *
 * @return list<array{match: string, host: string, base: string}>
 */
function analyticsPathAliases(): array
{
    $aliases = [];
    foreach (analyticsConfigArray('ANALYTICS_PATH_ALIASES') as $a) {
        if (is_array($a) && !empty($a['match']) && !empty($a['host'])) {
            $aliases[] = ['match' => (string)$a['match'], 'host' => strtolower((string)$a['host']), 'base' => (string)($a['base'] ?? '/')];
        }
    }
    foreach (analyticsConfigArray('CONTENT_INVENTORY_SOURCES') as $src) {
        if (!is_array($src) || empty($src['base_url'])) {
            continue;
        }
        $u = @parse_url((string)$src['base_url']);
        if (!is_array($u) || empty($u['host'])) {
            continue;
        }
        $host = strtolower($u['host']);
        $base = rtrim((string)($u['path'] ?? '/'), '/') . '/';
        if (!empty($src['scan_root'])) {
            $aliases[] = ['match' => rtrim((string)$src['scan_root'], '/\\') . '/', 'host' => $host, 'base' => $base];
        }
        $aliases[] = ['match' => 'https://' . $host . '/', 'host' => $host, 'base' => '/'];
    }
    foreach (analyticsOwnHosts() as $host) {
        $aliases[] = ['match' => 'https://' . $host . '/', 'host' => $host, 'base' => '/'];
    }
    return $aliases;
}

/**
 * Map a URL, UNC path or filesystem path from a course record to
 * [host, path_prefix], or null when it is not on a host we log or would be too
 * broad (a bare host root or an alias base alone).
 *
 * @param list<array{match: string, host: string, base: string}> $aliases
 * @return array{0: string, 1: string}|null
 */
function analyticsUrlToHostPrefix(string $value, array $aliases): ?array
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $result = analyticsUrlToHostPrefixRaw($value, $aliases);
    if ($result === null) {
        return null;
    }
    // Any alias base on that host (e.g. /learning/ — the whole intranet tree) is
    // too broad to be one course's rule, whichever alias happened to match.
    foreach ($aliases as $a) {
        if ($a['host'] === $result[0] && strtolower(rtrim($a['base'], '/') . '/') === $result[1]) {
            return null;
        }
    }
    return $result;
}

/**
 * @param list<array{match: string, host: string, base: string}> $aliases
 * @return array{0: string, 1: string}|null
 */
function analyticsUrlToHostPrefixRaw(string $value, array $aliases): ?array
{

    if (preg_match('#^https?://#i', $value)) {
        $u = @parse_url($value);
        if (!is_array($u) || empty($u['host'])) {
            return null;
        }
        $host = strtolower($u['host']);
        $path = analyticsNormalizePath($u['path'] ?? '/');
        foreach ($aliases as $a) {
            if (!preg_match('#^https?://#i', $a['match'])) {
                continue;
            }
            $am = @parse_url($a['match']);
            if (!is_array($am) || strtolower((string)($am['host'] ?? '')) !== $host) {
                continue;
            }
            $abase = strtolower(rtrim((string)($am['path'] ?? '/'), '/') . '/');
            if (!str_starts_with($path, $abase)) {
                continue;
            }
            $rest = substr($path, strlen($abase));
            return analyticsPrefixFromRest($a['host'], rtrim($a['base'], '/') . '/' . $rest, $a['base']);
        }
        return null;
    }

    // UNC or filesystem path: compare with normalized separators, case-insensitively.
    $norm = rtrim(strtolower(str_replace('\\', '/', $value)), '/');
    foreach ($aliases as $a) {
        if (preg_match('#^https?://#i', $a['match'])) {
            continue;
        }
        $m = rtrim(strtolower(str_replace('\\', '/', $a['match'])), '/');
        if ($norm !== $m && !str_starts_with($norm, $m . '/')) {
            continue;
        }
        $rest = ltrim(substr($norm, strlen($m)), '/');
        return analyticsPrefixFromRest($a['host'], rtrim($a['base'], '/') . '/' . $rest, $a['base']);
    }
    return null;
}

/**
 * @return array{0: string, 1: string}|null
 */
function analyticsPrefixFromRest(string $host, string $candidate, string $base): ?array
{
    $prefix = analyticsNormalizePrefix($candidate);
    if ($prefix === null) {
        return null;
    }
    $baseNorm = strtolower(rtrim($base, '/') . '/');
    if ($prefix === $baseNorm) {
        return null; // the alias base alone (e.g. /learning/) is the whole tree
    }
    return [$host, $prefix];
}

/**
 * Derive auto attribution rules from what courses already record: URLs in
 * courses_links on our hosts, path_live (URL, UNC or FS path), the legacy
 * content folder, and the published course-site slug.
 *
 * @param list<array{match: string, host: string, base: string}> $aliases
 * @param array{private?: string, public?: string} $publishHosts host per repo_publish_target
 * @return list<array{course_id: string, host: string, path_prefix: string, origin: string}>
 */
function analyticsDeriveCoursePathRules(PDO $mainDb, array $aliases, array $publishHosts): array
{
    $rules = [];
    $seen = [];
    $add = function (string $courseId, ?array $hp, string $origin) use (&$rules, &$seen): void {
        if ($hp === null) {
            return;
        }
        $key = $courseId . '|' . $hp[0] . '|' . $hp[1];
        if (isset($seen[$key])) {
            return;
        }
        $seen[$key] = true;
        $rules[] = ['course_id' => $courseId, 'host' => $hp[0], 'path_prefix' => $hp[1], 'origin' => $origin];
    };

    // Which content-inventory source key maps to which alias base? For the
    // legacy folder we need base per source; derive from aliases where the
    // match is a filesystem root (best effort) or fall back to config sources.
    $legacyBases = [];
    foreach (analyticsConfigArray('CONTENT_INVENTORY_SOURCES') as $k => $src) {
        $u = is_array($src) && !empty($src['base_url']) ? @parse_url((string)$src['base_url']) : false;
        if (is_array($u) && !empty($u['host'])) {
            $legacyBases[(string)$k] = ['host' => strtolower($u['host']), 'base' => rtrim((string)($u['path'] ?? '/'), '/') . '/'];
        }
    }
    if ($legacyBases === []) {
        // Tests / minimal config: 'learning' → first alias whose base is /learning/, 'public' → first '/' base.
        foreach ($aliases as $a) {
            if (!isset($legacyBases['learning']) && $a['base'] === '/learning/') {
                $legacyBases['learning'] = ['host' => $a['host'], 'base' => '/learning/'];
            }
            if (!isset($legacyBases['public']) && $a['base'] === '/' && str_contains($a['host'], 'learn.')) {
                $legacyBases['public'] = ['host' => $a['host'], 'base' => '/'];
            }
        }
    }

    $sel = $mainDb->query("SELECT course_id, path_live, legacy_content_folder, legacy_content_source, course_name_slug, repository_url, repo_publish_target, repo_published_at FROM courses");
    $courses = $sel->fetchAll(PDO::FETCH_ASSOC);
    foreach ($courses as $c) {
        $cid = (string)$c['course_id'];

        // Every course answers to its own id as a beacon site key, so a drop-in
        // with data-site="<course_id>" attributes without any manual rule.
        if (preg_match('/^[A-Za-z0-9._:-]{1,80}$/', $cid)) {
            $add($cid, ['*', $cid], 'auto:site_key');
        }

        if (!empty($c['path_live'])) {
            $add($cid, analyticsUrlToHostPrefix((string)$c['path_live'], $aliases), 'auto:path_live');
        }

        $folder = trim((string)($c['legacy_content_folder'] ?? ''), " \t/\\");
        $srcKey = (string)($c['legacy_content_source'] ?? '');
        if ($folder !== '' && isset($legacyBases[$srcKey])) {
            $b = $legacyBases[$srcKey];
            $prefix = analyticsNormalizePrefix($b['base'] . str_replace('\\', '/', $folder) . '/');
            if ($prefix !== null && $prefix !== strtolower($b['base'])) {
                $add($cid, [$b['host'], $prefix], 'auto:legacy_folder');
            }
        }

        // The publisher deploys to <COURSES_PUBLISH_DIR>{private,public}/<repo>/
        // where <repo> is the GitHub repository name — NOT course_name_slug,
        // which is a different namespace entirely. Using the wrong one produced
        // a rule matching nothing, so a published course site recorded no
        // attributed traffic. course.php builds its live link the same way.
        $target = (string)($c['repo_publish_target'] ?? '');
        $slug = coursePublishSlug((string)($c['repository_url'] ?? '')) ?? '';
        if ($target !== '' && $slug !== '' && !empty($c['repo_published_at']) && isset($publishHosts[$target])) {
            $prefix = analyticsNormalizePrefix('/courses/' . $slug . '/');
            if ($prefix !== null) {
                $add($cid, [strtolower($publishHosts[$target]), $prefix], 'auto:published');
            }
        }
    }

    $links = $mainDb->query("SELECT course_id, url FROM courses_links WHERE url IS NOT NULL AND url <> ''")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($links as $l) {
        $add((string)$l['course_id'], analyticsUrlToHostPrefix((string)$l['url'], $aliases), 'auto:links');
    }

    return $rules;
}

/**
 * Hosts for published course sites per repo_publish_target, from the source
 * registry: 'private' → the authenticated source's host, 'public' → the first
 * unauthenticated one.
 *
 * @return array{private?: string, public?: string}
 */
function analyticsPublishHosts(): array
{
    $out = [];
    foreach (analyticsLogSources() as $s) {
        if ($s['host'] === '') {
            continue;
        }
        if ($s['authenticated'] && !isset($out['private'])) {
            $out['private'] = $s['host'];
        }
        if (!$s['authenticated'] && !isset($out['public'])) {
            $out['public'] = $s['host'];
        }
    }
    return $out;
}

/**
 * Replace every auto:* rule with the freshly derived set, leaving manual rules
 * untouched. Runs at the top of each ingest (cheap: a few hundred courses).
 *
 * @param list<array{match: string, host: string, base: string}>|null $aliases
 * @param array{private?: string, public?: string}|null $publishHosts
 * @return array{auto_rules: int, changed: bool, reattributed?: int}
 */
function analyticsSyncAutoCoursePaths(PDO $aDb, PDO $mainDb, ?array $aliases = null, ?array $publishHosts = null): array
{
    return analyticsWriteTransaction($aDb, function () use ($aDb, $mainDb, $aliases, $publishHosts): array {
        $aliases ??= analyticsPathAliases();
        $publishHosts ??= analyticsPublishHosts();
        $rules = analyticsDeriveCoursePathRules($mainDb, $aliases, $publishHosts);

        $rows = $aDb->query("SELECT course_id, host, path_prefix, origin FROM course_paths WHERE origin LIKE 'auto:%'");
        $current = $rows->fetchAll(PDO::FETCH_ASSOC);
        $want = $rules;

        // Compare as sorted strings under one comparator. Sorting each side its own
        // way does not work: SQLite's ORDER BY uses BINARY collation while PHP's
        // <=> compares numeric strings NUMERICALLY, and course ids are 14-digit
        // numeric strings of differing lengths. The two orders essentially never
        // agreed, so this fast path never fired and every ingest tick deleted and
        // reinserted the entire auto rule set — ~900 rows every 5 minutes, with
        // created_at permanently "just now" and the AUTOINCREMENT climbing.
        $canon = static function (array $set): array {
            $out = array_map(
                static fn(array $r): string => $r['course_id'] . "\x1f" . $r['host'] . "\x1f" . $r['path_prefix'] . "\x1f" . $r['origin'],
                $set
            );
            sort($out, SORT_STRING);
            return $out;
        };
        // A manual rule is validated against the catalog on insert only, and there
        // is no foreign key across database files. If the course is later deleted
        // the rule survives, and its traffic stays credited to an id that no longer
        // exists — invisible on the course page (there isn't one) and absent from
        // the unattributed worklist, so nobody can act on it. Retire those rules
        // and let their hits fall back to whatever now applies.
        $live = array_fill_keys(array_map('strval', $mainDb->query("SELECT course_id FROM courses")->fetchAll(PDO::FETCH_COLUMN)), true);
        $orphans = $aDb->query("SELECT id, course_id, host, path_prefix, match_type FROM course_paths WHERE origin = 'manual'")->fetchAll(PDO::FETCH_ASSOC);
        $retired = [];
        foreach ($orphans as $o) {
            if (!isset($live[(string)$o['course_id']])) {
                $aDb->prepare("DELETE FROM course_paths WHERE id = ?")->execute([(int)$o['id']]);
                $retired[$o['host'] . '|' . $o['path_prefix']] = $o['match_type'];
            }
        }

        if ($retired === [] && $canon($current) === $canon($want)) {
            return ['auto_rules' => count($rules), 'changed' => false];
        }

        $aDb->exec("DELETE FROM course_paths WHERE origin LIKE 'auto:%'");
        $ins = $aDb->prepare("INSERT OR IGNORE INTO course_paths (course_id, host, path_prefix, origin) VALUES (?, ?, ?, ?)");
        foreach ($rules as $r) {
            $ins->execute([$r['course_id'], $r['host'], $r['path_prefix'], $r['origin']]);
        }

        // Re-attribute stored hits under every prefix that appeared or disappeared,
        // so tying a course to a folder claims its existing traffic too — bounded by
        // the changed prefixes, never the whole table.
        // Compare the full CLAIMANT SET per host|prefix, not merely which keys
        // exist. A key that survives with a shrinking set — two courses claimed a
        // folder, one stopped — appears in no key diff and gains no new course, so
        // the old checks both missed it and the hits stayed attributed to a course
        // that no longer claims the folder, permanently. Set equality subsumes
        // appearances, disappearances and swaps in one test.
        $key = fn(array $r): string => $r['host'] . '|' . $r['path_prefix'];
        $claimants = static function (array $set) use ($key): array {
            $out = [];
            foreach ($set as $r) {
                $out[$key($r)][$r['course_id']] = true;
            }
            foreach ($out as &$ids) {
                $ids = array_keys($ids);
                sort($ids, SORT_STRING);
            }
            return $out;
        };
        $before = $claimants($current);
        $after = $claimants($want);
        $touched = array_keys($retired);
        foreach (array_keys($before + $after) as $k) {
            if (($before[$k] ?? []) !== ($after[$k] ?? [])) {
                $touched[] = $k;
            }
        }
        $reattributed = 0;
        foreach (array_unique($touched) as $k) {
            [$host, $prefix] = explode('|', $k, 2);
            $reattributed += $host === '*'
                ? analyticsReattributeSiteKey($aDb, $prefix)
                : analyticsReattributePrefix($aDb, $host, $prefix, $retired[$k] ?? 'prefix');
        }
        return ['auto_rules' => count($rules), 'changed' => true, 'reattributed' => $reattributed];
    });
}

/**
 * Re-run attribution for every stored hit under (host, prefix). Bounded by the
 * prefix, so adding/removing one rule never touches the whole table.
 *
 * @return int rows updated
 */
function analyticsReattributePrefix(PDO $aDb, string $host, string $prefix, string $matchType = 'prefix'): int
{
    return analyticsWriteTransaction($aDb, function () use ($aDb, $host, $prefix, $matchType): int {
        $rules = analyticsLoadRules($aDb);
        $host = strtolower($host);
        $like = $matchType === 'exact'
            ? analyticsLikeEscape(analyticsNormalizePath($prefix))
            : analyticsLikeEscape(strtolower($prefix)) . '%';
        $sel = $aDb->prepare("SELECT id, path, site_key, course_id, substr(date_local, 1, 7) AS m FROM hits WHERE host = ? AND path LIKE ? ESCAPE '\\'");
        $sel->execute([$host, $like]);
        $upd = $aDb->prepare("UPDATE hits SET course_id = ? WHERE id = ?");
        $n = 0;
        $touchedMonths = [];
        while ($row = $sel->fetch(PDO::FETCH_ASSOC)) {
            $new = analyticsAttribute($host, (string)$row['path'], $row['site_key'] !== null ? (string)$row['site_key'] : null, $rules);
            if ($new !== $row['course_id']) {
                $upd->execute([$new, $row['id']]);
                $touchedMonths[(string)$row['m']] = true;
                $n++;
            }
        }
        // Course rollups computed before this no longer describe the data.
        analyticsMarkMonthsStale($aDb, array_keys($touchedMonths), 'reattributed prefix ' . $host . $prefix);
        return $n;
    });
}

function analyticsLikeEscape(string $s): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
}

/**
 * Add a manual attribution rule and re-attribute existing hits under it.
 *
 * @return array{message: string, type: string}
 */
function analyticsAddCoursePath(PDO $aDb, string $courseId, string $host, string $prefix, ?int $createdById, string $matchType = 'prefix'): array
{
    return analyticsWriteTransaction($aDb, function () use ($aDb, $courseId, $host, $prefix, $createdById, $matchType): array {
        $courseId = trim($courseId);
        $host = strtolower(trim($host));
        if (!in_array($matchType, ['prefix', 'exact'], true)) {
            return ['message' => 'Choose Folder and contents or File only.', 'type' => 'danger'];
        }
        if ($courseId === '' || $host === '') {
            return ['message' => 'Course and host are required.', 'type' => 'danger'];
        }
        if ($host !== '*' && !preg_match('/^[a-z0-9.-]+$/', $host)) {
            return ['message' => 'That does not look like a host name.', 'type' => 'danger'];
        }
        if ($host === '*') {
            $key = trim($prefix);
            if (!preg_match('/^[A-Za-z0-9._:-]{1,80}$/', $key)) {
                return ['message' => 'Site keys may contain letters, digits, dots, dashes, underscores and colons (max 80).', 'type' => 'danger'];
            }
            $norm = $key;
            $matchType = 'prefix';
        } elseif ($matchType === 'exact') {
            $norm = analyticsNormalizePath($prefix, false);
            if (str_ends_with($norm, '/') || str_contains($prefix, '://')) {
                return ['message' => 'Enter a file path such as /resources/guide.pdf, without the host.', 'type' => 'danger'];
            }
        } else {
            $norm = analyticsNormalizePrefix($prefix);
            if ($norm === null) {
                return ['message' => 'A path prefix must name a folder below the host root — a bare / would count the whole site.', 'type' => 'danger'];
            }
        }
        $exists = $aDb->prepare("SELECT id FROM course_paths WHERE host = ? AND path_prefix = ? AND course_id = ?");
        $exists->execute([$host, $norm, $courseId]);
        if ($exists->fetchColumn()) {
            return ['message' => 'That rule already exists.', 'type' => 'warning'];
        }
        $ins = $aDb->prepare("INSERT INTO course_paths (course_id, host, path_prefix, origin, created_by_id, match_type) VALUES (?, ?, ?, 'manual', ?, ?)");
        $ins->execute([$courseId, $host, $norm, $createdById, $matchType]);
        $n = $host === '*' ? analyticsReattributeSiteKey($aDb, $norm) : analyticsReattributePrefix($aDb, $host, $norm, $matchType);
        return ['message' => "Rule added; $n existing hit" . ($n === 1 ? '' : 's') . ' re-attributed.', 'type' => 'success'];
    });
}

/**
 * Re-run attribution for hits carrying a beacon site key.
 */
function analyticsReattributeSiteKey(PDO $aDb, string $siteKey): int
{
    return analyticsWriteTransaction($aDb, function () use ($aDb, $siteKey): int {
        $rules = analyticsLoadRules($aDb);
        $sel = $aDb->prepare("SELECT id, host, path, course_id, substr(date_local, 1, 7) AS m FROM hits WHERE site_key = ?");
        $sel->execute([$siteKey]);
        $upd = $aDb->prepare("UPDATE hits SET course_id = ? WHERE id = ?");
        $n = 0;
        $touchedMonths = [];
        while ($row = $sel->fetch(PDO::FETCH_ASSOC)) {
            $new = analyticsAttribute((string)$row['host'], (string)$row['path'], $siteKey, $rules);
            if ($new !== $row['course_id']) {
                $upd->execute([$new, $row['id']]);
                $touchedMonths[(string)$row['m']] = true;
                $n++;
            }
        }
        analyticsMarkMonthsStale($aDb, array_keys($touchedMonths), 'reattributed site key ' . $siteKey);
        return $n;
    });
}

/**
 * Delete a rule (any origin) and re-attribute the hits it covered.
 *
 * @return array{message: string, type: string}
 */
function analyticsDeleteCoursePath(PDO $aDb, int $id): array
{
    return analyticsWriteTransaction($aDb, function () use ($aDb, $id): array {
        $sel = $aDb->prepare("SELECT * FROM course_paths WHERE id = ?");
        $sel->execute([$id]);
        $rule = $sel->fetch(PDO::FETCH_ASSOC);
        if (!$rule) {
            return ['message' => 'Rule not found.', 'type' => 'warning'];
        }
        $aDb->prepare("DELETE FROM course_paths WHERE id = ?")->execute([$id]);
        $n = $rule['host'] === '*'
            ? analyticsReattributeSiteKey($aDb, (string)$rule['path_prefix'])
            : analyticsReattributePrefix($aDb, (string)$rule['host'], (string)$rule['path_prefix'], (string)$rule['match_type']);
        return ['message' => "Rule removed; $n hit" . ($n === 1 ? '' : 's') . ' re-attributed.', 'type' => 'success'];
    });
}

/**
 * Rules for one course, auto and manual.
 *
 * @return list<array<string, mixed>>
 */
function analyticsCourseRules(PDO $aDb, string $courseId): array
{
    $st = $aDb->prepare("SELECT * FROM course_paths WHERE course_id = ? ORDER BY origin = 'manual' DESC, host, path_prefix");
    $st->execute([$courseId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------------------
// Beacon (plane B) helpers
// ---------------------------------------------------------------------------

/**
 * Public beacon endpoints, separate from the Basic-Auth-protected app origin.
 * An unset or invalid URL disables snippet generation. HTTP is allowed only
 * for loopback development; deployed endpoints must use HTTPS.
 *
 * @return array{script_url: string, collect_url: string}|null
 */
function analyticsBeaconUrls(?string $publicBaseUrl = null): ?array
{
    $url = rtrim(trim($publicBaseUrl ?? (string)ANALYTICS_BEACON_PUBLIC_URL), '/');
    $parts = parse_url($url);
    if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts)
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment']) || str_contains($url, '\\')) {
        return null;
    }
    $scheme = strtolower($parts['scheme'] ?? '');
    $loopback = in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true);
    if ($scheme !== 'https' && !($scheme === 'http' && $loopback)) {
        return null;
    }
    return [
        'script_url' => $url . '/a.js',
        'collect_url' => $url . '/collect.php',
    ];
}

/**
 * Paste-in snippet for a registered course/site key, using public endpoints.
 *
 * @return array{script: string, noscript: string, script_url: string, collect_url: string}|null
 */
function analyticsBeaconSnippet(string $siteKey, ?string $publicBaseUrl = null): ?array
{
    $u = analyticsBeaconUrls($publicBaseUrl);
    if ($u === null) {
        return null;
    }
    $attrs = ' data-site="' . htmlspecialchars($siteKey, ENT_QUOTES) . '"';
    return [
        'script' => '<script async referrerpolicy="no-referrer" src="' . htmlspecialchars($u['script_url'], ENT_QUOTES) . '"' . $attrs . '></script>',
        'noscript' => '<noscript><img referrerpolicy="no-referrer" src="' . htmlspecialchars($u['collect_url'], ENT_QUOTES) . '?s=' . rawurlencode($siteKey) . '" alt=""></noscript>',
        'script_url' => $u['script_url'],
        'collect_url' => $u['collect_url'],
    ];
}

/**
 * Site keys seen on beacon hits in a range, with traffic and attribution.
 *
 * @return list<array{site_key: ?string, course_id: ?string, hits: int, visitors: int, hosts: int, last_hit: string, visitors_known: bool}>
 */
function analyticsBeaconSites(PDO $aDb, string $from, string $to, int $limit = 100): array
{
    $st = $aDb->prepare("SELECT site_key, MAX(course_id) AS course_id, COUNT(*) AS hits, COUNT(DISTINCT visitor_key) AS visitors,
            MIN(CASE WHEN EXISTS (SELECT 1 FROM analytics_identity_loss l WHERE l.hit_id = hits.id) THEN 0 ELSE 1 END) AS visitors_known, COUNT(DISTINCT host) AS hosts, MAX(date_local) AS last_hit
        FROM hits WHERE via = 'beacon' AND date_local BETWEEN ? AND ?
        GROUP BY site_key ORDER BY hits DESC LIMIT " . (int)$limit);
    $st->execute([$from, $to]);
    return array_map(fn($r) => ['site_key' => $r['site_key'], 'course_id' => $r['course_id'], 'hits' => (int)$r['hits'], 'visitors' => (int)$r['visitors'], 'visitors_known' => (bool)$r['visitors_known'], 'hosts' => (int)$r['hosts'], 'last_hit' => (string)$r['last_hit']], $st->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Hosts seen on beacon hits in a range.
 *
 * @return list<array{host: string, hits: int, visitors: int, pages: int, last_hit: string}>
 */
function analyticsBeaconHosts(PDO $aDb, string $from, string $to, int $limit = 50): array
{
    $st = $aDb->prepare("SELECT host, COUNT(*) AS hits, COUNT(DISTINCT visitor_key) AS visitors, COUNT(DISTINCT path) AS pages, MAX(date_local) AS last_hit
        FROM hits WHERE via = 'beacon' AND date_local BETWEEN ? AND ?
        GROUP BY host ORDER BY hits DESC LIMIT " . (int)$limit);
    $st->execute([$from, $to]);
    return array_map(fn($r) => ['host' => (string)$r['host'], 'hits' => (int)$r['hits'], 'visitors' => (int)$r['visitors'], 'pages' => (int)$r['pages'], 'last_hit' => (string)$r['last_hit']], $st->fetchAll(PDO::FETCH_ASSOC));
}

// ---------------------------------------------------------------------------
// Ingest runner
// ---------------------------------------------------------------------------

/**
 * List a source's log files, oldest first by name (IIS names sort by date).
 *
 * @return list<string> filenames (basename)
 */
function analyticsListLogFiles(string $dir): array
{
    $files = [];
    $dh = @opendir($dir);
    if ($dh === false) {
        return [];
    }
    while (($f = readdir($dh)) !== false) {
        if (preg_match('/^u_ex.*\.log$/i', $f) && is_file($dir . DIRECTORY_SEPARATOR . $f)) {
            $files[] = $f;
        }
    }
    closedir($dh);
    // Natural sort: daily names (u_exYYMMDD.log) sort by date either way, and
    // size-based/unlimited rollover names (u_extend2.log … u_extend10.log) keep
    // sequence order so the newest file is really the newest.
    usort($files, 'strnatcasecmp');
    return $files;
}

/**
 * Ingest a budgeted slice of every enabled source's logs. Resumable: byte
 * cursors per file in `log_files`; the newest file per source is re-tailed each
 * run and older files are marked complete once fully read.
 *
 * $config: sources (key => source cfg; defaults to analyticsLogSources()),
 * pepper (required), options (analyticsDefaultOptions() overrides),
 * max_seconds (default 45), batch_size (default 500), sync_rules (bool,
 * default true when $mainDb given).
 *
 * @param array<string, mixed> $config
 * @return array{sources: array<string, array<string, mixed>>, budget_exhausted: bool, started_at: string, finished_at: string, elapsed: float, auto_rules?: int}
 */
function analyticsIngestRunOnce(PDO $aDb, ?PDO $mainDb, array $config): array
{
    $t0 = microtime(true);
    $startedAt = gmdate('Y-m-d H:i:s');
    $sources = $config['sources'] ?? analyticsLogSources();
    $pepper = (string)($config['pepper'] ?? '');
    if ($pepper === '') {
        throw new InvalidArgumentException('analyticsIngestRunOnce: a pepper is required to key visitors');
    }
    $opts = array_replace(analyticsDefaultOptions(), $config['options'] ?? []);
    $maxSeconds = (float)($config['max_seconds'] ?? 45);
    $batchSize = max(50, (int)($config['batch_size'] ?? 500));
    // Files last modified before this are never read: older than the raw-hit
    // retention window, they would only be pruned again (and W3SVC2 holds ~14 GB
    // of 2021 logs from before logging was switched off).
    $ignoreBefore = isset($config['ignore_before'])
        ? (int)strtotime((string)$config['ignore_before'])
        : time() - 86400 * (int)($config['retention_days'] ?? 400);
    $result = ['sources' => [], 'budget_exhausted' => false, 'started_at' => $startedAt];

    if ($mainDb !== null && ($config['sync_rules'] ?? true)) {
        $sync = analyticsSyncAutoCoursePaths($aDb, $mainDb);
        $result['auto_rules'] = $sync['auto_rules'];
    }
    $insHit = $aDb->prepare("INSERT INTO hits (source, via, ts_utc, date_local, host, path, hit_type, status, title, referrer_host, referrer_path, site_key, course_id, visitor_key, ua_browser, ua_os, ua_device)
        VALUES (:source, :via, :ts_utc, :date_local, :host, :path, :hit_type, :status, :title, :referrer_host, :referrer_path, :site_key, :course_id, :visitor_key, :ua_browser, :ua_os, :ua_device)");
    // idir_pending is (re)armed only for visitors never resolved or resolved
    // longer ago than the stale window; idir_pending_since marks when it was
    // armed so the resolver can enforce the TTL.
    // idir_pending_since is the INGEST time (not the hit's log time): the
    // resolver's TTL must count from when we started holding the IDIR, or a
    // backfill of week-old logs would expire every IDIR before one lookup.
    $upsertVisitor = $aDb->prepare("INSERT INTO visitors (visitor_key, idir_pending, idir_pending_since, first_seen, last_seen)
        VALUES (:key, :idir, CASE WHEN :idir IS NULL THEN NULL ELSE :now END, :seen, :seen)
        ON CONFLICT(visitor_key) DO UPDATE SET
            last_seen = CASE WHEN excluded.last_seen > visitors.last_seen THEN excluded.last_seen ELSE visitors.last_seen END,
            first_seen = CASE WHEN excluded.first_seen < visitors.first_seen THEN excluded.first_seen ELSE visitors.first_seen END,
            idir_pending_since = CASE
                WHEN visitors.idir_pending IS NULL AND excluded.idir_pending IS NOT NULL
                     AND (visitors.resolved_at IS NULL OR visitors.resolved_at < :stale) THEN :now
                ELSE visitors.idir_pending_since
            END,
            idir_pending = CASE
                WHEN visitors.resolved_at IS NOT NULL AND visitors.resolved_at >= :stale THEN visitors.idir_pending
                ELSE COALESCE(visitors.idir_pending, excluded.idir_pending)
            END");
    $denorm = $aDb->prepare("UPDATE hits SET
            ministry = (SELECT v.ministry FROM visitors v WHERE v.visitor_key = hits.visitor_key),
            division = (SELECT v.division FROM visitors v WHERE v.visitor_key = hits.visitor_key),
            branch = (SELECT v.branch FROM visitors v WHERE v.visitor_key = hits.visitor_key)
        WHERE id BETWEEN :lo AND :hi AND visitor_key IS NOT NULL
          AND EXISTS (SELECT 1 FROM visitors v WHERE v.visitor_key = hits.visitor_key
                        AND v.resolved_at IS NOT NULL
                        -- Skip while a refresh is pending. These dimensions are
                        -- the ones we are re-checking precisely because they may
                        -- be out of date; stamping them onto the hit that
                        -- triggered the refresh froze the OLD ministry onto the
                        -- very row that proved the person had moved, and the
                        -- resolver back-fills only rows where ministry IS NULL,
                        -- so it was never corrected.
                        AND v.idir_pending IS NULL)");
    $selCursor = $aDb->prepare("SELECT byte_offset, size_seen, fields_json, completed_at, skip_reason FROM log_files WHERE source = ? AND log_dir = ? AND filename = ?");
    $upCursor = $aDb->prepare("INSERT INTO log_files (source, log_dir, filename, byte_offset, size_seen, fields_json, last_ts, completed_at, updated_at, skip_reason)
        VALUES (:source, :log_dir, :filename, :offset, :size, :fields, :last_ts, :completed, :updated, :skip_reason)
        ON CONFLICT(source, log_dir, filename) DO UPDATE SET byte_offset = excluded.byte_offset, size_seen = excluded.size_seen,
            fields_json = excluded.fields_json, last_ts = COALESCE(excluded.last_ts, log_files.last_ts),
            completed_at = excluded.completed_at, updated_at = excluded.updated_at,
            skip_reason = excluded.skip_reason");
    $insRun = $aDb->prepare("INSERT INTO ingest_runs (started_at, finished_at, source, lines_read, hits_stored, dropped_status, dropped_method, dropped_asset, dropped_bot, dropped_ignored, dropped_beacon, dropped_malformed, partial_206, files_touched, budget_exhausted, error, log_dir)
        VALUES (:started_at, :finished_at, :source, :lines_read, :hits_stored, :dropped_status, :dropped_method, :dropped_asset, :dropped_bot, :dropped_ignored, :dropped_beacon, :dropped_malformed, :partial_206, :files_touched, :budget_exhausted, :error, :log_dir)");

    $staleCutoff = gmdate('Y-m-d H:i:s', time() - 86400 * (int)($opts['stale_visitor_days'] ?? 180));
    $overBudget = fn(): bool => (microtime(true) - $t0) >= $maxSeconds;

    foreach ($sources as $key => $src) {
        $src = array_replace(['label' => $key, 'host' => '', 'log_dir' => '', 'authenticated' => false], $src);
        $src['host'] = strtolower((string)$src['host']);
        if ((string)$src['log_dir'] === '') {
            continue; // disabled
        }
        $stats = [
            'lines_read' => 0, 'hits_stored' => 0, 'dropped_status' => 0, 'dropped_method' => 0, 'dropped_asset' => 0,
            'dropped_bot' => 0, 'dropped_ignored' => 0, 'dropped_beacon' => 0, 'dropped_malformed' => 0,
            'partial_206' => 0, 'files_touched' => 0, 'files_skipped_old' => 0, 'error' => null,
        ];
        $dir = rtrim((string)$src['log_dir'], '/\\');
        if (!is_dir($dir) || !is_readable($dir)) {
            $stats['error'] = "Log directory not readable: $dir";
            $result['sources'][$key] = $stats;
            analyticsRecordRun($insRun, $startedAt, (string)$key, $stats, false, $dir);
            continue;
        }

        $files = analyticsListLogFiles($dir);
        $newest = $files !== [] ? $files[count($files) - 1] : null;

        foreach ($files as $filename) {
            if ($result['budget_exhausted']) {
                break;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $filename;
            $selCursor->execute([$key, $dir, $filename]);
            $cur = $selCursor->fetch(PDO::FETCH_ASSOC) ?: null;
            clearstatcache(true, $path);
            $size = @filesize($path);
            if ($size === false) {
                $stats['error'] = "Cannot stat $filename";
                continue;
            }
            if ($cur && $cur['completed_at'] !== null && ($cur['skip_reason'] ?? null) !== 'too_old'
                && (int)$cur['byte_offset'] === $size) {
                continue;
            }
            $mtime = (int)@filemtime($path);
            if (($cur === null || ($cur['skip_reason'] ?? null) === 'too_old') && $mtime > 0 && $mtime < $ignoreBefore) {
                // Older than the retention window: record it as done without
                // reading, and record WHY — so widening --ignore-before later
                // can reopen it (the branch above lets a 'too_old' cursor back
                // through, unlike one that was genuinely read to the end).
                $upCursor->execute([':source' => $key, ':filename' => $filename, ':offset' => 0, ':size' => $size,
                    ':fields' => null, ':last_ts' => null, ':completed' => gmdate('Y-m-d H:i:s'), ':updated' => gmdate('Y-m-d H:i:s'), ':log_dir' => $dir, ':skip_reason' => 'too_old']);
                $stats['files_skipped_old'] = ($stats['files_skipped_old'] ?? 0) + 1;
                continue;
            }
            $offset = $cur ? (int)$cur['byte_offset'] : 0;
            $fields = $cur && $cur['fields_json'] ? (json_decode((string)$cur['fields_json'], true) ?: []) : [];
            if ($offset > $size) {
                // Truncated/replaced file: start over.
                $offset = 0;
                $fields = [];
            }
            $isNewest = ($filename === $newest);
            if ($offset === $size) {
                // Nothing new. Older files that are fully read and quiet get closed out.
                if (!$isNewest && (time() - (int)@filemtime($path)) > 300) {
                    $upCursor->execute([':source' => $key, ':filename' => $filename, ':offset' => $offset, ':size' => $size,
                        ':fields' => json_encode($fields), ':last_ts' => null, ':completed' => gmdate('Y-m-d H:i:s'), ':updated' => gmdate('Y-m-d H:i:s'), ':log_dir' => $dir, ':skip_reason' => null]);
                }
                continue;
            }

            $fh = @fopen($path, 'rb');
            if ($fh === false) {
                $stats['error'] = "Cannot open $filename";
                continue;
            }
            $stats['files_touched']++;
            if ($offset > 0) {
                fseek($fh, $offset);
            }

            $batch = [];
            $batchBytes = 0;
            $lastTs = null;
            $eof = false;
            /**
             * Write a batch of hits + the cursor in one transaction.
             * @param list<array<string, mixed>> $rows
             */
            $flush = function (array $rows, int $bytes, int $newOffset, array $fieldsNow, ?string $lastTsNow) use (&$stats, $aDb, $insHit, $upsertVisitor, $denorm, $upCursor, $key, $filename, $size, $staleCutoff, $dir): void {
                if ($rows === [] && $bytes === 0) {
                    return;
                }
                $aDb->beginTransaction();
                try {
                    analyticsReserveWriter($aDb);
                    $rules = analyticsLoadRules($aDb);
                    $stored = 0;
                    $lo = null;
                    $hi = null;
                    $visitors = [];
                    foreach ($rows as $h) {
                        $h['course_id'] = analyticsAttribute($h['host'], $h['path'], $h['site_key'], $rules);
                        if ($h['via'] === 'beacon' && $h['course_id'] === null) {
                            $stats['dropped_beacon']++;
                            continue; // Unregistered caller-supplied labels are not stored.
                        }
                        $stored++;
                        $insHit->execute([
                            ':source' => $h['source'], ':via' => $h['via'], ':ts_utc' => $h['ts_utc'], ':date_local' => $h['date_local'],
                            ':host' => $h['host'], ':path' => $h['path'], ':hit_type' => $h['hit_type'], ':status' => $h['status'],
                            ':title' => $h['title'], ':referrer_host' => $h['referrer_host'], ':referrer_path' => $h['referrer_path'],
                            ':site_key' => $h['site_key'], ':course_id' => $h['course_id'], ':visitor_key' => $h['visitor_key'],
                            ':ua_browser' => $h['ua_browser'] ?? null, ':ua_os' => $h['ua_os'] ?? null, ':ua_device' => $h['ua_device'] ?? null,
                        ]);
                        $id = (int)$aDb->lastInsertId();
                        $lo ??= $id;
                        $hi = $id;
                        if ($h['visitor_key'] !== null) {
                            $vk = $h['visitor_key'];
                            $idir = $h['authenticated'] ? analyticsIdirFromUsername($h['username']) : null;
                            if (!isset($visitors[$vk])) {
                                $visitors[$vk] = ['idir' => $idir, 'first' => $h['ts_utc'], 'last' => $h['ts_utc']];
                            } else {
                                $visitors[$vk]['first'] = min($visitors[$vk]['first'], $h['ts_utc']);
                                $visitors[$vk]['last'] = max($visitors[$vk]['last'], $h['ts_utc']);
                                $visitors[$vk]['idir'] ??= $idir;
                            }
                        }
                    }
                    $nowUtc = gmdate('Y-m-d H:i:s');
                    foreach ($visitors as $vk => $v) {
                        // first_seen/last_seen use one bound value each way; SQLite picks min/max in the upsert.
                        $upsertVisitor->execute([':key' => $vk, ':idir' => $v['idir'], ':seen' => $v['first'], ':stale' => $staleCutoff, ':now' => $nowUtc]);
                        if ($v['last'] !== $v['first']) {
                            $upsertVisitor->execute([':key' => $vk, ':idir' => $v['idir'], ':seen' => $v['last'], ':stale' => $staleCutoff, ':now' => $nowUtc]);
                        }
                    }
                    if ($lo !== null) {
                        $denorm->execute([':lo' => $lo, ':hi' => $hi]);
                    }
                    $upCursor->execute([':source' => $key, ':filename' => $filename, ':offset' => $newOffset, ':size' => $size,
                        ':fields' => json_encode($fieldsNow), ':last_ts' => $lastTsNow, ':completed' => null, ':updated' => gmdate('Y-m-d H:i:s'), ':log_dir' => $dir, ':skip_reason' => null]);
                    $aDb->commit();
                } catch (Throwable $e) {
                    $aDb->rollBack();
                    throw $e;
                }
                $stats['hits_stored'] += $stored;
            };

            while (true) {
                $line = fgets($fh);
                if ($line === false) {
                    $eof = true;
                    break;
                }
                if (!str_ends_with($line, "\n")) {
                    // Partial line still being written — leave it for next run.
                    $eof = true;
                    break;
                }
                $len = strlen($line);
                if ($line[0] === '#') {
                    $f = analyticsParseFieldsDirective(rtrim($line, "\r\n"));
                    if ($f !== []) {
                        $fields = $f;
                    }
                    $offset += $len;
                    $batchBytes += $len;
                } else {
                    $stats['lines_read']++;
                    $row = analyticsParseLogLine($line, $fields);
                    $built = analyticsBuildHit($row, (string)$key, $src, $opts, $pepper);
                    if (isset($built['hit'])) {
                        $h = $built['hit'];
                        $batch[] = $h;
                        $lastTs = $h['ts_utc'];
                    } else {
                        $reason = $built['drop'] ?? 'malformed';
                        $stats['dropped_' . $reason] = ($stats['dropped_' . $reason] ?? 0) + 1;
                        if ($reason === 'status' && ($built['status'] ?? 0) === 206) {
                            $stats['partial_206']++;
                        }
                    }
                    $offset += $len;
                    $batchBytes += $len;
                }

                if (count($batch) >= $batchSize || $batchBytes >= 4 * 1024 * 1024) {
                    $flush($batch, $batchBytes, $offset, $fields, $lastTs);
                    $batch = [];
                    $batchBytes = 0;
                    if ($overBudget()) {
                        $result['budget_exhausted'] = true;
                        break;
                    }
                }
            }
            $flush($batch, $batchBytes, $offset, $fields, $lastTs);
            $batch = [];
            $batchBytes = 0;
            fclose($fh);

            if ($eof && !$isNewest && !$result['budget_exhausted'] && (time() - (int)@filemtime($path)) > 300) {
                $upCursor->execute([':source' => $key, ':filename' => $filename, ':offset' => $offset, ':size' => $size,
                    ':fields' => json_encode($fields), ':last_ts' => $lastTs, ':completed' => gmdate('Y-m-d H:i:s'), ':updated' => gmdate('Y-m-d H:i:s'), ':log_dir' => $dir, ':skip_reason' => null]);
            }
            if (!$result['budget_exhausted'] && $overBudget()) {
                $result['budget_exhausted'] = true;
            }
        }

        $result['sources'][$key] = $stats;
        analyticsRecordRun($insRun, $startedAt, (string)$key, $stats, $result['budget_exhausted'], $dir);
        // A pass that read nothing and hit no budget has caught this source up.
        // analyticsRecordRun() drops quiet ticks, so without this a source that
        // once stopped on the batch boundary would stay marked behind forever.
        if (
            !$result['budget_exhausted']
            && ($stats['lines_read'] ?? 0) === 0
            && empty($stats['error'])
        ) {
            analyticsRecordCaughtUp($aDb, (string)$key, $dir);
        }
    }

    $result['finished_at'] = gmdate('Y-m-d H:i:s');
    $result['elapsed'] = round(microtime(true) - $t0, 3);
    return $result;
}

/**
 * @param array<string, mixed> $stats
 */
function analyticsRecordRun(PDOStatement $insRun, string $startedAt, string $source, array $stats, bool $budgetExhausted, ?string $logDir = null): void
{
    if (($stats['lines_read'] ?? 0) === 0 && ($stats['files_touched'] ?? 0) === 0 && empty($stats['error']) && !$budgetExhausted) {
        return; // quiet no-op tick: don't clutter the run log
    }
    $insRun->execute([
        ':log_dir' => $logDir,
        ':started_at' => $startedAt,
        ':finished_at' => gmdate('Y-m-d H:i:s'),
        ':source' => $source,
        ':lines_read' => (int)($stats['lines_read'] ?? 0),
        ':hits_stored' => (int)($stats['hits_stored'] ?? 0),
        ':dropped_status' => (int)($stats['dropped_status'] ?? 0),
        ':dropped_method' => (int)($stats['dropped_method'] ?? 0),
        ':dropped_asset' => (int)($stats['dropped_asset'] ?? 0),
        ':dropped_bot' => (int)($stats['dropped_bot'] ?? 0),
        ':dropped_ignored' => (int)($stats['dropped_ignored'] ?? 0),
        ':dropped_beacon' => (int)($stats['dropped_beacon'] ?? 0),
        ':dropped_malformed' => (int)($stats['dropped_malformed'] ?? 0),
        ':partial_206' => (int)($stats['partial_206'] ?? 0),
        ':files_touched' => (int)($stats['files_touched'] ?? 0),
        ':budget_exhausted' => $budgetExhausted ? 1 : 0,
        ':error' => $stats['error'] ?? null,
    ]);
}

/**
 * Per-source status for the settings/overview pages: is the folder readable,
 * how many files, newest file and its mtime, last ingested timestamp, last run.
 *
 * @param array<string, array<string, mixed>>|null $sources
 * @return array<string, array<string, mixed>>
 */
function analyticsSourceStatus(PDO $aDb, ?array $sources = null): array
{
    $sources ??= analyticsLogSources();
    $out = [];
    $lastTs = $aDb->prepare("SELECT MAX(last_ts) FROM log_files WHERE source = ?");
    $lastRun = $aDb->prepare("SELECT * FROM ingest_runs WHERE source = ? ORDER BY id DESC LIMIT 1");
    $hitCount = $aDb->prepare("SELECT COUNT(*) FROM hits WHERE source = ?");
    foreach ($sources as $key => $src) {
        $dir = rtrim((string)($src['log_dir'] ?? ''), '/\\');
        $row = ['key' => $key, 'label' => $src['label'] ?? $key, 'host' => $src['host'] ?? '', 'log_dir' => $dir,
            'enabled' => $dir !== '', 'readable' => false, 'file_count' => 0, 'newest_file' => null, 'newest_mtime' => null,
            'last_ingested_ts' => null, 'hits' => 0, 'last_run' => null];
        if ($dir !== '' && is_dir($dir) && is_readable($dir)) {
            $row['readable'] = true;
            $files = analyticsListLogFiles($dir);
            $row['file_count'] = count($files);
            if ($files !== []) {
                $n = $files[count($files) - 1];
                $row['newest_file'] = $n;
                $mt = @filemtime($dir . DIRECTORY_SEPARATOR . $n);
                $row['newest_mtime'] = $mt ? gmdate('Y-m-d H:i:s', $mt) : null;
            }
        }
        $lastTs->execute([$key]);
        $row['last_ingested_ts'] = $lastTs->fetchColumn() ?: null;
        $lastRun->execute([$key]);
        $row['last_run'] = $lastRun->fetch(PDO::FETCH_ASSOC) ?: null;
        $hitCount->execute([$key]);
        $row['hits'] = (int)$hitCount->fetchColumn();
        $out[$key] = $row;
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Pepper
// ---------------------------------------------------------------------------

/**
 * The visitor-key pepper: 32 random bytes kept encrypted in app_settings,
 * generated on first use. Needs the main DB connection (global $db via
 * app_settings.php) and LSAPP_ENCRYPTION_KEY.
 */
function analyticsPepper(): string
{
    require_once __DIR__ . '/app_settings.php';
    $p = getAppSetting('analytics_pepper_encrypted');
    if (is_string($p) && $p !== '') {
        return $p;
    }
    // A stored pepper that will not decrypt is NOT a first run. getAppSetting()
    // reports both as null, so minting here would silently replace the secret
    // every existing visitor_key was derived from — orphaning the lot, with no
    // rotation stamp and no log line, until the numbers quietly changed. The
    // stored value is left untouched: with the right LSAPP_ENCRYPTION_KEY it is
    // still good.
    if (appSettingExists('analytics_pepper_encrypted')) {
        throw new RuntimeException(
            'The analytics visitor-key pepper is stored but could not be decrypted. '
            . 'LSAPP_ENCRYPTION_KEY is missing or does not match the one it was written with. '
            . 'Refusing to mint a replacement: that would orphan every visitor key recorded so far.'
        );
    }
    if (!isEncryptionConfigured()) {
        throw new RuntimeException('Analytics needs LSAPP_ENCRYPTION_KEY to store the visitor-key pepper.');
    }
    $new = base64_encode(random_bytes(32));
    if (!setAppSetting('analytics_pepper_encrypted', $new)) {
        throw new RuntimeException('Could not store the analytics pepper in app_settings.');
    }
    return $new;
}

/**
 * Replace the pepper. Every existing visitor key is orphaned from any future
 * identity (uniques restart; nothing already stored becomes more identifiable).
 * The "anonymize properly" lever — super-only, confirmed in the UI.
 *
 * @return array{message: string, type: string}
 */
function analyticsRotatePepper(): array
{
    require_once __DIR__ . '/app_settings.php';
    if (!isEncryptionConfigured()) {
        return ['message' => 'LSAPP_ENCRYPTION_KEY is not set; the pepper cannot be stored.', 'type' => 'danger'];
    }
    if (!setAppSetting('analytics_pepper_encrypted', base64_encode(random_bytes(32)))) {
        return ['message' => 'Could not store the new pepper.', 'type' => 'danger'];
    }
    setAppSetting('analytics_pepper_rotated_at', gmdate('Y-m-d H:i:s'));
    return ['message' => 'Pepper rotated. Visitor keys recorded from now on cannot be linked to earlier ones.', 'type' => 'success'];
}

// ---------------------------------------------------------------------------
// Read side
// ---------------------------------------------------------------------------

/**
 * A date query parameter, or null if it is anything else.
 *
 * `?from[]=1` arrives as an array, and PHP's string type declarations reject
 * it with an uncaught TypeError — a 500 on every analytics page and on the
 * course stats tab, reachable by any authenticated user and without even
 * needing a valid range preset.
 */
function analyticsDateParam(mixed $value): ?string
{
    return is_string($value) ? $value : null;
}

/**
 * Resolve a date-range preset ('30d', '90d', '365d', 'all', 'custom') into
 * from/to (inclusive, local dates).
 *
 * @return array{preset: string, from: string, to: string, label: string}
 */
function analyticsRange(string $preset, ?string $from, ?string $to, ?string $today = null): array
{
    $today ??= date('Y-m-d');
    $presets = ['30d' => [30, 'Last 30 days'], '90d' => [90, 'Last 90 days'], '365d' => [365, 'Last 12 months']];
    if ($preset === 'custom') {
        $ok = fn(?string $d): bool => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && strtotime($d) !== false;
        if ($ok($from) && $ok($to) && $from <= $to) {
            return ['preset' => 'custom', 'from' => (string)$from, 'to' => (string)$to, 'label' => date('j M Y', strtotime((string)$from)) . ' – ' . date('j M Y', strtotime((string)$to))];
        }
        $preset = '30d';
    }
    if ($preset === 'all') {
        return ['preset' => 'all', 'from' => '1970-01-01', 'to' => $today, 'label' => 'All time'];
    }
    if (!isset($presets[$preset])) {
        $preset = '30d';
    }
    [$days, $label] = $presets[$preset];
    $fromDate = date('Y-m-d', strtotime($today . ' -' . ($days - 1) . ' days'));
    return ['preset' => $preset, 'from' => $fromDate, 'to' => $today, 'label' => $label];
}

/**
 * WHERE clause + params for a rollup scope against the hits table.
 *
 * @return array{0: string, 1: list<string>}
 */
function analyticsScopeWhere(string $scopeType, string $scopeKey): array
{
    switch ($scopeType) {
        case 'source':
            return ['source = ?', [$scopeKey]];
        case 'course':
            return ['course_id = ?', [$scopeKey]];
        case 'page':
            [$host, $path] = array_pad(explode('|', $scopeKey, 2), 2, '');
            return ['host = ? AND path = ?', [$host, $path]];
        case 'ministry':
            return $scopeKey === '' ? ['ministry IS NULL', []] : ['ministry = ?', [$scopeKey]];
        default:
            return ['1 = 1', []];
    }
}

/**
 * How to count uniques over [from, to] once hits older than $identifiableFrom
 * have lost their keys. Per month intersecting the range:
 *   - months not yet rolled up still carry every key → counted exactly (they
 *     are always the most recent months, so the exact window is contiguous);
 *   - rolled-up months fully inside the de-identified part → month rollup;
 *   - the boundary month (the one the horizon falls in, if rolled up) →
 *     month uniques minus the exact uniques of its identifiable tail, i.e.
 *     the visitors seen only in its de-identified head — exact for that month;
 *   - other partially covered rolled-up months (range start / a historical
 *     range end) → day rollups over the covered days, capped by the month.
 * Summing across periods still overcounts people who return across them, so
 * any range reaching past the horizon is flagged approximate.
 *
 * @return array{exact_from: string, full_months: list<string>, partials: list<array{0: string, 1: string, 2: string}>, boundary: ?array{month: string, tail_from: string, tail_to: string, head_from: string, head_to: string, starts_mid: bool}}|null
 *         null when the whole range is still identifiable
 */
function analyticsApproxPlan(PDO $aDb, string $from, string $to, string $identifiableFrom): ?array
{
    if ($from >= $identifiableFrom) {
        return null;
    }
    $lastDeid = min($to, date('Y-m-d', strtotime($identifiableFrom . ' -1 day')));
    if ($lastDeid < $from) {
        return null;
    }
    $rolled = array_fill_keys(array_map('strval', $aDb->query("SELECT DISTINCT period_key FROM rollups WHERE period_type = 'month' AND scope_type = 'site'")->fetchAll(PDO::FETCH_COLUMN)), true);
    $st = $aDb->prepare("SELECT DISTINCT substr(date_local, 1, 7) FROM hits WHERE date_local BETWEEN ? AND ?");
    $st->execute([$from, $lastDeid]);
    $withHits = array_fill_keys(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
    $plan = ['exact_from' => max($from, $identifiableFrom), 'full_months' => [], 'partials' => [], 'boundary' => null];
    $lastMonth = substr($lastDeid, 0, 7);
    $m = substr($from, 0, 7);
    while ($m <= $lastMonth) {
        $mStart = $m . '-01';
        $mEnd = date('Y-m-t', strtotime($mStart));
        if (!isset($rolled[$m])) {
            if (isset($withHits[$m])) {
                // Has hits but no rollup ⇒ not de-identified ⇒ keys intact: count from here exactly.
                $plan['exact_from'] = max($from, $mStart);
                break;
            }
            // No hits, no rollup: nothing to count here.
            $m = date('Y-m', strtotime($mStart . ' +1 month'));
            continue;
        }
        $covFrom = max($from, $mStart);
        $covTo = min($lastDeid, $mEnd);
        if ($covFrom === $mStart && $covTo === $mEnd) {
            $plan['full_months'][] = $m;
        } elseif ($m === $lastMonth && $to >= $identifiableFrom) {
            $plan['boundary'] = ['month' => $m, 'tail_from' => $identifiableFrom, 'tail_to' => min($to, $mEnd),
                'head_from' => $covFrom, 'head_to' => $covTo, 'starts_mid' => $covFrom !== $mStart];
        } else {
            $plan['partials'][] = [$covFrom, $covTo, $m];
        }
        $m = date('Y-m', strtotime($mStart . ' +1 month'));
    }
    if ($plan['full_months'] === [] && $plan['partials'] === [] && $plan['boundary'] === null) {
        return null; // nothing rolled up yet: the exact window covers the range
    }
    return $plan;
}

/**
 * Hit totals held only in the rollups: months inside [from, to] that have a
 * month rollup for this scope but no raw hits left, because retention pruned
 * them. A month that still has any raw row is left alone, so these never
 * double-count.
 *
 * @return array{hits: int, page_hits: int, download_hits: int, first_month: ?string}
 */
function analyticsPrunedMonthTotals(PDO $aDb, string $scopeType, string $scopeKey, string $from, string $to): array
{
    [$where, $params] = analyticsScopeWhere($scopeType, $scopeKey);
    $st = $aDb->prepare("SELECT DISTINCT substr(date_local, 1, 7) AS m FROM hits WHERE $where AND date_local BETWEEN ? AND ?");
    $st->execute(array_merge($params, [$from, $to]));
    $withRaw = array_fill_keys(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), true);

    $rs = $aDb->prepare("SELECT period_key, hits, page_hits, download_hits FROM rollups
        WHERE period_type = 'month' AND scope_type = ? AND scope_key = ? AND period_key BETWEEN ? AND ?");
    $rs->execute([$scopeType, $scopeKey, substr($from, 0, 7), substr($to, 0, 7)]);

    $out = ['hits' => 0, 'page_hits' => 0, 'download_hits' => 0, 'first_month' => null];
    foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $m = (string)$row['period_key'];
        if (isset($withRaw[$m])) {
            continue;
        }
        $out['hits'] += (int)$row['hits'];
        $out['page_hits'] += (int)$row['page_hits'];
        $out['download_hits'] += (int)$row['download_hits'];
        if ($out['first_month'] === null || $m < $out['first_month']) {
            $out['first_month'] = $m;
        }
    }
    return $out;
}

/**
 * Rollup-based part of the uniques estimate for one scope, per the plan.
 *
 * @return array{sum: int, known: bool} known = false when a contributing month
 *         could not be recomputed after its data changed (see month_state)
 *
 * @param array{exact_from: string, full_months: list<string>, partials: list<array{0: string, 1: string, 2: string}>, boundary: ?array{month: string, tail_from: string, tail_to: string, head_from: string, head_to: string, starts_mid: bool}} $plan
 */
function analyticsApproxSum(PDO $aDb, string $scopeType, string $scopeKey, array $plan): array
{
    $hasDays = in_array($scopeType, ['site', 'source', 'course'], true);
    // Any contributing figure that could not be recomputed after its data
    // changed poisons the whole sum: we would be adding a number we know the
    // data no longer supports. Surfaced as unknown instead.
    $unknown = false;
    $month = function (string $m) use ($aDb, $scopeType, $scopeKey, &$unknown): int {
        $st = $aDb->prepare("SELECT COALESCE(SUM(visitors), 0) AS v, COALESCE(MIN(visitors_known), 1) AS known FROM rollups WHERE period_type = 'month' AND scope_type = ? AND scope_key = ? AND period_key = ?");
        $st->execute([$scopeType, $scopeKey, $m]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['v' => 0, 'known' => 1];
        if ((int)$r['known'] === 0) {
            $unknown = true;
        }
        return (int)$r['v'];
    };
    $days = function (string $d1, string $d2) use ($aDb, $scopeType, $scopeKey, &$unknown): int {
        $st = $aDb->prepare("SELECT COALESCE(SUM(visitors), 0) AS v, COALESCE(MIN(visitors_known), 1) AS known FROM rollups WHERE period_type = 'day' AND scope_type = ? AND scope_key = ? AND period_key BETWEEN ? AND ?");
        $st->execute([$scopeType, $scopeKey, $d1, $d2]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['v' => 0, 'known' => 1];
        if ((int)$r['known'] === 0) {
            $unknown = true;
        }
        return (int)$r['v'];
    };
    // A hard ceiling that needs no keys and no rollups: a window cannot hold
    // more unique visitors than it holds hits. Day rollups only exist for
    // site/source/course, so without this the page and ministry scopes fell
    // back to adding a partially covered month WHOLE — a three-day window over
    // a busy month contributing that month's entire unique count.
    $hitsIn = function (string $d1, string $d2) use ($aDb, $scopeType, $scopeKey): int {
        [$w, $p] = analyticsScopeWhere($scopeType, $scopeKey);
        $st = $aDb->prepare("SELECT COUNT(*) FROM hits WHERE $w AND date_local BETWEEN ? AND ?");
        $st->execute(array_merge($p, [$d1, $d2]));
        return (int)$st->fetchColumn();
    };

    $sum = 0;
    foreach ($plan['full_months'] as $m) {
        $sum += $month($m);
    }
    foreach ($plan['partials'] as [$dFrom, $dTo, $m]) {
        $capped = min($month($m), $hitsIn($dFrom, $dTo));
        $sum += $hasDays ? min($days($dFrom, $dTo), $capped) : $capped;
    }
    if ($plan['boundary'] !== null) {
        $b = $plan['boundary'];
        [$where, $params] = analyticsScopeWhere($scopeType, $scopeKey);
        $st = $aDb->prepare("SELECT COUNT(DISTINCT visitor_key) FROM hits WHERE $where AND date_local BETWEEN ? AND ?");
        $st->execute(array_merge($params, [$b['tail_from'], $b['tail_to']]));
        $headOnly = max(0, $month($b['month']) - (int)$st->fetchColumn());
        $headOnly = min($headOnly, $hitsIn($b['head_from'], $b['head_to']));
        if ($b['starts_mid'] && $hasDays) {
            $headOnly = min($headOnly, $days($b['head_from'], $b['head_to']));
        }
        $sum += $headOnly;
    }
    return ['sum' => $sum, 'known' => !$unknown];
}

/**
 * Unique visitors for one scope over [from, to]: exact (COUNT DISTINCT) over
 * the still-keyed part, plus the rollup-based estimate for the de-identified
 * part. Flagged approximate whenever the estimate contributed.
 *
 * @return array{visitors: int, approx: bool, known: bool}
 */
function analyticsVisitorsFor(PDO $aDb, string $scopeType, string $scopeKey, string $from, string $to, ?string $identifiableFrom): array
{
    [$where, $params] = analyticsScopeWhere($scopeType, $scopeKey);
    if (analyticsHasIdentityLoss($aDb, $scopeType, $scopeKey, $from, $to)) {
        return ['visitors' => 0, 'approx' => false, 'known' => false];
    }
    $plan = $identifiableFrom !== null ? analyticsApproxPlan($aDb, $from, $to, $identifiableFrom) : null;
    $exactFrom = $plan !== null ? $plan['exact_from'] : $from;
    $exact = 0;
    if ($exactFrom <= $to) {
        $st = $aDb->prepare("SELECT COUNT(DISTINCT visitor_key) FROM hits WHERE $where AND date_local BETWEEN ? AND ?");
        $st->execute(array_merge($params, [$exactFrom, $to]));
        $exact = (int)$st->fetchColumn();
    }
    if ($plan === null) {
        return ['visitors' => $exact, 'approx' => false, 'known' => true];
    }
    $part = analyticsApproxSum($aDb, $scopeType, $scopeKey, $plan);
    return ['visitors' => $exact + $part['sum'], 'approx' => true, 'known' => $part['known']];
}

/**
 * Batched form for table rows: scope_key => rollup-based part of the estimate.
 * Rows already carry COUNT(DISTINCT visitor_key) over the whole range, which
 * equals the exact part (de-identified rows are NULL and don't count), except
 * for the boundary month's tail, which the boundary term subtracts itself.
 *
 * @param list<string> $keys
 * @return array<string, array{sum: int, known: bool}>
 */
function analyticsApproxVisitorsBatch(PDO $aDb, string $scopeType, array $keys, string $from, string $to, ?string $identifiableFrom): array
{
    $plan = $identifiableFrom !== null ? analyticsApproxPlan($aDb, $from, $to, $identifiableFrom) : null;
    if ($keys === []) {
        return [];
    }
    $out = [];
    foreach (array_values(array_unique($keys)) as $k) {
        $out[$k] = $plan !== null ? analyticsApproxSum($aDb, $scopeType, $k, $plan) : ['sum' => 0, 'known' => true];
        if (analyticsHasIdentityLoss($aDb, $scopeType, $k, $from, $to)) {
            $out[$k]['known'] = false;
        }
    }
    return $out;
}

/**
 * Frozen monthly uniques for a scope, 'Y-m' => visitors, for chart buckets.
 *
 * @return array<string, int|null> null = the month's uniques are no longer knowable
 */
function analyticsMonthUniques(PDO $aDb, string $scopeType, string $scopeKey, string $from, string $to): array
{
    $st = $aDb->prepare("SELECT period_key, visitors, visitors_known FROM rollups WHERE period_type = 'month' AND scope_type = ? AND scope_key = ? AND period_key BETWEEN ? AND ?");
    $st->execute([$scopeType, $scopeKey, substr($from, 0, 7), substr($to, 0, 7)]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        // NULL, not the stored figure: a month whose data changed after its
        // keys were destroyed has a number we know is no longer supported.
        // Charting it anyway is the one thing the unknown state exists to stop.
        $out[(string)$r['period_key']] = (int)$r['visitors_known'] === 0 ? null : (int)$r['visitors'];
    }
    return $out;
}

/**
 * @return array{page_hits: int, download_hits: int, hits: int, visitors: int, visitors_approx: bool, visitors_known: bool, anonymous_hits: int, active_days: int, first_hit: ?string, last_hit: ?string}
 */
function analyticsCourseSummary(PDO $aDb, string $courseId, string $from, string $to, ?string $identifiableFrom = null): array
{
    $st = $aDb->prepare("SELECT
            SUM(CASE WHEN hit_type = 'page' THEN 1 ELSE 0 END) AS page_hits,
            SUM(CASE WHEN hit_type = 'download' THEN 1 ELSE 0 END) AS download_hits,
            COUNT(*) AS hits,
            SUM(CASE WHEN visitor_key IS NULL AND NOT EXISTS (SELECT 1 FROM analytics_identity_loss l WHERE l.hit_id = hits.id) THEN 1 ELSE 0 END) AS anonymous_hits,
            COUNT(DISTINCT date_local) AS active_days,
            MIN(date_local) AS first_hit, MAX(date_local) AS last_hit
        FROM hits WHERE course_id = ? AND date_local BETWEEN ? AND ?");
    $st->execute([$courseId, $from, $to]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $v = analyticsVisitorsFor($aDb, 'course', $courseId, $from, $to, $identifiableFrom);

    // Visitor totals already fall back to rollups once raw hits age out, so hit
    // totals have to as well — otherwise an all-time range reports zero hits
    // alongside a positive visitor estimate for the same period, which is not a
    // rounding difference but a self-contradiction. Only months with NO raw
    // hits left are taken from the rollup, so nothing is counted twice.
    $rolled = analyticsPrunedMonthTotals($aDb, 'course', $courseId, $from, $to);
    $r['hits'] = (int)($r['hits'] ?? 0) + $rolled['hits'];
    $r['page_hits'] = (int)($r['page_hits'] ?? 0) + $rolled['page_hits'];
    $r['download_hits'] = (int)($r['download_hits'] ?? 0) + $rolled['download_hits'];
    if (($r['first_hit'] ?? null) === null || ($rolled['first_month'] !== null && $rolled['first_month'] . '-01' < (string)$r['first_hit'])) {
        $r['first_hit'] = $rolled['first_month'] !== null ? $rolled['first_month'] . '-01' : ($r['first_hit'] ?? null);
    }

    return [
        'page_hits' => (int)($r['page_hits'] ?? 0),
        'download_hits' => (int)($r['download_hits'] ?? 0),
        'hits' => (int)($r['hits'] ?? 0),
        'visitors' => $v['visitors'],
        'visitors_approx' => $v['approx'],
        'visitors_known' => $v['known'],
        // De-identified hits are not "anonymous"; only count rows never keyed. Approximate
        // by subtracting nothing — anonymity is judged on the identifiable window only.
        'anonymous_hits' => (int)($r['anonymous_hits'] ?? 0),
        'active_days' => (int)($r['active_days'] ?? 0),
        'first_hit' => $r['first_hit'] ?? null,
        'last_hit' => $r['last_hit'] ?? null,
    ];
}

/**
 * Dense daily series (zero-filled) of hits and unique visitors for a course.
 *
 * @return array<string, array{hits: int, visitors: int|null}>
 */
function analyticsCourseDaily(PDO $aDb, string $courseId, string $from, string $to, ?string $identifiableFrom = null): array
{
    $st = $aDb->prepare("SELECT date_local, COUNT(*) AS hits, COUNT(DISTINCT visitor_key) AS visitors
        FROM hits WHERE course_id = ? AND date_local BETWEEN ? AND ? GROUP BY date_local");
    $st->execute([$courseId, $from, $to]);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[$r['date_local']] = ['hits' => (int)$r['hits'], 'visitors' => (int)$r['visitors']];
    }
    analyticsOverlayDayRollups($aDb, $rows, 'course', $courseId, $from, $to, $identifiableFrom);
    return analyticsDenseDays($rows, $from, $to);
}

/**
 * For de-identified days, take the day's unique-visitor count from the day
 * rollup computed while the keys still existed.
 *
 * @param array<string, array{hits: int, visitors: int|null}> $rows
 */
function analyticsOverlayDayRollups(PDO $aDb, array &$rows, string $scopeType, string $scopeKey, string $from, string $to, ?string $identifiableFrom): void
{
    [$where, $params] = analyticsScopeWhere($scopeType, $scopeKey);
    $lost = $aDb->prepare("SELECT DISTINCT date_local FROM hits WHERE $where AND date_local BETWEEN ? AND ?
        AND EXISTS (SELECT 1 FROM analytics_identity_loss l WHERE l.hit_id = hits.id AND l.uncertain = 1)");
    $lost->execute(array_merge($params, [$from, $to]));
    foreach ($lost->fetchAll(PDO::FETCH_COLUMN) as $day) {
        $day = (string)$day;
        if (isset($rows[$day])) {
            $rows[$day]['visitors'] = null;
        }
    }
    if ($identifiableFrom === null || $from >= $identifiableFrom) {
        return;
    }
    $lastDay = min($to, date('Y-m-d', strtotime($identifiableFrom . ' -1 day')));
    if ($lastDay < $from) {
        return;
    }
    $st = $aDb->prepare("SELECT period_key, visitors, visitors_known FROM rollups WHERE period_type = 'day' AND scope_type = ? AND scope_key = ? AND period_key BETWEEN ? AND ?");
    $st->execute([$scopeType, $scopeKey, $from, $lastDay]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = (string)$r['period_key'];
        if (!isset($rows[$k])) {
            continue;
        }
        $rows[$k]['visitors'] = $rows[$k]['visitors'] === null || (int)$r['visitors_known'] === 0
            ? null : max($rows[$k]['visitors'], (int)$r['visitors']);
    }
}

/**
 * Zero-fill a date => stats map across [from, to]. For 'all' ranges the series
 * starts at the first day with data.
 *
 * @param array<string, array{hits: int, visitors: int|null}> $rows
 * @return array<string, array{hits: int, visitors: int|null}>
 */
function analyticsDenseDays(array $rows, string $from, string $to): array
{
    if ($from === '1970-01-01') {
        $from = $rows === [] ? $to : min(array_keys($rows));
    }
    $out = [];
    $d = strtotime($from);
    $end = strtotime($to);
    if ($d === false || $end === false) {
        return $rows;
    }
    // Guard against pathological ranges: cap at ~3 years of days.
    $limit = 1100;
    while ($d <= $end && $limit-- > 0) {
        $k = date('Y-m-d', $d);
        $out[$k] = $rows[$k] ?? ['hits' => 0, 'visitors' => 0];
        $d = strtotime('+1 day', $d);
    }
    return $out;
}

/**
 * Collapse a daily series into weekly or monthly buckets when it is too long
 * to chart day-by-day.
 *
 * @param array<string, array{hits: int, visitors: int|null}> $daily
 * @param array<string, int|null> $monthUniques null = that month's uniques are no longer knowable 'Y-m' => exact monthly uniques (frozen rollups) where known
 * @return array{labels: list<string>, hits: list<int>, visitors: list<int|null>, unit: string}
 */
function analyticsBucketSeries(array $daily, array $monthUniques = []): array
{
    $n = count($daily);
    $unit = $n <= 62 ? 'day' : ($n <= 400 ? 'week' : 'month');
    $buckets = [];
    foreach ($daily as $date => $v) {
        $ts = strtotime($date) ?: 0;
        $key = match ($unit) {
            'day' => $date,
            'week' => date('Y-m-d', strtotime('monday this week', $ts)),
            default => date('Y-m', $ts),
        };
        if (!isset($buckets[$key])) {
            $buckets[$key] = ['hits' => 0, 'visitors' => 0];
        }
        $buckets[$key]['hits'] += $v['hits'];
        // Visitors are not additive across days; a bucket's figure is the max daily
        // uniques inside it — honest lower bound — unless a frozen month rollup
        // gives the exact monthly figure.
        $buckets[$key]['visitors'] = $buckets[$key]['visitors'] === null || $v['visitors'] === null
            ? null : max($buckets[$key]['visitors'], $v['visitors']);
    }
    if ($unit === 'month') {
        foreach ($buckets as $key => &$b) {
            // A null month is one whose uniques are no longer knowable. Leave
            // the bucket on its max-daily lower bound rather than charting a
            // figure the data cannot support — isset() already skips nulls, but
            // say so, because that is a behaviour we depend on rather than a
            // side effect.
            if (array_key_exists($key, $monthUniques)) {
                $b['visitors'] = $monthUniques[$key] === null || $b['visitors'] === null
                    ? null : max($b['visitors'], $monthUniques[$key]);
            }
        }
        unset($b);
    }
    return [
        'labels' => array_keys($buckets),
        'hits' => array_values(array_map(fn($b) => $b['hits'], $buckets)),
        'visitors' => array_values(array_map(fn($b) => $b['visitors'], $buckets)),
        'unit' => $unit,
    ];
}

/**
 * @return list<array{host: string, path: string, hit_type: string, hits: int, visitors: int, last_hit: string, visitors_approx: bool}>
 */
function analyticsCourseTopPages(PDO $aDb, string $courseId, string $from, string $to, int $limit = 25, ?string $identifiableFrom = null): array
{
    $st = $aDb->prepare("SELECT host, path, hit_type, COUNT(*) AS hits, COUNT(DISTINCT visitor_key) AS visitors, MAX(date_local) AS last_hit
        FROM hits WHERE course_id = ? AND date_local BETWEEN ? AND ? AND via = 'log'
        GROUP BY host, path, hit_type ORDER BY hits DESC, path LIMIT ?");
    $st->bindValue(1, $courseId);
    $st->bindValue(2, $from);
    $st->bindValue(3, $to);
    $st->bindValue(4, $limit, PDO::PARAM_INT);
    $st->execute();
    $rows = array_map(fn($r) => ['host' => $r['host'], 'path' => $r['path'], 'hit_type' => $r['hit_type'], 'hits' => (int)$r['hits'], 'visitors' => (int)$r['visitors'], 'last_hit' => (string)$r['last_hit'], 'visitors_approx' => false], $st->fetchAll(PDO::FETCH_ASSOC));
    return analyticsApplyApproxToRows($aDb, $rows, 'page', fn(array $r) => $r['host'] . '|' . $r['path'], $from, $to, $identifiableFrom);
}

/**
 * Add the de-identified months' rollup visitors to each row's exact count and
 * flag the row approximate. Rows are the table's own page of results, so this
 * stays bounded.
 *
 * @param list<array<string, mixed>> $rows
 * @param callable(array<string, mixed>): string $keyOf
 * @return list<array<string, mixed>>
 */
function analyticsApplyApproxToRows(PDO $aDb, array $rows, string $scopeType, callable $keyOf, string $from, string $to, ?string $identifiableFrom): array
{
    if ($rows === []) {
        return $rows;
    }
    $approx = analyticsApproxVisitorsBatch($aDb, $scopeType, array_map($keyOf, $rows), $from, $to, $identifiableFrom);
    foreach ($rows as &$r) {
        $k = $keyOf($r);
        $part = $approx[$k] ?? ['sum' => 0, 'known' => true];
        $r['visitors'] = (int)$r['visitors'] + $part['sum'];
        $r['visitors_approx'] = $identifiableFrom !== null && $from < $identifiableFrom;
        $r['visitors_known'] = $part['known'];
    }
    unset($r);
    return $rows;
}

/**
 * @return list<array{referrer_host: ?string, hits: int}>
 */
function analyticsCourseReferrers(PDO $aDb, string $courseId, string $from, string $to, int $limit = 15): array
{
    $st = $aDb->prepare("SELECT referrer_host, COUNT(*) AS hits
        FROM hits WHERE course_id = ? AND date_local BETWEEN ? AND ?
        GROUP BY referrer_host ORDER BY hits DESC, referrer_host LIMIT ?");
    $st->bindValue(1, $courseId);
    $st->bindValue(2, $from);
    $st->bindValue(3, $to);
    $st->bindValue(4, $limit, PDO::PARAM_INT);
    $st->execute();
    return array_map(fn($r) => ['referrer_host' => $r['referrer_host'] !== null ? (string)$r['referrer_host'] : null, 'hits' => (int)$r['hits']], $st->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Ministry breakdown for a course (Phase 2 fills the dimension; the query is
 * ready). Unresolved/anonymous rows report as null ministry.
 *
 * @return list<array{ministry: ?string, hits: int, visitors: int, visitors_approx: bool, visitors_known: bool}>
 */
function analyticsCourseMinistries(PDO $aDb, string $courseId, string $from, string $to, int $limit = 30, ?string $identifiableFrom = null): array
{
    $st = $aDb->prepare("SELECT ministry, COUNT(*) AS hits, COUNT(DISTINCT visitor_key) AS visitors, MIN(CASE WHEN EXISTS (SELECT 1 FROM analytics_identity_loss l WHERE l.hit_id = hits.id AND l.uncertain = 1) THEN 0 ELSE 1 END) AS visitors_known
        FROM hits WHERE course_id = ? AND date_local BETWEEN ? AND ?
        GROUP BY ministry ORDER BY visitors DESC, hits DESC LIMIT ?");
    $st->bindValue(1, $courseId);
    $st->bindValue(2, $from);
    $st->bindValue(3, $to);
    $st->bindValue(4, $limit, PDO::PARAM_INT);
    $st->execute();
    $rows = array_map(fn($r) => ['ministry' => $r['ministry'], 'hits' => (int)$r['hits'], 'visitors' => (int)$r['visitors'], 'visitors_approx' => false, 'visitors_known' => (bool)$r['visitors_known']], $st->fetchAll(PDO::FETCH_ASSOC));
    // Course × ministry has no rollup scope; beyond the horizon per-ministry uniques
    // for one course are simply the identifiable-window figure, flagged as such.
    if ($identifiableFrom !== null && $from < $identifiableFrom) {
        foreach ($rows as &$r) {
            $r['visitors_approx'] = true;
        }
        unset($r);
    }
    return $rows;
}

/**
 * Site-wide (or per-source) ministry breakdown, uniques exact-or-approximate.
 *
 * @return list<array{ministry: ?string, hits: int, visitors: int, visitors_approx: bool, visitors_known: bool}>
 */
function analyticsMinistries(PDO $aDb, string $from, string $to, ?string $source, ?string $identifiableFrom, int $limit = 60): array
{
    $sql = "SELECT ministry, COUNT(*) AS hits, COUNT(DISTINCT visitor_key) AS visitors, MIN(CASE WHEN EXISTS (SELECT 1 FROM analytics_identity_loss l WHERE l.hit_id = hits.id AND l.uncertain = 1) THEN 0 ELSE 1 END) AS visitors_known FROM hits WHERE date_local BETWEEN ? AND ?";
    $params = [$from, $to];
    if ($source !== null && $source !== '') {
        $sql .= " AND source = ?";
        $params[] = $source;
    }
    $sql .= " GROUP BY ministry ORDER BY visitors DESC, hits DESC LIMIT " . (int)$limit;
    $st = $aDb->prepare($sql);
    $st->execute($params);
    $rows = array_map(fn($r) => ['ministry' => $r['ministry'], 'hits' => (int)$r['hits'], 'visitors' => (int)$r['visitors'], 'visitors_approx' => false, 'visitors_known' => (bool)$r['visitors_known']], $st->fetchAll(PDO::FETCH_ASSOC));
    if ($source === null || $source === '') {
        return analyticsApplyApproxToRows($aDb, $rows, 'ministry', fn(array $r) => (string)($r['ministry'] ?? ''), $from, $to, $identifiableFrom);
    }
    if ($identifiableFrom !== null && $from < $identifiableFrom) {
        foreach ($rows as &$r) {
            $r['visitors_approx'] = true;
        }
        unset($r);
    }
    return $rows;
}

/**
 * Browser / OS / device breakdown (hits) for the overview.
 *
 * @return array{browser: list<array{label: string, hits: int}>, os: list<array{label: string, hits: int}>, device: list<array{label: string, hits: int}>}
 */
function analyticsClientBreakdown(PDO $aDb, string $from, string $to, ?string $source): array
{
    $out = [];
    foreach (['browser' => 'ua_browser', 'os' => 'ua_os', 'device' => 'ua_device'] as $k => $col) {
        $sql = "SELECT COALESCE($col, 'Unknown') AS label, COUNT(*) AS hits FROM hits WHERE date_local BETWEEN ? AND ?";
        $params = [$from, $to];
        if ($source !== null && $source !== '') {
            $sql .= " AND source = ?";
            $params[] = $source;
        }
        $sql .= " GROUP BY label ORDER BY hits DESC LIMIT 12";
        $st = $aDb->prepare($sql);
        $st->execute($params);
        $out[$k] = array_map(fn($r) => ['label' => (string)$r['label'], 'hits' => (int)$r['hits']], $st->fetchAll(PDO::FETCH_ASSOC));
    }
    return $out;
}

/**
 * Site-wide totals for a range, per source.
 *
 * @return array{total: array<string, int|bool>, by_source: array<string, array<string, int|bool>>}
 */
function analyticsOverviewTotals(PDO $aDb, string $from, string $to, ?string $identifiableFrom = null): array
{
    $st = $aDb->prepare("SELECT source,
            COUNT(*) AS hits,
            SUM(CASE WHEN hit_type = 'page' THEN 1 ELSE 0 END) AS page_hits,
            SUM(CASE WHEN hit_type = 'download' THEN 1 ELSE 0 END) AS download_hits,
            COUNT(DISTINCT visitor_key) AS visitors,
            SUM(CASE WHEN course_id IS NULL THEN 1 ELSE 0 END) AS unattributed,
            COUNT(DISTINCT course_id) AS courses
        FROM hits WHERE date_local BETWEEN ? AND ? GROUP BY source");
    $st->execute([$from, $to]);
    $bySource = [];
    $total = ['hits' => 0, 'page_hits' => 0, 'download_hits' => 0, 'visitors' => 0, 'unattributed' => 0, 'courses' => 0];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $v = analyticsVisitorsFor($aDb, 'source', (string)$r['source'], $from, $to, $identifiableFrom);
        $row = ['hits' => (int)$r['hits'], 'page_hits' => (int)$r['page_hits'], 'download_hits' => (int)$r['download_hits'],
            'visitors' => $v['visitors'], 'visitors_approx' => $v['approx'], 'visitors_known' => $v['known'],
            'unattributed' => (int)$r['unattributed'], 'courses' => (int)$r['courses']];
        $bySource[$r['source']] = $row;
        foreach (['hits', 'page_hits', 'download_hits', 'unattributed'] as $k) {
            $total[$k] += $row[$k];
        }
    }
    // Distinct visitors/courses across sources need their own pass.
    $st2 = $aDb->prepare("SELECT COUNT(DISTINCT course_id) AS courses FROM hits WHERE date_local BETWEEN ? AND ?");
    $st2->execute([$from, $to]);
    $r2 = $st2->fetch(PDO::FETCH_ASSOC) ?: [];
    $v = analyticsVisitorsFor($aDb, 'site', '', $from, $to, $identifiableFrom);
    $total['visitors'] = $v['visitors'];
    $total['visitors_approx'] = $v['approx'];
    $total['visitors_known'] = $v['known'];
    $total['courses'] = (int)($r2['courses'] ?? 0);
    return ['total' => $total, 'by_source' => $bySource];
}

/**
 * Site-wide dense daily series.
 *
 * @return array<string, array{hits: int, visitors: int|null}>
 */
function analyticsOverviewDaily(PDO $aDb, string $from, string $to, ?string $source = null, ?string $identifiableFrom = null): array
{
    $sql = "SELECT date_local, COUNT(*) AS hits, COUNT(DISTINCT visitor_key) AS visitors FROM hits WHERE date_local BETWEEN ? AND ?";
    $params = [$from, $to];
    if ($source !== null && $source !== '') {
        $sql .= " AND source = ?";
        $params[] = $source;
    }
    $sql .= " GROUP BY date_local";
    $st = $aDb->prepare($sql);
    $st->execute($params);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[$r['date_local']] = ['hits' => (int)$r['hits'], 'visitors' => (int)$r['visitors']];
    }
    if ($source !== null && $source !== '') {
        analyticsOverlayDayRollups($aDb, $rows, 'source', $source, $from, $to, $identifiableFrom);
    } else {
        analyticsOverlayDayRollups($aDb, $rows, 'site', '', $from, $to, $identifiableFrom);
    }
    return analyticsDenseDays($rows, $from, $to);
}

/**
 * Courses ranked by traffic in a range.
 *
 * @return list<array{course_id: string, hits: int, visitors: int, pages: int, visitors_approx: bool}>
 */
function analyticsTopCourses(PDO $aDb, string $from, string $to, int $limit = 25, ?string $identifiableFrom = null): array
{
    $st = $aDb->prepare("SELECT course_id, COUNT(*) AS hits, COUNT(DISTINCT visitor_key) AS visitors, COUNT(DISTINCT host || path) AS pages
        FROM hits WHERE course_id IS NOT NULL AND date_local BETWEEN ? AND ?
        GROUP BY course_id ORDER BY hits DESC LIMIT ?");
    $st->bindValue(1, $from);
    $st->bindValue(2, $to);
    $st->bindValue(3, $limit, PDO::PARAM_INT);
    $st->execute();
    $rows = array_map(fn($r) => ['course_id' => (string)$r['course_id'], 'hits' => (int)$r['hits'], 'visitors' => (int)$r['visitors'], 'pages' => (int)$r['pages'], 'visitors_approx' => false], $st->fetchAll(PDO::FETCH_ASSOC));
    return analyticsApplyApproxToRows($aDb, $rows, 'course', fn(array $r) => (string)$r['course_id'], $from, $to, $identifiableFrom);
}

/**
 * Pages browse: filter by source/host/path prefix/type/attribution, sorted.
 *
 * @param array{source?: string, host?: string, prefix?: string, type?: string, attributed?: string, course_id?: string} $filters
 * @return array{rows: list<array<string, mixed>>, total: int}
 */
function analyticsTopPages(PDO $aDb, string $from, string $to, array $filters, string $sort, string $dir, int $limit, int $offset, ?string $identifiableFrom = null): array
{
    $where = ["date_local BETWEEN ? AND ?"];
    $params = [$from, $to];
    if (!empty($filters['source'])) {
        $where[] = "source = ?";
        $params[] = $filters['source'];
    }
    if (!empty($filters['host'])) {
        $where[] = "host = ?";
        $params[] = strtolower($filters['host']);
    }
    if (!empty($filters['prefix'])) {
        $where[] = "path LIKE ? ESCAPE '\\'";
        $params[] = analyticsLikeEscape(strtolower($filters['prefix'])) . '%';
    }
    if (!empty($filters['type']) && in_array($filters['type'], ['page', 'download'], true)) {
        $where[] = "hit_type = ?";
        $params[] = $filters['type'];
    }
    if (($filters['attributed'] ?? '') === 'yes') {
        $where[] = "course_id IS NOT NULL";
    } elseif (($filters['attributed'] ?? '') === 'no') {
        $where[] = "course_id IS NULL";
    }
    if (!empty($filters['course_id'])) {
        $where[] = "course_id = ?";
        $params[] = $filters['course_id'];
    }
    $w = implode(' AND ', $where);
    $orderCol = match ($sort) {
        'path' => 'path',
        'visitors' => 'visitors',
        'last_hit' => 'last_hit',
        default => 'hits',
    };
    $orderDir = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';

    $countSt = $aDb->prepare("SELECT COUNT(*) FROM (SELECT 1 FROM hits WHERE $w GROUP BY host, path, hit_type)");
    $countSt->execute($params);
    $total = (int)$countSt->fetchColumn();

    // course_id must be an aggregate, not a bare column: beacon URLs drop query
    // strings by design, so several LMS courses can share one path. Selecting a
    // non-grouped course_id let SQLite return whichever row it happened to
    // visit, and the report linked to that course as though it were the answer.
    // Report the single course when there is exactly one, and NULL plus a count
    // when the path is genuinely shared.
    $st = $aDb->prepare("SELECT host, path, hit_type,
            CASE WHEN COUNT(DISTINCT course_id) = 1 THEN MIN(course_id) ELSE NULL END AS course_id,
            COUNT(DISTINCT course_id) AS course_count,
            COUNT(*) AS hits, COUNT(DISTINCT visitor_key) AS visitors, MAX(date_local) AS last_hit
        FROM hits WHERE $w GROUP BY host, path, hit_type ORDER BY $orderCol $orderDir, path LIMIT ? OFFSET ?");
    $i = 1;
    foreach ($params as $p) {
        $st->bindValue($i++, $p);
    }
    $st->bindValue($i++, $limit, PDO::PARAM_INT);
    $st->bindValue($i, $offset, PDO::PARAM_INT);
    $st->execute();
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['visitors_approx'] = false;
    }
    unset($r);
    $rows = analyticsApplyApproxToRows($aDb, $rows, 'page', fn(array $r) => $r['host'] . '|' . $r['path'], $from, $to, $identifiableFrom);
    return ['rows' => $rows, 'total' => $total];
}

/**
 * Unattributed traffic grouped by folder (path up to the last '/'), then
 * bucketed to $depth segments in PHP so a course folder with sub-folders
 * shows as one line. Sorted by hits.
 *
 * @return list<array{host: string, prefix: string, hits: int, visitors: int, pages: int, visitors_known: bool}>
 */
function analyticsUnattributedFolders(PDO $aDb, string $from, string $to, int $depth = 3, int $limit = 100, ?string $source = null): array
{
    $sql = "SELECT host, path, COUNT(*) AS hits, COUNT(DISTINCT visitor_key) AS visitors, MIN(CASE WHEN EXISTS (SELECT 1 FROM analytics_identity_loss l WHERE l.hit_id = hits.id AND l.uncertain = 1) THEN 0 ELSE 1 END) AS visitors_known
        FROM hits WHERE course_id IS NULL AND date_local BETWEEN ? AND ?";
    $params = [$from, $to];
    if ($source !== null && $source !== '') {
        $sql .= " AND source = ?";
        $params[] = $source;
    }
    $sql .= " GROUP BY host, path ORDER BY hits DESC LIMIT 5000";
    $st = $aDb->prepare($sql);
    $st->execute($params);
    $buckets = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $segments = array_values(array_filter(explode('/', (string)$r['path']), fn($s) => $s !== ''));
        // Folder = all but the last segment when the last looks like a file; else all.
        $last = $segments === [] ? '' : $segments[count($segments) - 1];
        if ($last !== '' && str_contains($last, '.') && !str_ends_with((string)$r['path'], '/')) {
            array_pop($segments);
        }
        $segments = array_slice($segments, 0, max(1, $depth));
        $prefix = '/' . implode('/', $segments) . ($segments === [] ? '' : '/');
        $k = $r['host'] . '|' . $prefix;
        if (!isset($buckets[$k])) {
            $buckets[$k] = ['host' => (string)$r['host'], 'prefix' => $prefix, 'hits' => 0, 'visitors' => 0, 'pages' => 0, 'visitors_known' => true];
        }
        $buckets[$k]['hits'] += (int)$r['hits'];
        $buckets[$k]['visitors'] = max($buckets[$k]['visitors'], (int)$r['visitors']);
        $buckets[$k]['visitors_known'] = $buckets[$k]['visitors_known'] && (bool)$r['visitors_known'];
        $buckets[$k]['pages']++;
    }
    usort($buckets, fn($a, $b) => $b['hits'] <=> $a['hits'] ?: strcmp($a['prefix'], $b['prefix']));
    return array_slice($buckets, 0, $limit);
}

/**
 * All rules with per-rule traffic in a range and overlap flags (a prefix that
 * sits inside another course's prefix on the same host).
 *
 * @return list<array<string, mixed>>
 */
function analyticsAllRulesWithTraffic(PDO $aDb, string $from, string $to): array
{
    $rules = $aDb->query("SELECT * FROM course_paths ORDER BY host, path_prefix")->fetchAll(PDO::FETCH_ASSOC);
    $cnt = $aDb->prepare("SELECT COUNT(*) FROM hits WHERE course_id = ? AND host = ? AND path LIKE ? ESCAPE '\\' AND date_local BETWEEN ? AND ?");
    $cntKey = $aDb->prepare("SELECT COUNT(*) FROM hits WHERE course_id = ? AND site_key = ? AND date_local BETWEEN ? AND ?");
    foreach ($rules as &$r) {
        if ($r['host'] === '*') {
            $cntKey->execute([$r['course_id'], $r['path_prefix'], $from, $to]);
            $r['hits'] = (int)$cntKey->fetchColumn();
        } else {
            $pathPattern = $r['match_type'] === 'exact'
                ? analyticsLikeEscape(analyticsNormalizePath((string)$r['path_prefix']))
                : analyticsLikeEscape((string)$r['path_prefix']) . '%';
            $cnt->execute([$r['course_id'], $r['host'], $pathPattern, $from, $to]);
            $r['hits'] = (int)$cnt->fetchColumn();
        }
        $r['overlaps'] = [];
        $r['collides'] = [];
    }
    unset($r);
    foreach ($rules as $i => $a) {
        foreach ($rules as $j => $b) {
            if ($i === $j || $a['host'] !== $b['host'] || $a['host'] === '*' || $a['course_id'] === $b['course_id']) {
                continue;
            }
            // Equal prefixes are a different situation from nested ones and
            // need a different explanation: "longest prefix wins" is no answer
            // when the prefixes are the same length. One course takes all the
            // traffic and the other reports zero.
            $aPath = $a['match_type'] === 'exact' ? analyticsNormalizePath($a['path_prefix']) : $a['path_prefix'];
            $bPath = $b['match_type'] === 'exact' ? analyticsNormalizePath($b['path_prefix']) : $b['path_prefix'];
            if ($aPath === $bPath && $a['match_type'] === $b['match_type']) {
                $rules[$i]['collides'][] = $b['course_id'];
            } elseif ($b['match_type'] === 'prefix' && str_starts_with($aPath, $bPath)) {
                $rules[$i]['overlaps'][] = $b['course_id'];
            }
        }
    }
    return $rules;
}
