<?php

/**
 * Front-end analytics → content inventory feed (#424, Phase 4).
 *
 * The content inventory judges staleness from NTFS timestamps, and on Windows
 * Server the last-access time is usually not maintained at all — so "not
 * accessed since 2020" mostly means "copied onto Kepler before 2020". The
 * analytics hits are the real answer for both trees. Nightly, this maps every
 * (host, path) with traffic in the last 12 months onto a `files` row and
 * writes an aggregate (`file_hits`) beside it in the content-inventory
 * database, so the file browser, folder pages, and the deletion-queue review
 * can show real usage without joining across databases at page time.
 *
 * Mapping: host → content source (via CONTENT_INVENTORY_SOURCES base_url),
 * strip the base path, prepend the scan root, match against files.full_path
 * through the inventory's normalized-path index. Folder hits resolve to the
 * folder's default document. Only the scanned trees can be mapped — published
 * course sites and beacon hits live outside them and stay in analytics only.
 */

require_once __DIR__ . '/analytics_service.php';

/**
 * Create the aggregate table in the content-inventory database.
 */
function analyticsContentFeedEnsureSchema(PDO $cDb): void
{
    $cDb->exec("CREATE TABLE IF NOT EXISTS file_hits (
        file_id INTEGER PRIMARY KEY,
        hits_30d INTEGER NOT NULL DEFAULT 0,
        hits_365d INTEGER NOT NULL DEFAULT 0,
        visitors_30d INTEGER NOT NULL DEFAULT 0,
        last_hit_at TEXT,
        updated_at TEXT NOT NULL
    )");
    $cDb->exec("CREATE INDEX IF NOT EXISTS idx_file_hits_365 ON file_hits(hits_365d)");
    $cDb->exec("CREATE INDEX IF NOT EXISTS idx_file_hits_last ON file_hits(last_hit_at)");
    // Provenance for the numbers above. A reviewer about to purge a file needs
    // to know not just when the feed was built but whether the run that built
    // it saw complete data — a missing file_hits row reads as "no traffic",
    // which is the answer that authorises deletion.
    $cDb->exec("CREATE TABLE IF NOT EXISTS file_hits_status (
        id INTEGER PRIMARY KEY CHECK(id = 1),
        generated_at TEXT,
        complete INTEGER NOT NULL DEFAULT 0,
        checked_at TEXT,
        note TEXT
    )");
}

/**
 * host → [source key, base path, scan root] from CONTENT_INVENTORY_SOURCES.
 * Sources without a scan_root (dev defaults) are skipped.
 *
 * @param array<string, mixed>|null $sources Override (tests); defaults to the config registry
 * @return array<string, array{source: string, base: string, scan_root: string}>
 */
function analyticsContentSourceMap(?array $sources = null): array
{
    $sources ??= analyticsConfigArray('CONTENT_INVENTORY_SOURCES');
    $out = [];
    foreach ($sources as $key => $src) {
        if (!is_array($src) || empty($src['base_url']) || empty($src['scan_root'])) {
            continue;
        }
        $u = @parse_url((string)$src['base_url']);
        if (!is_array($u) || empty($u['host'])) {
            continue;
        }
        $host = strtolower($u['host']);
        $base = strtolower(rtrim((string)($u['path'] ?? '/'), '/') . '/');
        $root = rtrim(strtolower(str_replace('\\', '/', (string)$src['scan_root'])), '/');
        // Longest base wins if two sources share a host.
        if (!isset($out[$host]) || strlen($base) > strlen($out[$host]['base'])) {
            $out[$host] = ['source' => (string)$key, 'base' => $base, 'scan_root' => $root];
        }
    }
    return $out;
}

/**
 * Candidate normalized full paths (lowercase, forward slashes) a hit could
 * correspond to, or [] when the host is not a scanned tree.
 *
 * @param array<string, array{source: string, base: string, scan_root: string}> $map
 * @return array{source: string, candidates: list<string>}|null
 */
function analyticsHitToFileCandidates(string $host, string $path, array $map): ?array
{
    $host = strtolower($host);
    if (!isset($map[$host])) {
        return null;
    }
    $m = $map[$host];
    $path = strtolower($path);
    if (!str_starts_with($path, $m['base'])) {
        return null;
    }
    $rel = substr($path, strlen($m['base']));
    $rel = ltrim($rel, '/');
    $prefix = $m['scan_root'] . '/';
    if ($rel === '' || str_ends_with($rel, '/')) {
        $dir = $prefix . $rel;
        $candidates = [];
        foreach (['index.html', 'index.htm', 'default.htm', 'default.html', 'default.aspx', 'index.php', 'index.aspx', 'default.asp', 'index.asp'] as $doc) {
            $candidates[] = $dir . $doc;
        }
        return ['source' => $m['source'], 'candidates' => $candidates];
    }
    return ['source' => $m['source'], 'candidates' => [$prefix . $rel]];
}

/**
 * Extensions the ingester counts (pages + downloads). Files outside this set
 * never get hits by design, so "no hits" is only meaningful for these.
 *
 * @return list<string>
 */
function analyticsCountableExtensions(): array
{
    $o = analyticsDefaultOptions();
    return array_values(array_filter(array_merge($o['page_extensions'], $o['download_extensions']), fn($e) => $e !== ''));
}

function analyticsIsCountableExtension(?string $ext): bool
{
    static $set = null;
    if ($set === null) {
        $set = array_fill_keys(analyticsCountableExtensions(), true);
    }
    return $ext !== null && isset($set[strtolower(ltrim($ext, '.'))]);
}

/**
 * SQL fragment selecting countable files (for "no hits" filters). The
 * extension list is an internal constant of [a-z0-9]+ tokens, inlined as
 * literals so callers can combine it with either named or positional params.
 */
function analyticsCountableExtensionSql(string $column = 'f.extension'): string
{
    $quoted = [];
    foreach (analyticsCountableExtensions() as $e) {
        if (preg_match('/^[a-z0-9]+$/', $e)) {
            $quoted[] = "'" . $e . "'";
        }
    }
    return "lower(ltrim($column, '.')) IN (" . implode(',', $quoted) . ")";
}

/**
 * Rebuild `file_hits` from the last 365 days of hits.
 *
 * $opts: sources (override for the config registry), require_completed_scan
 * (default true — a source is only mapped once the scanner has finished at
 * least one pass, otherwise every hit would look unmapped), lookback_days (365),
 * recent_days (30).
 *
 * @param array<string, mixed> $opts
 * @return array{paths: int, mapped: int, unmapped: int, files: int, sources: array<string, string>, elapsed: float, status: string, reason?: string}
 */
function analyticsRebuildFileHits(PDO $aDb, PDO $cDb, ?string $today = null, array $opts = []): array
{
    $t0 = microtime(true);
    $today ??= date('Y-m-d');
    $lookback = max(30, (int)($opts['lookback_days'] ?? 365));
    $recent = max(1, (int)($opts['recent_days'] ?? 30));
    $since = date('Y-m-d', strtotime($today . ' -' . ($lookback - 1) . ' days'));
    $recentSince = date('Y-m-d', strtotime($today . ' -' . ($recent - 1) . ' days'));
    $map = analyticsContentSourceMap($opts['sources'] ?? null);
    analyticsContentFeedEnsureSchema($cDb);

    $result = ['paths' => 0, 'mapped' => 0, 'unmapped' => 0, 'files' => 0, 'sources' => [], 'elapsed' => 0.0];

    // Central gate also applies to direct CLI rebuilds. Missing rows are never
    // published as evidence of non-use when source observations are incomplete.
    $logs = $opts['log_sources'] ?? analyticsLogSources();
    $behind = analyticsSourcesBehind($aDb, $logs, $opts['now'] ?? null);
    $loggedHosts = [];
    foreach ($logs as $source) {
        if (!empty($source['log_dir'])) {
            $loggedHosts[] = strtolower((string)$source['host']);
        }
    }
    $uncovered = array_diff(array_keys($map), $loggedHosts);
    if ($behind !== [] || $uncovered !== [] || $map === []) {
        $reason = 'Log coverage is not current: ' . implode(', ', array_merge($behind, $uncovered));
        analyticsContentFeedRecordStatus($cDb, false, null, $reason);
        return $result + ['status' => 'skipped', 'reason' => $reason];
    }

    // Which sources are safe to map (scanner has completed at least once)?
    $usable = [];
    foreach ($map as $host => $m) {
        $ok = true;
        if ($opts['require_completed_scan'] ?? true) {
            $st = $cDb->prepare("SELECT 1 FROM scan_runs WHERE source = ? AND status = 'completed' LIMIT 1");
            $st->execute([$m['source']]);
            $ok = (bool)$st->fetchColumn();
        }
        $result['sources'][$m['source']] = $ok ? 'mapped' : 'skipped: no completed scan';
        if ($ok) {
            $usable[$host] = $m;
        }
    }

    if (count($usable) !== count($map)) {
        $reason = 'A content source has no completed inventory scan.';
        analyticsContentFeedRecordStatus($cDb, false, null, $reason);
        return $result + ['status' => 'skipped', 'reason' => $reason];
    }

    // via = 'log' only. This feed decides whether a file looks abandoned enough
    // to delete, so it must be built from the web server's own access logs —
    // the one source a forged request cannot write to. Beacon rows are
    // self-asserted and would let anyone suppress a deletion warning.
    $agg = $aDb->prepare("SELECT host, path,
            COUNT(*) AS hits_365d,
            SUM(CASE WHEN date_local >= :recent THEN 1 ELSE 0 END) AS hits_30d,
            COUNT(DISTINCT CASE WHEN date_local >= :recent THEN visitor_key END) AS visitors_30d,
            MAX(ts_utc) AS last_hit
        FROM hits WHERE via = 'log' AND date_local >= :since GROUP BY host, path");
    $agg->execute([':recent' => $recentSince, ':since' => $since]);

    $lookup = $cDb->prepare("SELECT id FROM files WHERE source = ? AND lower(replace(full_path, '\\', '/')) = ? LIMIT 1");
    $perFile = [];
    while ($row = $agg->fetch(PDO::FETCH_ASSOC)) {
        $result['paths']++;
        $c = analyticsHitToFileCandidates((string)$row['host'], (string)$row['path'], $usable);
        $fileId = null;
        if ($c !== null) {
            foreach ($c['candidates'] as $cand) {
                $lookup->execute([$c['source'], $cand]);
                $id = $lookup->fetchColumn();
                if ($id !== false) {
                    $fileId = (int)$id;
                    break;
                }
            }
        }
        if ($fileId === null) {
            $result['unmapped']++;
            continue;
        }
        $result['mapped']++;
        if (!isset($perFile[$fileId])) {
            $perFile[$fileId] = ['hits_30d' => 0, 'hits_365d' => 0, 'visitors_30d' => 0, 'last_hit' => null];
        }
        $perFile[$fileId]['hits_30d'] += (int)$row['hits_30d'];
        $perFile[$fileId]['hits_365d'] += (int)$row['hits_365d'];
        // Visitors are not additive across paths of one file; keep the max as a floor.
        $perFile[$fileId]['visitors_30d'] = max($perFile[$fileId]['visitors_30d'], (int)$row['visitors_30d']);
        if ($perFile[$fileId]['last_hit'] === null || (string)$row['last_hit'] > $perFile[$fileId]['last_hit']) {
            $perFile[$fileId]['last_hit'] = (string)$row['last_hit'];
        }
    }

    $now = gmdate('Y-m-d H:i:s');
    $cDb->beginTransaction();
    try {
        $cDb->exec("DELETE FROM file_hits");
        $ins = $cDb->prepare("INSERT INTO file_hits (file_id, hits_30d, hits_365d, visitors_30d, last_hit_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($perFile as $fileId => $v) {
            $ins->execute([$fileId, $v['hits_30d'], $v['hits_365d'], $v['visitors_30d'], $v['last_hit'], $now]);
        }
        analyticsContentFeedRecordStatus($cDb, true, $now, '');
        $cDb->commit();
    } catch (Throwable $e) {
        $cDb->rollBack();
        throw $e;
    }
    $result['files'] = count($perFile);
    $result['status'] = 'rebuilt';
    $result['elapsed'] = round(microtime(true) - $t0, 3);
    return $result;
}

/**
 * file_id => aggregate for a set of ids (page-sized).
 *
 * @param list<int> $ids
 * @return array<int, array{hits_30d: int, hits_365d: int, visitors_30d: int, last_hit_at: ?string}>
 */
function analyticsFileHitsFor(PDO $cDb, array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if ($ids === []) {
        return [];
    }
    if (!analyticsContentFeedTableExists($cDb)) {
        return [];
    }
    $out = [];
    foreach (array_chunk($ids, 400) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $cDb->prepare("SELECT file_id, hits_30d, hits_365d, visitors_30d, last_hit_at FROM file_hits WHERE file_id IN ($ph)");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['file_id']] = ['hits_30d' => (int)$r['hits_30d'], 'hits_365d' => (int)$r['hits_365d'], 'visitors_30d' => (int)$r['visitors_30d'], 'last_hit_at' => $r['last_hit_at']];
        }
    }
    return $out;
}

function analyticsContentFeedTableExists(PDO $cDb): bool
{
    return (bool)$cDb->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'file_hits'")->fetchColumn();
}

/**
 * When the feed last ran (max updated_at), or null.
 */
/**
 * Record whether the stored feed reflects complete data.
 *
 * $complete = false leaves file_hits and generated_at alone: the point is to
 * keep the last good snapshot while making clear it is no longer current.
 */
function analyticsContentFeedRecordStatus(PDO $cDb, bool $complete, ?string $generatedAt, string $note): void
{
    analyticsContentFeedEnsureSchema($cDb);
    $now = gmdate('Y-m-d H:i:s');
    if ($complete) {
        $st = $cDb->prepare("INSERT INTO file_hits_status (id, generated_at, complete, checked_at, note) VALUES (1, ?, 1, ?, ?)
            ON CONFLICT(id) DO UPDATE SET generated_at = excluded.generated_at, complete = 1, checked_at = excluded.checked_at, note = excluded.note");
        $st->execute([$generatedAt, $now, $note]);
        return;
    }
    $st = $cDb->prepare("INSERT INTO file_hits_status (id, generated_at, complete, checked_at, note) VALUES (1, NULL, 0, ?, ?)
        ON CONFLICT(id) DO UPDATE SET complete = 0, checked_at = excluded.checked_at, note = excluded.note");
    $st->execute([$now, $note]);
}

/**
 * @return array{generated_at: ?string, complete: bool, checked_at: ?string, note: string}
 */
function analyticsContentFeedStatus(PDO $cDb): array
{
    $blank = ['generated_at' => null, 'complete' => false, 'checked_at' => null, 'note' => ''];
    if (!analyticsContentFeedTableExists($cDb)) {
        return $blank;
    }
    $tbl = $cDb->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'file_hits_status'")->fetchColumn();
    if ($tbl === false) {
        // Feed written before provenance was tracked: fall back to the row
        // timestamps rather than claiming to know nothing.
        $at = analyticsContentFeedUpdatedAt($cDb);
        return ['generated_at' => $at, 'complete' => $at !== null, 'checked_at' => $at, 'note' => ''];
    }
    $r = $cDb->query("SELECT generated_at, complete, checked_at, note FROM file_hits_status WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        $at = analyticsContentFeedUpdatedAt($cDb);
        return ['generated_at' => $at, 'complete' => $at !== null, 'checked_at' => $at, 'note' => ''];
    }
    return [
        'generated_at' => $r['generated_at'] !== null ? (string)$r['generated_at'] : null,
        'complete' => (int)$r['complete'] === 1,
        'checked_at' => $r['checked_at'] !== null ? (string)$r['checked_at'] : null,
        'note' => (string)($r['note'] ?? ''),
    ];
}

function analyticsContentFeedUpdatedAt(PDO $cDb): ?string
{
    if (!analyticsContentFeedTableExists($cDb)) {
        return null;
    }
    $v = $cDb->query("SELECT MAX(updated_at) FROM file_hits")->fetchColumn();
    return $v ? (string)$v : null;
}

/**
 * Traffic totals for a subtree given the folder page's own WHERE fragment
 * (bound by the caller's binder), plus the "countable files with no hits" count.
 *
 * @param callable(PDOStatement): void $bind
 * @return array{hits_365d: int, hits_30d: int, files_with_hits: int, last_hit_at: ?string, countable_files: int, countable_no_hits: int}
 */
function analyticsFileHitsSubtreeTotals(PDO $cDb, string $subtreeSql, callable $bind): array
{
    $zero = ['hits_365d' => 0, 'hits_30d' => 0, 'files_with_hits' => 0, 'last_hit_at' => null, 'countable_files' => 0, 'countable_no_hits' => 0];
    if (!analyticsContentFeedTableExists($cDb)) {
        return $zero;
    }
    $st = $cDb->prepare("SELECT COALESCE(SUM(fh.hits_365d), 0) AS h365, COALESCE(SUM(fh.hits_30d), 0) AS h30, COUNT(fh.file_id) AS n, MAX(fh.last_hit_at) AS last
        FROM files f JOIN file_hits fh ON fh.file_id = f.id WHERE $subtreeSql");
    $bind($st);
    $st->execute();
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $extSql = analyticsCountableExtensionSql('f.extension');
    $st2 = $cDb->prepare("SELECT COUNT(*) AS c, SUM(CASE WHEN fh.file_id IS NULL OR fh.hits_365d = 0 THEN 1 ELSE 0 END) AS z
        FROM files f LEFT JOIN file_hits fh ON fh.file_id = f.id WHERE $subtreeSql AND $extSql");
    $bind($st2);
    $st2->execute();
    $r2 = $st2->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'hits_365d' => (int)($r['h365'] ?? 0),
        'hits_30d' => (int)($r['h30'] ?? 0),
        'files_with_hits' => (int)($r['n'] ?? 0),
        'last_hit_at' => $r['last'] ?? null,
        'countable_files' => (int)($r2['c'] ?? 0),
        'countable_no_hits' => (int)($r2['z'] ?? 0),
    ];
}

/**
 * Inventory-wide (or per-source) "countable files with no hits in 12 months".
 *
 * @return array{countable_files: int, no_hit_files: int, no_hit_bytes: int, updated_at: ?string}
 */
function analyticsFileHitsSummary(PDO $cDb, ?string $source = null): array
{
    $zero = ['countable_files' => 0, 'no_hit_files' => 0, 'no_hit_bytes' => 0, 'updated_at' => null];
    if (!analyticsContentFeedTableExists($cDb)) {
        return $zero;
    }
    $extSql = analyticsCountableExtensionSql('f.extension');
    $sql = "SELECT COUNT(*) AS c,
            SUM(CASE WHEN fh.file_id IS NULL OR fh.hits_365d = 0 THEN 1 ELSE 0 END) AS z,
            SUM(CASE WHEN fh.file_id IS NULL OR fh.hits_365d = 0 THEN f.size_bytes ELSE 0 END) AS zb
        FROM files f LEFT JOIN file_hits fh ON fh.file_id = f.id WHERE $extSql";
    $params = [];
    if ($source !== null && $source !== '') {
        $sql .= " AND f.source = ?";
        $params[] = $source;
    }
    $st = $cDb->prepare($sql);
    $st->execute($params);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'countable_files' => (int)($r['c'] ?? 0),
        'no_hit_files' => (int)($r['z'] ?? 0),
        'no_hit_bytes' => (int)($r['zb'] ?? 0),
        'updated_at' => analyticsContentFeedUpdatedAt($cDb),
    ];
}
