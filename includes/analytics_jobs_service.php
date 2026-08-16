<?php

/**
 * Front-end analytics background jobs (#424, Phase 2).
 *
 *   - Visitor resolver: turns each pending IDIR into demographic dimensions
 *     (ministry = the record's `Organization`, plus division/branch), back-fills
 *     the visitor's hits, and DELETES the IDIR. A genuine miss also drops the
 *     IDIR (and stops retrying); a transport error keeps it for retry until the
 *     TTL, after which it is discarded unresolved.
 *   - Maintenance: freezes period rollups (unique visitors per month/day per
 *     site/source/course/page/ministry) while hits are still identifiable, then
 *     de-identifies hits older than the horizon (visitor_key → NULL) — but only
 *     in months whose rollup exists, and never recomputes a rollup once any of
 *     its hits could have been de-identified — and prunes beyond retention.
 *
 * Both take injectable inputs (lookup callable, "now"/"today") so the whole
 * lifecycle is unit-testable without the API or the clock.
 */

require_once __DIR__ . '/analytics_service.php';
require_once __DIR__ . '/analytics_content_feed_service.php';

// ---------------------------------------------------------------------------
// Job history
// ---------------------------------------------------------------------------

/**
 * @param array<string, mixed> $summary
 */
function analyticsRecordJobRun(PDO $aDb, string $job, array $summary, ?string $ranAt = null): void
{
    $st = $aDb->prepare("INSERT INTO job_runs (job, ran_at, summary_json) VALUES (?, ?, ?)");
    $st->execute([$job, $ranAt ?? gmdate('Y-m-d H:i:s'), json_encode($summary)]);
}

/**
 * @return array{ran_at: string, summary: array<string, mixed>}|null
 */
function analyticsLastJobRun(PDO $aDb, string $job): ?array
{
    $st = $aDb->prepare("SELECT ran_at, summary_json FROM job_runs WHERE job = ? ORDER BY id DESC LIMIT 1");
    $st->execute([$job]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        return null;
    }
    $summary = json_decode((string)$r['summary_json'], true);
    return ['ran_at' => (string)$r['ran_at'], 'summary' => is_array($summary) ? $summary : []];
}

/**
 * @return list<array{ran_at: string, summary: array<string, mixed>}>
 */
function analyticsRecentJobRuns(PDO $aDb, string $job, int $limit = 10): array
{
    $st = $aDb->prepare("SELECT ran_at, summary_json FROM job_runs WHERE job = ? ORDER BY id DESC LIMIT ?");
    $st->bindValue(1, $job);
    $st->bindValue(2, $limit, PDO::PARAM_INT);
    $st->execute();
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $summary = json_decode((string)$r['summary_json'], true);
        $out[] = ['ran_at' => (string)$r['ran_at'], 'summary' => is_array($summary) ? $summary : []];
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Visitor resolver
// ---------------------------------------------------------------------------

/**
 * Case-insensitive field read from a demographic record (the API's column
 * names vary in case: `Organization`, `EMPL_STATUS`, `level2_division`).
 *
 * @param array<string, mixed> $record
 */
function analyticsRecordField(array $record, string $name): ?string
{
    $want = strtolower($name);
    foreach ($record as $k => $v) {
        if (strtolower((string)$k) === $want) {
            if ($v === null) {
                return null;
            }
            $s = trim((string)$v);
            return $s === '' ? null : $s;
        }
    }
    return null;
}

/**
 * Map a demographic record to the dimensions we keep.
 *
 * @param array<string, mixed> $record
 * @return array{ministry: ?string, division: ?string, branch: ?string, classification: ?string, empl_status: ?string}
 */
function analyticsDimensionsFromRecord(array $record): array
{
    return [
        'ministry' => analyticsRecordField($record, 'Organization'),
        'division' => analyticsRecordField($record, 'level2_division'),
        'branch' => analyticsRecordField($record, 'level3_branch'),
        'classification' => analyticsRecordField($record, 'jobcode_desc'),
        'empl_status' => analyticsRecordField($record, 'EMPL_STATUS'),
    ];
}

/**
 * Resolve pending visitors through $lookup(idir) →
 * ['status' => 'ok'|'not_found'|'error'|'unconfigured', 'record' => ?array, 'error' => ?string].
 *
 * $opts: max (500), max_seconds (45), delay_ms (500) between calls, ttl_days (7),
 * now ('Y-m-d H:i:s' UTC), sleeper (callable(int microseconds) for tests).
 *
 * @param callable(string): array{status: string, record?: array<string, mixed>|null, error?: string|null} $lookup
 * @param array<string, mixed> $opts
 * @return array{processed: int, resolved: int, not_found: int, errors: int, expired: int, remaining: int, budget_exhausted: bool, stopped: ?string, elapsed: float}
 */
function analyticsResolvePendingVisitors(PDO $aDb, callable $lookup, array $opts = []): array
{
    $t0 = microtime(true);
    $max = max(1, (int)($opts['max'] ?? 500));
    $maxSeconds = (float)($opts['max_seconds'] ?? 45);
    $delayUs = max(0, (int)($opts['delay_ms'] ?? 500)) * 1000;
    $ttlDays = max(1, (int)($opts['ttl_days'] ?? 7));
    $now = (string)($opts['now'] ?? gmdate('Y-m-d H:i:s'));
    $sleeper = $opts['sleeper'] ?? (static function (int $us): void {
        if ($us > 0) {
            usleep($us);
        }
    });
    $expireBefore = gmdate('Y-m-d H:i:s', (int)strtotime($now . ' UTC') - $ttlDays * 86400);

    $stats = ['processed' => 0, 'resolved' => 0, 'not_found' => 0, 'errors' => 0, 'expired' => 0, 'remaining' => 0, 'budget_exhausted' => false, 'stopped' => null, 'elapsed' => 0.0];

    // 1. TTL: anything pending longer than the TTL is discarded without a call.
    //    (Rows from before idir_pending_since existed have NULL: stamp them now
    //    so their clock starts today rather than expiring them unseen.)
    $aDb->prepare("UPDATE visitors SET idir_pending_since = ? WHERE idir_pending IS NOT NULL AND idir_pending_since IS NULL")->execute([$now]);
    $exp = $aDb->prepare("UPDATE visitors SET idir_pending = NULL, idir_pending_since = NULL,
            last_error = 'expired: unresolved after ' || ? || ' days'
        WHERE idir_pending IS NOT NULL AND idir_pending_since < ?");
    $exp->execute([$ttlDays, $expireBefore]);
    $stats['expired'] = $exp->rowCount();

    // 2. Oldest / least-attempted first.
    $sel = $aDb->prepare("SELECT visitor_key, idir_pending FROM visitors WHERE idir_pending IS NOT NULL
        ORDER BY resolve_attempts ASC, idir_pending_since ASC LIMIT ?");
    $sel->bindValue(1, $max, PDO::PARAM_INT);
    $sel->execute();
    $pending = $sel->fetchAll(PDO::FETCH_ASSOC);

    $updOk = $aDb->prepare("UPDATE visitors SET ministry = :ministry, division = :division, branch = :branch,
            classification = :classification, empl_status = :empl_status, resolved_at = :now,
            resolve_attempts = resolve_attempts + 1, last_error = NULL, idir_pending = NULL, idir_pending_since = NULL
        WHERE visitor_key = :key");
    $updMiss = $aDb->prepare("UPDATE visitors SET resolved_at = :now, resolve_attempts = resolve_attempts + 1,
            last_error = 'not_found', idir_pending = NULL, idir_pending_since = NULL
        WHERE visitor_key = :key");
    $updErr = $aDb->prepare("UPDATE visitors SET resolve_attempts = resolve_attempts + 1, last_error = :err WHERE visitor_key = :key");
    $backfill = $aDb->prepare("UPDATE hits SET ministry = :ministry, division = :division, branch = :branch
        WHERE visitor_key = :key AND ministry IS NULL");

    $i = 0;
    foreach ($pending as $row) {
        // A zero budget still makes progress on one visitor per run.
        if ($i > 0 && (microtime(true) - $t0) >= $maxSeconds) {
            $stats['budget_exhausted'] = true;
            break;
        }
        if ($i > 0 && $delayUs > 0) {
            $sleeper($delayUs);
        }
        $i++;
        $stats['processed']++;
        $key = (string)$row['visitor_key'];
        $idir = (string)$row['idir_pending'];

        try {
            $res = $lookup($idir);
        } catch (Throwable $e) {
            $res = ['status' => 'error', 'record' => null, 'error' => $e->getMessage()];
        }
        $status = (string)$res['status'];

        if ($status === 'unconfigured') {
            // Nothing can resolve until the API is configured; leave rows untouched.
            $stats['stopped'] = (string)($res['error'] ?? 'Demographic API not configured');
            break;
        }
        if ($status === 'ok' && is_array($res['record'] ?? null)) {
            $dims = analyticsDimensionsFromRecord($res['record']);
            $aDb->beginTransaction();
            try {
                $updOk->execute([':ministry' => $dims['ministry'], ':division' => $dims['division'], ':branch' => $dims['branch'],
                    ':classification' => $dims['classification'], ':empl_status' => $dims['empl_status'], ':now' => $now, ':key' => $key]);
                if ($dims['ministry'] !== null || $dims['division'] !== null || $dims['branch'] !== null) {
                    $backfill->execute([':ministry' => $dims['ministry'], ':division' => $dims['division'], ':branch' => $dims['branch'], ':key' => $key]);
                }
                $aDb->commit();
            } catch (Throwable $e) {
                $aDb->rollBack();
                throw $e;
            }
            $stats['resolved']++;
        } elseif ($status === 'not_found') {
            $updMiss->execute([':now' => $now, ':key' => $key]);
            $stats['not_found']++;
        } else {
            $err = mb_substr((string)($res['error'] ?? 'lookup failed'), 0, 200);
            $updErr->execute([':err' => $err, ':key' => $key]);
            $stats['errors']++;
        }
    }

    $stats['remaining'] = (int)$aDb->query("SELECT COUNT(*) FROM visitors WHERE idir_pending IS NOT NULL")->fetchColumn();
    $stats['elapsed'] = round(microtime(true) - $t0, 3);
    return $stats;
}

/**
 * Counts for the settings/overview pages.
 *
 * @return array{pending: int, oldest_pending: ?string, resolved: int, not_found: int, unresolved: int, total: int}
 */
function analyticsResolverStatus(PDO $aDb): array
{
    $r = $aDb->query("SELECT
            SUM(CASE WHEN idir_pending IS NOT NULL THEN 1 ELSE 0 END) AS pending,
            MIN(CASE WHEN idir_pending IS NOT NULL THEN COALESCE(idir_pending_since, first_seen) END) AS oldest_pending,
            SUM(CASE WHEN resolved_at IS NOT NULL AND ministry IS NOT NULL THEN 1 ELSE 0 END) AS resolved,
            SUM(CASE WHEN resolved_at IS NOT NULL AND ministry IS NULL THEN 1 ELSE 0 END) AS not_found,
            SUM(CASE WHEN resolved_at IS NULL AND idir_pending IS NULL THEN 1 ELSE 0 END) AS unresolved,
            COUNT(*) AS total
        FROM visitors")->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'pending' => (int)($r['pending'] ?? 0),
        'oldest_pending' => $r['oldest_pending'] ?? null,
        'resolved' => (int)($r['resolved'] ?? 0),
        'not_found' => (int)($r['not_found'] ?? 0),
        'unresolved' => (int)($r['unresolved'] ?? 0),
        'total' => (int)($r['total'] ?? 0),
    ];
}

// ---------------------------------------------------------------------------
// Maintenance: rollups, de-identification, retention
// ---------------------------------------------------------------------------

/**
 * Nightly maintenance. $opts: horizon_days (35), retention_days (400),
 * runs_keep_days (90), require_ingest_caught_up (true), content_db (PDO —
 * when given, the content-inventory `file_hits` feed is rebuilt too).
 *
 * @param array<string, mixed> $opts
 * @return array{skipped: bool, skip_reason: ?string, months_rolled: int, days_rolled: int, deidentified: int, pruned_hits: int, pruned_visitors: int, identifiable_from: string, elapsed: float, content_feed?: array<string, mixed>}
 */
function analyticsMaintenanceRun(PDO $aDb, array $opts = [], ?string $today = null): array
{
    $t0 = microtime(true);
    $todayGiven = $today !== null;
    $today ??= date('Y-m-d');
    $horizon = max(1, (int)($opts['horizon_days'] ?? 35));
    $retention = max($horizon, (int)($opts['retention_days'] ?? 400));
    $keepRuns = max(7, (int)($opts['runs_keep_days'] ?? 90));
    $identifiableFrom = date('Y-m-d', strtotime($today . ' -' . $horizon . ' days'));
    $retentionDate = date('Y-m-d', strtotime($today . ' -' . $retention . ' days'));
    $result = ['skipped' => false, 'skip_reason' => null, 'months_rolled' => 0, 'days_rolled' => 0, 'deidentified' => 0,
        'pruned_hits' => 0, 'pruned_visitors' => 0, 'identifiable_from' => $identifiableFrom, 'elapsed' => 0.0];

    // Rollups must be computed from complete data: if any source's latest ingest
    // run stopped on budget, older months may still be filling — wait.
    if ($opts['require_ingest_caught_up'] ?? true) {
        $behind = $aDb->query("SELECT source FROM ingest_runs r WHERE id = (SELECT MAX(id) FROM ingest_runs WHERE source = r.source) AND budget_exhausted = 1")->fetchAll(PDO::FETCH_COLUMN);
        if ($behind !== []) {
            $result['skipped'] = true;
            $result['skip_reason'] = 'ingest still catching up on: ' . implode(', ', $behind);
        }
    }

    // Retention first, so nothing beyond it gets frozen into a rollup.
    $st = $aDb->prepare("DELETE FROM hits WHERE date_local < ?");
    $st->execute([$retentionDate]);
    $result['pruned_hits'] = $st->rowCount();

    if (!$result['skipped']) {
        $r = analyticsRefreshRollups($aDb, $identifiableFrom, $today);
        $result['months_rolled'] = $r['months'];
        $result['days_rolled'] = $r['days'];

        // De-identify only where a month rollup guarantees the uniques were captured.
        $st = $aDb->prepare("UPDATE hits SET visitor_key = NULL
            WHERE date_local < ? AND visitor_key IS NOT NULL
              AND substr(date_local, 1, 7) IN (SELECT period_key FROM rollups WHERE period_type = 'month' AND scope_type = 'site')");
        $st->execute([$identifiableFrom]);
        $result['deidentified'] = $st->rowCount();
    }

    // Housekeeping (safe regardless).
    $st = $aDb->prepare("DELETE FROM visitors WHERE idir_pending IS NULL AND last_seen < ?");
    $st->execute([$retentionDate . ' 00:00:00']);
    $result['pruned_visitors'] = $st->rowCount();
    $keepBefore = gmdate('Y-m-d H:i:s', (int)strtotime($today . ' -' . $keepRuns . ' days'));
    $aDb->prepare("DELETE FROM ingest_runs WHERE started_at < ?")->execute([$keepBefore]);
    $aDb->prepare("DELETE FROM job_runs WHERE ran_at < ?")->execute([$keepBefore]);

    // Content-inventory feed (independent of rollups; needs the content DB).
    if (($opts['content_db'] ?? null) instanceof PDO) {
        try {
            $feed = analyticsRebuildFileHits($aDb, $opts['content_db'], $today, $opts['content_feed'] ?? []);
            $result['content_feed'] = ['paths' => $feed['paths'], 'mapped' => $feed['mapped'], 'unmapped' => $feed['unmapped'], 'files' => $feed['files'], 'sources' => $feed['sources']];
        } catch (Throwable $e) {
            $result['content_feed'] = ['error' => $e->getMessage()];
        }
    }

    $result['elapsed'] = round(microtime(true) - $t0, 3);
    // Real runs stamp UTC now; a caller-supplied "today" (tests, --today) stamps that date.
    analyticsRecordJobRun($aDb, 'maintenance', $result, $todayGiven ? $today . ' ' . gmdate('H:i:s') : null);
    return $result;
}

/**
 * (Re)compute rollups.
 *
 * Month rollups (site/source/course/page/ministry) for every complete month
 * that either starts on/after $identifiableFrom (all its hits still keyed →
 * safe to recompute) or has no rollup yet (never de-identified → safe once).
 * A month with a rollup that starts before the horizon is FROZEN and never
 * touched again. Day rollups (site/source/course) follow the same rule per
 * month; for the current, incomplete month every complete day is recomputed.
 *
 * @return array{months: int, days: int}
 */
function analyticsRefreshRollups(PDO $aDb, string $identifiableFrom, string $today): array
{
    $now = gmdate('Y-m-d H:i:s');
    $thisMonth = substr($today, 0, 7);
    $months = $aDb->query("SELECT DISTINCT substr(date_local, 1, 7) AS m FROM hits ORDER BY m")->fetchAll(PDO::FETCH_COLUMN);
    $rolled = $aDb->query("SELECT DISTINCT period_key FROM rollups WHERE period_type = 'month' AND scope_type = 'site'")->fetchAll(PDO::FETCH_COLUMN);
    $rolledSet = array_fill_keys(array_map('strval', $rolled), true);
    $del = $aDb->prepare("DELETE FROM rollups WHERE period_type = ? AND period_key LIKE ?");
    $monthsDone = 0;
    $daysDone = 0;

    foreach ($months as $m) {
        $m = (string)$m;
        $monthStart = $m . '-01';
        $monthEnd = date('Y-m-t', strtotime($monthStart));
        $complete = $m < $thisMonth;
        $identifiable = $monthStart >= $identifiableFrom;
        $frozen = isset($rolledSet[$m]) && !$identifiable;

        if ($complete && !$frozen) {
            $aDb->beginTransaction();
            try {
                $del->execute(['month', $m]);
                $del->execute(['day', $m . '-%']);
                analyticsWriteMonthRollup($aDb, $m, $monthStart, $monthEnd, $now);
                $daysDone += analyticsWriteDayRollups($aDb, $monthStart, $monthEnd, $now);
                $aDb->commit();
            } catch (Throwable $e) {
                $aDb->rollBack();
                throw $e;
            }
            $monthsDone++;
        } elseif (!$complete) {
            // Current month: complete days only, always recomputed (its month
            // rollup does not exist, so none of its hits are de-identified).
            $lastComplete = date('Y-m-d', strtotime($today . ' -1 day'));
            if ($lastComplete >= $monthStart) {
                $aDb->beginTransaction();
                try {
                    $del->execute(['day', $m . '-%']);
                    $daysDone += analyticsWriteDayRollups($aDb, $monthStart, min($monthEnd, $lastComplete), $now);
                    $aDb->commit();
                } catch (Throwable $e) {
                    $aDb->rollBack();
                    throw $e;
                }
            }
        }
    }
    return ['months' => $monthsDone, 'days' => $daysDone];
}

/**
 * Month rollup rows for every scope.
 */
function analyticsWriteMonthRollup(PDO $aDb, string $periodKey, string $from, string $to, string $now): void
{
    $ins = $aDb->prepare("INSERT OR REPLACE INTO rollups (period_type, period_key, scope_type, scope_key, hits, page_hits, download_hits, visitors, computed_at)
        VALUES ('month', :period, :scope_type, :scope_key, :hits, :page_hits, :download_hits, :visitors, :now)");
    $agg = "COUNT(*) AS hits, SUM(CASE WHEN hit_type = 'page' THEN 1 ELSE 0 END) AS page_hits, SUM(CASE WHEN hit_type = 'download' THEN 1 ELSE 0 END) AS download_hits, COUNT(DISTINCT visitor_key) AS visitors";
    $scopes = [
        'site' => ["'' AS k", '1 = 1'],
        'source' => ['source AS k', '1 = 1'],
        'course' => ['course_id AS k', 'course_id IS NOT NULL'],
        'page' => ["host || '|' || path AS k", '1 = 1'],
        'ministry' => ["COALESCE(ministry, '') AS k", '1 = 1'],
    ];
    foreach ($scopes as $type => [$keyExpr, $where]) {
        $st = $aDb->prepare("SELECT $keyExpr, $agg FROM hits WHERE date_local BETWEEN ? AND ? AND $where GROUP BY k");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ins->execute([':period' => $periodKey, ':scope_type' => $type, ':scope_key' => (string)$r['k'], ':hits' => (int)$r['hits'],
                ':page_hits' => (int)$r['page_hits'], ':download_hits' => (int)$r['download_hits'], ':visitors' => (int)$r['visitors'], ':now' => $now]);
        }
    }
}

/**
 * Day rollup rows (site/source/course) for every day in [from, to] with hits.
 *
 * @return int days written
 */
function analyticsWriteDayRollups(PDO $aDb, string $from, string $to, string $now): int
{
    $ins = $aDb->prepare("INSERT OR REPLACE INTO rollups (period_type, period_key, scope_type, scope_key, hits, page_hits, download_hits, visitors, computed_at)
        VALUES ('day', :period, :scope_type, :scope_key, :hits, :page_hits, :download_hits, :visitors, :now)");
    $agg = "COUNT(*) AS hits, SUM(CASE WHEN hit_type = 'page' THEN 1 ELSE 0 END) AS page_hits, SUM(CASE WHEN hit_type = 'download' THEN 1 ELSE 0 END) AS download_hits, COUNT(DISTINCT visitor_key) AS visitors";
    $scopes = [
        'site' => ["'' AS k", '1 = 1'],
        'source' => ['source AS k', '1 = 1'],
        'course' => ['course_id AS k', 'course_id IS NOT NULL'],
    ];
    $days = [];
    foreach ($scopes as $type => [$keyExpr, $where]) {
        $st = $aDb->prepare("SELECT date_local AS d, $keyExpr, $agg FROM hits WHERE date_local BETWEEN ? AND ? AND $where GROUP BY d, k");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $days[(string)$r['d']] = true;
            $ins->execute([':period' => (string)$r['d'], ':scope_type' => $type, ':scope_key' => (string)$r['k'], ':hits' => (int)$r['hits'],
                ':page_hits' => (int)$r['page_hits'], ':download_hits' => (int)$r['download_hits'], ':visitors' => (int)$r['visitors'], ':now' => $now]);
        }
    }
    return count($days);
}
