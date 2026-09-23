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
 * Ministry is the reporting dimension. Division and branch are kept only
 * inside the identifiable window (de-identification drops them, because a
 * level3_branch is a handful of people and the tuple re-links a trail).
 *
 * Job title (`jobcode_desc`) and `EMPL_STATUS` are deliberately NOT collected:
 * nothing reads them, and job title alongside ministry and branch is close to
 * a direct identifier. The columns remain so existing rows can be drained.
 *
 * @param array<string, mixed> $record
 * @return array{ministry: ?string, division: ?string, branch: ?string}
 */
function analyticsDimensionsFromRecord(array $record): array
{
    return [
        'ministry' => analyticsRecordField($record, 'Organization'),
        'division' => analyticsRecordField($record, 'level2_division'),
        'branch' => analyticsRecordField($record, 'level3_branch'),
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
    $sel = $aDb->prepare("SELECT visitor_key, idir_pending, idir_pending_since FROM visitors WHERE idir_pending IS NOT NULL
        ORDER BY resolve_attempts ASC, idir_pending_since ASC LIMIT ?");
    $sel->bindValue(1, $max, PDO::PARAM_INT);
    $sel->execute();
    $pending = $sel->fetchAll(PDO::FETCH_ASSOC);

    $updOk = $aDb->prepare("UPDATE visitors SET ministry = :ministry, division = :division, branch = :branch,
            classification = NULL, empl_status = NULL, resolved_at = :now,
            resolve_attempts = resolve_attempts + 1, last_error = NULL, idir_pending = NULL, idir_pending_since = NULL
        WHERE visitor_key = :key");
    $updMiss = $aDb->prepare("UPDATE visitors SET resolved_at = :now, resolve_attempts = resolve_attempts + 1,
            last_error = 'not_found', idir_pending = NULL, idir_pending_since = NULL
        WHERE visitor_key = :key");
    $updErr = $aDb->prepare("UPDATE visitors SET resolve_attempts = resolve_attempts + 1, last_error = :err WHERE visitor_key = :key");
    // Two cases. `ministry IS NULL` covers a first resolution. `ts_utc >= :since`
    // covers a REFRESH: dimensions go stale when someone changes ministry, and
    // any hit recorded since the refresh was armed still carries the previous
    // values — including the hit that triggered the refresh, which is exactly
    // the row proving they had moved. Older hits keep the dimensions of their
    // own era: a refresh corrects the present, it does not rewrite history.
    $backfill = $aDb->prepare("UPDATE hits SET ministry = :ministry, division = :division, branch = :branch
        WHERE visitor_key = :key AND (ministry IS NULL OR (:since IS NOT NULL AND ts_utc >= :since))");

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
                    ':now' => $now, ':key' => $key]);
                if ($dims['ministry'] !== null || $dims['division'] !== null || $dims['branch'] !== null) {
                    $backfill->execute([':ministry' => $dims['ministry'], ':division' => $dims['division'], ':branch' => $dims['branch'],
                        ':key' => $key, ':since' => $row['idir_pending_since'] ?? null]);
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
        'late_hits' => 0, 'unknown_scopes' => 0,
        'pruned_hits' => 0, 'pruned_visitors' => 0, 'identifiable_from' => $identifiableFrom, 'elapsed' => 0.0];

    // Rollups must be computed from complete data: if any source's latest ingest
    // run stopped on budget, older months may still be filling — wait.
    $behind = analyticsSourcesBehind($aDb, $opts['sources'] ?? null, $opts['now'] ?? null);
    if ($behind !== []) {
        $result['skipped'] = true;
        $result['skip_reason'] = 'ingest still catching up on: ' . implode(', ', $behind);
        // Surface recurring reporting outages. Identity expiry below is
        // independent and always continues, even when rollups cannot run.
        $result['skipped_days'] = analyticsConsecutiveSkippedRuns($aDb) + 1;
        $result['skip_escalated'] = $result['skipped_days'] >= (int)($opts['skip_escalate_after'] ?? 3);
        if ($result['skip_escalated']) {
            app_log('error', 'Analytics maintenance has been skipped repeatedly; reporting completeness is unavailable; identity expiry continues', [
                'consecutive_skips' => $result['skipped_days'],
                'sources_behind' => $behind,
            ]);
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
        $result['late_hits'] = $r['late_hits'];
        $result['unknown_scopes'] = $r['unknown_scopes'];
        $result['deidentified'] = analyticsDeidentify($aDb, $identifiableFrom, $today, (int)($opts['freeze_grace_days'] ?? ANALYTICS_FREEZE_GRACE_DAYS));
    }

    $result['deidentified'] += analyticsExpireIdentity($aDb, $identifiableFrom, $today);
    foreach (analyticsMinimizeMetadataSql() as $sql) {
        $aDb->exec($sql);
    }

    // Housekeeping (safe regardless).
    $aDb->exec('DELETE FROM analytics_identity_loss WHERE NOT EXISTS (SELECT 1 FROM hits WHERE hits.id = analytics_identity_loss.hit_id)');
    // Drain job titles collected before they stopped being gathered.
    $aDb->exec("UPDATE visitors SET classification = NULL, empl_status = NULL WHERE classification IS NOT NULL OR empl_status IS NOT NULL");

    // A visitor row exists to give a keyed hit its dimensions. Once every hit
    // referencing it has been de-identified it is a standing per-person record
    // — pseudonym plus ministry, division, branch, first_seen and last_seen —
    // serving no purpose, and it previously survived until the 400-day raw
    // retention cutoff. That outlives the 35-day promise by a year. Retire it
    // as soon as nothing needs it; a row still holding an unresolved IDIR is
    // left to the resolver's own TTL rather than yanked mid-resolution.
    $st = $aDb->prepare("DELETE FROM visitors
        WHERE idir_pending IS NULL
          AND NOT EXISTS (SELECT 1 FROM hits h WHERE h.visitor_key = visitors.visitor_key)");
    $st->execute();
    $result['pruned_visitors'] = $st->rowCount();

    // Backstop for anything the above cannot reach (e.g. a row whose hits were
    // pruned wholesale rather than de-identified).
    $st = $aDb->prepare("DELETE FROM visitors WHERE idir_pending IS NULL AND last_seen < ?");
    $st->execute([$retentionDate . ' 00:00:00']);
    $result['pruned_visitors'] += $st->rowCount();
    $keepBefore = gmdate('Y-m-d H:i:s', (int)strtotime($today . ' -' . $keepRuns . ' days'));
    $aDb->prepare("DELETE FROM ingest_runs WHERE started_at < ?")->execute([$keepBefore]);
    $aDb->prepare("DELETE FROM job_runs WHERE ran_at < ?")->execute([$keepBefore]);

    // Content-inventory feed. NOT independent of the skip: this feed decides
    // whether a file looks abandoned enough to purge, and the inventory reads a
    // missing file_hits row as "no traffic". Rebuilding it from a hits table we
    // have just established is incomplete replaces a known-good snapshot with
    // one that marks live content as untouched — the failure mode that ends in
    // deleting something people are using. Keep the last healthy snapshot and
    // record that it is no longer current.
    if (($opts['content_db'] ?? null) instanceof PDO) {
        if ($result['skipped']) {
            analyticsContentFeedRecordStatus(
                $opts['content_db'],
                false,
                null,
                'Not rebuilt on ' . $today . ': ' . (string)$result['skip_reason']
            );
            $result['content_feed'] = ['status' => 'skipped', 'reason' => $result['skip_reason']];
        } else {
            try {
                $feed = analyticsRebuildFileHits($aDb, $opts['content_db'], $today, array_replace($opts['content_feed'] ?? [], ['now' => $opts['now'] ?? null]));
                $result['content_feed'] = ['status' => $feed['status'], 'paths' => $feed['paths'], 'mapped' => $feed['mapped'], 'unmapped' => $feed['unmapped'], 'files' => $feed['files'], 'sources' => $feed['sources']];
            } catch (Throwable $e) {
                analyticsContentFeedRecordStatus($opts['content_db'], false, null, 'Rebuild failed on ' . $today . ': ' . $e->getMessage());
                $result['content_feed'] = ['status' => 'error', 'error' => $e->getMessage()];
            }
        }
    }

    $result['elapsed'] = round(microtime(true) - $t0, 3);
    // Real runs stamp UTC now; a caller-supplied "today" (tests, --today) stamps that date.
    analyticsRecordJobRun($aDb, 'maintenance', $result, $todayGiven ? $today . ' ' . gmdate('H:i:s') : null);
    return $result;
}

/**
 * How many maintenance runs in a row have skipped, most recent first.
 */
function analyticsConsecutiveSkippedRuns(PDO $aDb): int
{
    $st = $aDb->query("SELECT summary_json FROM job_runs WHERE job = 'maintenance' ORDER BY id DESC LIMIT 60");
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $json) {
        $s = json_decode((string)$json, true);
        if (!is_array($s) || empty($s['skipped'])) {
            break;
        }
        $n++;
    }
    return $n;
}

/**
 * Destroy visitor keys past the horizon.
 *
 * Two guards, both of which the month-membership test this replaced was
 * missing. A row is only stripped when
 *
 *   1. its month has been rolled up AND the row is at or below the watermark
 *      those figures were computed from — so a hit that arrived after the
 *      rollup is never stripped before anything has counted it; and
 *   2. its month is freeze-eligible: every source has ingested past the month
 *      end, so the month is not still filling.
 *
 * The first row stripped in a month stamps `deidentified_at`, which is what
 * makes the month frozen from then on — regardless of what the horizon is
 * later changed to.
 *
 * @return int rows de-identified
 */
function analyticsDeidentify(PDO $aDb, string $identifiableFrom, string $today, int $graceDays = ANALYTICS_FREEZE_GRACE_DAYS): int
{
    $now = gmdate('Y-m-d H:i:s');
    $total = 0;
    // division and branch go with the key. Ministry stays — it is what the
    // reporting is for. Keeping the finer two would leave (ministry, division,
    // branch) at second precision on every row, and a real level3_branch is
    // small enough that grouping on it reconstructs an individual's trail,
    // which is precisely what the horizon is supposed to make impossible.
    $strip = $aDb->prepare("UPDATE hits SET visitor_key = NULL, division = NULL, branch = NULL
        WHERE substr(date_local, 1, 7) = ? AND date_local < ? AND visitor_key IS NOT NULL AND id <= ?");
    $stamp = $aDb->prepare("UPDATE month_state SET deidentified_at = ? WHERE period_key = ? AND deidentified_at IS NULL");

    foreach (analyticsMonthStateMap($aDb) as $m => $st) {
        if ($st['rolled_at'] === null || $st['max_hit_id'] <= 0) {
            continue; // never rolled up: nothing has counted these hits yet
        }
        if ($st['deidentified_at'] === null && !analyticsMonthFreezeEligible($aDb, $m, $today, $graceDays)) {
            continue; // the month can still grow
        }
        $aDb->prepare("INSERT OR IGNORE INTO analytics_identity_loss (hit_id, uncertain)
            SELECT id, 0 FROM hits WHERE substr(date_local, 1, 7) = ? AND date_local < ? AND visitor_key IS NOT NULL AND id <= ?")
            ->execute([$m, $identifiableFrom, $st['max_hit_id']]);
        $strip->execute([$m, $identifiableFrom, $st['max_hit_id']]);
        $n = $strip->rowCount();
        if ($n > 0) {
            $total += $n;
            $stamp->execute([$now, $m]);
        }
    }
    return $total;
}

/**
 * (Re)compute rollups.
 *
 * A month is FROZEN once its visitor keys have actually been destroyed
 * (`month_state.deidentified_at`) — a fact about the data, not a function of
 * the current horizon setting. A frozen month's `visitors` can never be
 * recomputed, only preserved; its hit counts always can, since they need no
 * keys. So:
 *
 *   not frozen        → full recompute, and record the hits.id watermark the
 *                       figures were computed from
 *   frozen, unchanged → left completely alone
 *   frozen, changed   → hit counts recomputed exactly; the figures that depend
 *                       on destroyed keys are marked UNKNOWN rather than
 *                       silently rewritten as zero
 *
 * "Changed" means either late-arriving hits (id above the watermark) or a
 * re-attribution that moved hits between courses (`stale_reason`).
 *
 * Day rollups (site/source/course) follow the month; for the current,
 * incomplete month every complete day is recomputed.
 *
 * @return array{months: int, days: int, late_hits: int, unknown_scopes: int}
 */
function analyticsRefreshRollups(PDO $aDb, string $identifiableFrom, string $today): array
{
    $now = gmdate('Y-m-d H:i:s');
    $thisMonth = substr($today, 0, 7);
    $months = $aDb->query("SELECT DISTINCT substr(date_local, 1, 7) AS m FROM hits ORDER BY m")->fetchAll(PDO::FETCH_COLUMN);
    $state = analyticsMonthStateMap($aDb);
    $del = $aDb->prepare("DELETE FROM rollups WHERE period_type = ? AND period_key LIKE ?");
    $maxId = $aDb->prepare("SELECT COALESCE(MAX(id), 0) FROM hits WHERE substr(date_local, 1, 7) = ?");
    $lateCount = $aDb->prepare("SELECT COUNT(*) FROM hits WHERE substr(date_local, 1, 7) = ? AND id > ?");
    $putState = $aDb->prepare("INSERT INTO month_state (period_key, rolled_at, max_hit_id, stale_reason) VALUES (?, ?, ?, NULL)
        ON CONFLICT(period_key) DO UPDATE SET rolled_at = excluded.rolled_at, max_hit_id = excluded.max_hit_id, stale_reason = NULL");
    $monthsDone = 0;
    $daysDone = 0;
    $lateHits = 0;
    $unknownScopes = 0;

    foreach ($months as $m) {
        $m = (string)$m;
        $monthStart = $m . '-01';
        $monthEnd = date('Y-m-t', strtotime($monthStart));
        $complete = $m < $thisMonth;
        $st = $state[$m] ?? null;
        $frozen = $st !== null && $st['deidentified_at'] !== null;

        if ($complete && $frozen) {
            // Keys are gone. Only touch this month if its data actually moved.
            $maxId->execute([$m]);
            $nowMax = (int)$maxId->fetchColumn();
            $lateCount->execute([$m, $st['max_hit_id']]);
            $late = (int)$lateCount->fetchColumn();
            $stale = $st['stale_reason'];
            if ($late === 0 && $stale === null) {
                continue;
            }
            $lateHits += $late;
            // A late arrival casts doubt on every scope (the new visitor may or
            // may not be among those already counted); a re-attribution only
            // moves course_id, so only the course scope becomes unknowable.
            $scopes = $late > 0 ? ['site', 'source', 'course', 'page', 'ministry'] : ['course'];
            $aDb->beginTransaction();
            try {
                $unknownScopes += analyticsRecountFrozenMonth($aDb, $m, $monthStart, $monthEnd, $scopes, $now);
                $putState->execute([$m, $now, $nowMax]);
                $aDb->commit();
            } catch (Throwable $e) {
                $aDb->rollBack();
                throw $e;
            }
            $monthsDone++;
            continue;
        }

        if ($complete) {
            $maxId->execute([$m]);
            $nowMax = (int)$maxId->fetchColumn();
            $aDb->beginTransaction();
            try {
                $del->execute(['month', $m]);
                $del->execute(['day', $m . '-%']);
                analyticsWriteMonthRollup($aDb, $m, $monthStart, $monthEnd, $now);
                $daysDone += analyticsWriteDayRollups($aDb, $monthStart, $monthEnd, $now);
                $putState->execute([$m, $now, $nowMax]);
                $aDb->commit();
            } catch (Throwable $e) {
                $aDb->rollBack();
                throw $e;
            }
            $monthsDone++;
        } else {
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
    return ['months' => $monthsDone, 'days' => $daysDone, 'late_hits' => $lateHits, 'unknown_scopes' => $unknownScopes];
}

/**
 * Rewrite the given scopes of a FROZEN month.
 *
 * Hit counts are recomputed exactly — they never needed keys. `visitors`
 * cannot be: the keys behind the stored figure are gone, so recomputing would
 * yield ~0 and re-deriving it is impossible. The previously stored value is
 * therefore preserved as the best record we have, and the row is marked
 * `visitors_known = 0` so the read side renders it as unknown instead of
 * presenting a figure we know the data can no longer support.
 *
 * @param list<string> $scopeTypes
 * @return int rows marked unknown
 */
function analyticsRecountFrozenMonth(PDO $aDb, string $m, string $monthStart, string $monthEnd, array $scopeTypes, string $now): int
{
    $dayScopes = ['site', 'source', 'course'];
    $marked = 0;
    foreach ($scopeTypes as $scope) {
        // Remember what each scope key was last known to be worth.
        $prev = [];
        $sel = $aDb->prepare("SELECT period_type, period_key, scope_key, visitors, visitors_known FROM rollups WHERE scope_type = ? AND (period_key = ? OR period_key LIKE ?)");
        $sel->execute([$scope, $m, $m . '-%']);
        foreach ($sel->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $prev[$r['period_type'] . "\x1f" . $r['period_key'] . "\x1f" . $r['scope_key']] = ['v' => (int)$r['visitors'], 'k' => (int)$r['visitors_known']];
        }

        $aDb->prepare("DELETE FROM rollups WHERE scope_type = ? AND period_type = 'month' AND period_key = ?")->execute([$scope, $m]);
        if (in_array($scope, $dayScopes, true)) {
            $aDb->prepare("DELETE FROM rollups WHERE scope_type = ? AND period_type = 'day' AND period_key LIKE ?")->execute([$scope, $m . '-%']);
        }

        analyticsWriteMonthRollup($aDb, $m, $monthStart, $monthEnd, $now, [$scope]);
        if (in_array($scope, $dayScopes, true)) {
            analyticsWriteDayRollups($aDb, $monthStart, $monthEnd, $now, [$scope]);
        }

        // Restore the last known uniques and flag them as no longer verifiable.
        $upd = $aDb->prepare("UPDATE rollups SET visitors = ?, visitors_known = 0 WHERE period_type = ? AND period_key = ? AND scope_type = ? AND scope_key = ?");
        $sel->execute([$scope, $m, $m . '-%']);
        foreach ($sel->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = $r['period_type'] . "\x1f" . $r['period_key'] . "\x1f" . $r['scope_key'];
            $upd->execute([$prev[$k]['v'] ?? 0, $r['period_type'], $r['period_key'], $scope, $r['scope_key']]);
            $marked++;
        }
    }
    return $marked;
}

/**
 * Month rollup rows for every scope, or only $only when given.
 *
 * @param list<string> $only
 */
function analyticsWriteMonthRollup(PDO $aDb, string $periodKey, string $from, string $to, string $now, array $only = []): void
{
    $ins = $aDb->prepare("INSERT OR REPLACE INTO rollups (period_type, period_key, scope_type, scope_key, hits, page_hits, download_hits, visitors, computed_at, visitors_known)
        VALUES ('month', :period, :scope_type, :scope_key, :hits, :page_hits, :download_hits, :visitors, :now, :known)");
    $agg = "COUNT(*) AS hits, SUM(CASE WHEN hit_type = 'page' THEN 1 ELSE 0 END) AS page_hits, SUM(CASE WHEN hit_type = 'download' THEN 1 ELSE 0 END) AS download_hits, COUNT(DISTINCT visitor_key) AS visitors, MIN(CASE WHEN EXISTS (SELECT 1 FROM analytics_identity_loss l WHERE l.hit_id = hits.id AND l.uncertain = 1) THEN 0 ELSE 1 END) AS known";
    $scopes = [
        'site' => ["'' AS k", '1 = 1'],
        'source' => ['source AS k', '1 = 1'],
        'course' => ['course_id AS k', 'course_id IS NOT NULL'],
        'page' => ["host || '|' || path AS k", '1 = 1'],
        'ministry' => ["COALESCE(ministry, '') AS k", '1 = 1'],
    ];
    if ($only !== []) {
        $scopes = array_intersect_key($scopes, array_fill_keys($only, true));
    }
    foreach ($scopes as $type => [$keyExpr, $where]) {
        $st = $aDb->prepare("SELECT $keyExpr, $agg FROM hits WHERE date_local BETWEEN ? AND ? AND $where GROUP BY k");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ins->execute([':period' => $periodKey, ':scope_type' => $type, ':scope_key' => (string)$r['k'], ':hits' => (int)$r['hits'],
                ':page_hits' => (int)$r['page_hits'], ':download_hits' => (int)$r['download_hits'], ':visitors' => (int)$r['visitors'], ':now' => $now, ':known' => (int)$r['known']]);
        }
    }
}

/**
 * Day rollup rows (site/source/course) for every day in [from, to] with hits,
 * or only $only when given.
 *
 * @param list<string> $only
 * @return int days written
 */
function analyticsWriteDayRollups(PDO $aDb, string $from, string $to, string $now, array $only = []): int
{
    $ins = $aDb->prepare("INSERT OR REPLACE INTO rollups (period_type, period_key, scope_type, scope_key, hits, page_hits, download_hits, visitors, computed_at, visitors_known)
        VALUES ('day', :period, :scope_type, :scope_key, :hits, :page_hits, :download_hits, :visitors, :now, :known)");
    $agg = "COUNT(*) AS hits, SUM(CASE WHEN hit_type = 'page' THEN 1 ELSE 0 END) AS page_hits, SUM(CASE WHEN hit_type = 'download' THEN 1 ELSE 0 END) AS download_hits, COUNT(DISTINCT visitor_key) AS visitors, MIN(CASE WHEN EXISTS (SELECT 1 FROM analytics_identity_loss l WHERE l.hit_id = hits.id AND l.uncertain = 1) THEN 0 ELSE 1 END) AS known";
    $scopes = [
        'site' => ["'' AS k", '1 = 1'],
        'source' => ['source AS k', '1 = 1'],
        'course' => ['course_id AS k', 'course_id IS NOT NULL'],
    ];
    if ($only !== []) {
        $scopes = array_intersect_key($scopes, array_fill_keys($only, true));
    }
    $days = [];
    foreach ($scopes as $type => [$keyExpr, $where]) {
        $st = $aDb->prepare("SELECT date_local AS d, $keyExpr, $agg FROM hits WHERE date_local BETWEEN ? AND ? AND $where GROUP BY d, k");
        $st->execute([$from, $to]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $days[(string)$r['d']] = true;
            $ins->execute([':period' => (string)$r['d'], ':scope_type' => $type, ':scope_key' => (string)$r['k'], ':hits' => (int)$r['hits'],
                ':page_hits' => (int)$r['page_hits'], ':download_hits' => (int)$r['download_hits'], ':visitors' => (int)$r['visitors'], ':now' => $now, ':known' => (int)$r['known']]);
        }
    }
    return count($days);
}
