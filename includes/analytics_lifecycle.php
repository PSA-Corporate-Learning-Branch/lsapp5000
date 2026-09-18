<?php

/**
 * Analytics lifecycle invariants shared by ingestion, maintenance and backups.
 * No application database or network access: all operations use the supplied DB.
 */
function analyticsEnsureLifecycleSchema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS analytics_state (name TEXT PRIMARY KEY, value TEXT NOT NULL)");
    $db->exec("INSERT OR IGNORE INTO analytics_state VALUES ('writer', '1')");
    $db->exec(analyticsIdentityLossSchemaSql());
    if (!$db->query("SELECT 1 FROM analytics_state WHERE name = 'collection_contract_v2'")->fetchColumn()) {
        analyticsWriteTransaction($db, function () use ($db): void {
            foreach (analyticsMinimizeMetadataSql() as $sql) {
                $db->exec($sql);
            }
            $db->exec("INSERT OR IGNORE INTO analytics_state VALUES ('collection_contract_v2', '1')");
        });
    }
}

/**
 * Reserve SQLite's single writer BEFORE reading rules or affected hits.
 * PDO's deferred beginTransaction alone permits another writer between reads.
 */
function analyticsReserveWriter(PDO $db): void
{
    $db->exec("UPDATE analytics_state SET value = value WHERE name = 'writer'");
}

/**
 * Nested attribution helpers join the caller's transaction. A rule edit and all
 * its repairs commit together; ingestion loads rules inside the same writer
 * reservation on each batch. No buffered hit can commit an obsolete mapping.
 *
 * @template T
 * @param callable(): T $work
 * @return T
 */
function analyticsWriteTransaction(PDO $db, callable $work): mixed
{
    if ($db->inTransaction()) {
        return $work();
    }
    $db->beginTransaction();
    try {
        analyticsReserveWriter($db);
        $result = $work();
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

/**
 * 0 = identity removed after safe rollup; 1 = visitor counts cannot be rebuilt.
 * The row ID keeps this fact attached when a hit is reattributed. No identifiers
 * or duplicate page metadata live here. Frozen rollups retain the uncertainty
 * after raw-hit pruning.
 */
function analyticsIdentityLossSchemaSql(): string
{
    return 'CREATE TABLE IF NOT EXISTS analytics_identity_loss (hit_id INTEGER PRIMARY KEY, uncertain INTEGER NOT NULL DEFAULT 1)';
}

/** @return list<string> */
function analyticsMinimizeMetadataSql(): array
{
    return [
        // Historical external page keys may outlive the corresponding raw hit.
        // Only server-log hosts and the minimized beacon aggregate are retained.
        "DELETE FROM rollups WHERE scope_type = 'page' AND scope_key <> 'beacon|/'
            AND substr(scope_key, 1, instr(scope_key, '|') - 1) NOT IN (SELECT DISTINCT host FROM hits WHERE via = 'log')",
        // Remove old beacon page dimensions before replacing their raw values.
        "DELETE FROM rollups WHERE scope_type = 'page' AND scope_key IN
            (SELECT host || '|' || path FROM hits WHERE via = 'beacon' AND (host <> 'beacon' OR path <> '/'))",
        'UPDATE hits SET title = NULL, referrer_path = NULL WHERE title IS NOT NULL OR referrer_path IS NOT NULL',
        "UPDATE hits SET host = 'beacon', path = '/' WHERE via = 'beacon' AND (host <> 'beacon' OR path <> '/')",
        // Backups execute plain SQLite, so validate hostname labels without a
        // PHP callback. json_array keeps even malformed input safe while
        // splitting labels. This matches the browser/ingester's ASCII contract.
        "UPDATE hits SET referrer_host = NULL WHERE via = 'beacon' AND referrer_host IS NOT NULL AND (
            length(referrer_host) NOT BETWEEN 1 AND 253
            OR instr(referrer_host, char(0)) > 0
            OR referrer_host GLOB '*[^a-z0-9.-]*'
            OR EXISTS (SELECT 1 FROM json_each(replace(json_array(hits.referrer_host), '.', '\",\"'))
                WHERE length(value) NOT BETWEEN 1 AND 63
                    OR substr(value, 1, 1) NOT GLOB '[a-z0-9]'
                    OR substr(value, -1, 1) NOT GLOB '[a-z0-9]'))",
        "UPDATE hits SET site_key = NULL WHERE site_key IS NOT NULL AND NOT EXISTS
            (SELECT 1 FROM course_paths p WHERE p.host = '*' AND p.path_prefix = hits.site_key)",
    ];
}

/**
 * Invalidate only aggregates whose scope contains a hit with unrecoverable
 * identity. Fully frozen totals with no affected hits remain reliable.
 */
function analyticsInvalidateLostRollupsSql(): string
{
    return "UPDATE rollups SET visitors_known = 0 WHERE EXISTS (
        SELECT 1 FROM hits h JOIN analytics_identity_loss l ON l.hit_id = h.id AND l.uncertain = 1
        WHERE (CASE rollups.period_type WHEN 'day' THEN h.date_local ELSE substr(h.date_local, 1, 7) END) = rollups.period_key
        AND (rollups.scope_type = 'site'
            OR (rollups.scope_type = 'source' AND rollups.scope_key = h.source)
            OR (rollups.scope_type = 'course' AND rollups.scope_key = h.course_id)
            OR (rollups.scope_type = 'page' AND rollups.scope_key = h.host || '|' || h.path)
            OR (rollups.scope_type = 'ministry' AND rollups.scope_key = COALESCE(h.ministry, ''))))";
}

/** @return list<string> Snapshot only: preserve cursors, strip identities, compact deleted bytes. */
function analyticsSnapshotSanitizeSql(): array
{
    return array_merge([
        analyticsIdentityLossSchemaSql(),
        'INSERT OR REPLACE INTO analytics_identity_loss (hit_id, uncertain) SELECT id, 1 FROM hits WHERE visitor_key IS NOT NULL',
        analyticsInvalidateLostRollupsSql(),
        'DELETE FROM visitors',
        'UPDATE hits SET visitor_key = NULL, division = NULL, branch = NULL',
    ], analyticsMinimizeMetadataSql(), ['VACUUM']);
}

/**
 * Maximum identity lifetime does not depend on source health or month freezes.
 * Safe rollups are handled first by normal de-identification; remaining expired
 * keys are explicitly marked unavailable, then destroyed in the same commit.
 */
function analyticsExpireIdentity(PDO $db, string $before, string $today): int
{
    return analyticsWriteTransaction($db, function () use ($db, $before, $today): int {
        $db->prepare('INSERT OR REPLACE INTO analytics_identity_loss (hit_id, uncertain)
            SELECT id, 1 FROM hits WHERE date_local < ? AND visitor_key IS NOT NULL')->execute([$before]);
        $db->exec(analyticsInvalidateLostRollupsSql());
        $db->prepare("INSERT INTO month_state (period_key, deidentified_at, stale_reason)
            SELECT DISTINCT substr(date_local, 1, 7), datetime('now'), 'identity expired before complete rollup'
            FROM hits WHERE date_local < ? AND visitor_key IS NOT NULL
            ON CONFLICT(period_key) DO UPDATE SET deidentified_at = COALESCE(month_state.deidentified_at, excluded.deidentified_at), stale_reason = excluded.stale_reason")
            ->execute([$before]);
        $st = $db->prepare('UPDATE hits SET visitor_key = NULL, division = NULL, branch = NULL
            WHERE date_local < ? AND (visitor_key IS NOT NULL OR division IS NOT NULL OR branch IS NOT NULL)');
        $st->execute([$before]);
        $n = $st->rowCount();
        // Resolver outages must not extend the plaintext-IDIR TTL either.
        $db->prepare("UPDATE visitors SET idir_pending = NULL, idir_pending_since = NULL
            WHERE idir_pending IS NOT NULL AND COALESCE(idir_pending_since, first_seen) < ?")
            ->execute([date('Y-m-d', (int)strtotime($today . ' -7 days')) . ' 00:00:00']);
        return $n;
    });
}

function analyticsHasIdentityLoss(PDO $db, string $scopeType, string $scopeKey, string $from, string $to): bool
{
    [$where, $params] = analyticsScopeWhere($scopeType, $scopeKey);
    $st = $db->prepare("SELECT 1 FROM hits WHERE $where AND date_local BETWEEN ? AND ?
        AND EXISTS (SELECT 1 FROM analytics_identity_loss l WHERE l.hit_id = hits.id AND l.uncertain = 1) LIMIT 1");
    $st->execute(array_merge($params, [$from, $to]));
    return (bool)$st->fetchColumn();
}
