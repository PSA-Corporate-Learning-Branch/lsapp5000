<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
require_once __DIR__ . '/../includes/audit_trigger_schema.php';

/**
 * Migration: courses.hub_include_sync becomes NOT NULL DEFAULT 1 (#575).
 *
 * The flag used to default to 0, so a 0 meant three things at once: "the sync
 * hasn't picked this course up yet", "the sync swept it", and "a person
 * excluded it". The sync inferred which from hub_published and wrote the flag
 * itself, and ticking Include in HUB on a course it hadn't adopted yet
 * silently excluded that course from the sync for good. Now 0 means only "a
 * person excluded this course"; the course edit form is the only writer.
 *
 * Two parts, both idempotent:
 *   A. Data: every course goes to 1 except the deliberate exclusions below,
 *      which go to 0. Plain UPDATEs, so each changed course gets an audit row
 *      explaining its new value. modified_at is not touched.
 *   B. Schema: rebuild courses from the canonical definition in
 *      database/schema.sql so the column is NOT NULL DEFAULT 1. Rows and
 *      rowids are copied verbatim (courses_fts is external-content), every
 *      index and trigger that was on courses is recreated (triggers from the
 *      canonical schema where it defines them), and the FTS index is rebuilt.
 *      Refuses to run if the live and canonical column sets differ, because
 *      the copy would silently drop or invent columns. The FTS rebuild is in
 *      the same transaction, so a failure rolls Part B back and a re-run
 *      retries it.
 *
 * Refuses to start at all if PRAGMA quick_check reports damage.
 *
 * Dry run by default:
 *   php tools/migrate_hub_include_sync_default.php
 *   php tools/migrate_hub_include_sync_default.php --apply
 */

/**
 * The deliberate exclusions as of 2026-11-19, confirmed by the course owners:
 * the feed can never carry them (Annual Review has no partner keyword) or
 * their ELM link must not be public (Fierce Conversations is restricted to
 * supervisors).
 */
const HUB_INCLUDE_SYNC_KEEP_EXCLUDED = [
    '20240919105950-1', // Annual Review
    '12',               // Fierce Conversations (Restricted to Supervisors)
];

/**
 * @param list<string> $keepExcluded course_ids that stay excluded (0)
 * @return list<string> human-readable report lines
 */
function runHubIncludeSyncDefaultMigration(PDO $db, string $schemaSql, array $keepExcluded, bool $apply): array
{
    $report = [];
    $needsRebuild = !hubSyncColumnIsMigrated($db, 'courses');

    // Check before writing anything: a refused run must leave no partial change.
    // A table rebuild on a damaged file can only make things worse.
    hubSyncAssertHealthy($db);
    $canonicalTable = null;
    if ($needsRebuild) {
        $canonicalTable = hubSyncCanonicalCoursesTable($schemaSql);
        hubSyncAssertRebuildable($db, $canonicalTable);
    }

    // ── Part A: data ────────────────────────────────────────────────────────
    $keep = array_values(array_unique(array_map('strval', $keepExcluded)));
    $in = $keep === [] ? "''" : implode(', ', array_map([$db, 'quote'], $keep));

    $existing = $db->query("SELECT course_id FROM courses WHERE course_id IN ({$in})")->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_diff($keep, array_map('strval', $existing)) as $missing) {
        $report[] = "WARNING: kept exclusion '{$missing}' is not in this database; nothing to keep.";
    }

    $toOne = (int) $db->query("SELECT COUNT(*) FROM courses WHERE hub_include_sync IS NOT 1 AND course_id NOT IN ({$in})")->fetchColumn();
    $toZero = (int) $db->query("SELECT COUNT(*) FROM courses WHERE hub_include_sync IS NOT 0 AND course_id IN ({$in})")->fetchColumn();

    if ($toOne === 0 && $toZero === 0) {
        $report[] = 'No course needs hub_include_sync changed.';
    } elseif (!$apply) {
        $report[] = "Data: would set hub_include_sync = 1 on {$toOne} course(s).";
        $report[] = "Data: would set hub_include_sync = 0 on {$toZero} course(s) (kept exclusions).";
    } else {
        $db->beginTransaction();
        try {
            $db->exec("UPDATE courses SET hub_include_sync = 1 WHERE hub_include_sync IS NOT 1 AND course_id NOT IN ({$in})");
            $db->exec("UPDATE courses SET hub_include_sync = 0 WHERE hub_include_sync IS NOT 0 AND course_id IN ({$in})");
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        $report[] = "Data: set hub_include_sync = 1 on {$toOne} course(s) and 0 on {$toZero} kept exclusion(s) (audited).";
    }

    // ── Part B: schema ──────────────────────────────────────────────────────
    if (!$needsRebuild) {
        $report[] = 'courses.hub_include_sync is already NOT NULL DEFAULT 1; no rebuild needed.';
        return $report;
    }
    if (!$apply) {
        $report[] = 'Schema: would rebuild courses so hub_include_sync is NOT NULL DEFAULT 1.';
        return $report;
    }

    $report = array_merge($report, hubSyncRebuildCourses($db, (string) $canonicalTable, $schemaSql));
    return $report;
}

function hubSyncAssertHealthy(PDO $db): void
{
    $problems = $db->query('PRAGMA quick_check')->fetchAll(PDO::FETCH_COLUMN);
    if ($problems !== ['ok']) {
        $lines = preg_split('/\R/', implode("\n", array_map('strval', $problems))) ?: [];
        $lines = array_values(array_filter($lines, static fn (string $l): bool => !str_starts_with($l, '***')));
        throw new RuntimeException(sprintf(
            'The database fails PRAGMA quick_check (%d problem line(s), e.g. "%s"). Nothing was changed. Repair the file — run PRAGMA integrity_check for the full list — before running this migration.',
            count($lines),
            $lines[0] ?? 'unknown'
        ));
    }
}

function hubSyncColumnIsMigrated(PDO $db, string $table): bool
{
    foreach ($db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC) as $col) {
        if ($col['name'] === 'hub_include_sync') {
            return (int) $col['notnull'] === 1 && (string) $col['dflt_value'] === '1';
        }
    }
    throw new RuntimeException("{$table} has no hub_include_sync column");
}

/** The canonical CREATE TABLE courses statement from schema.sql. */
function hubSyncCanonicalCoursesTable(string $schemaSql): string
{
    if (!preg_match('/^CREATE TABLE courses \(.*?\n\);/ms', $schemaSql, $m)) {
        throw new RuntimeException('Could not locate CREATE TABLE courses in schema.sql');
    }
    return $m[0];
}

/** @return list<string> column names of $table */
function hubSyncColumns(PDO $db, string $table): array
{
    return array_column($db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name');
}

/**
 * Create the canonical table under a scratch name inside a transaction that is
 * always rolled back, then compare it with the live table.
 */
function hubSyncAssertRebuildable(PDO $db, string $canonicalTable): void
{
    $db->beginTransaction();
    try {
        $db->exec((string) preg_replace('/^CREATE TABLE courses\b/', 'CREATE TABLE courses_hubsync_check', $canonicalTable, 1));
        $canonicalCols = hubSyncColumns($db, 'courses_hubsync_check');
        $canonicalMigrated = hubSyncColumnIsMigrated($db, 'courses_hubsync_check');
    } finally {
        $db->rollBack();
    }

    if (!$canonicalMigrated) {
        throw new RuntimeException('database/schema.sql does not define courses.hub_include_sync as NOT NULL DEFAULT 1; update schema.sql first.');
    }

    $liveCols = hubSyncColumns($db, 'courses');
    $onlyLive = array_diff($liveCols, $canonicalCols);
    $onlyCanonical = array_diff($canonicalCols, $liveCols);
    if ($onlyLive !== [] || $onlyCanonical !== []) {
        throw new RuntimeException(
            'Refusing to rebuild courses: the live and canonical column sets differ'
            . ($onlyLive !== [] ? ' (only in the database: ' . implode(', ', $onlyLive) . ')' : '')
            . ($onlyCanonical !== [] ? ' (only in schema.sql: ' . implode(', ', $onlyCanonical) . ')' : '')
            . '. Reconcile the schema first; the copy would drop or invent columns.'
        );
    }
}

/**
 * @return list<string>
 */
function hubSyncRebuildCourses(PDO $db, string $canonicalTable, string $schemaSql): array
{
    $objects = $db->query("SELECT type, name, sql FROM sqlite_master
        WHERE tbl_name = 'courses' AND type IN ('index', 'trigger') AND sql IS NOT NULL
        ORDER BY type, name")->fetchAll(PDO::FETCH_ASSOC);
    $canonicalTriggers = parseTriggerDefinitions($schemaSql);
    $namesBefore = array_map(static fn (array $o): string => $o['type'] . ':' . $o['name'], $objects);

    $cols = implode(', ', array_map(static fn (string $c): string => '"' . $c . '"', hubSyncColumns($db, 'courses')));
    $fkWasOn = (int) $db->query('PRAGMA foreign_keys')->fetchColumn() === 1;
    $hasFts = false;
    $fromCanonical = 0;

    $db->exec('PRAGMA foreign_keys = OFF');
    $db->beginTransaction();
    try {
        $db->exec((string) preg_replace('/^CREATE TABLE courses\b/', 'CREATE TABLE courses_new', $canonicalTable, 1));
        $db->exec("INSERT INTO courses_new (rowid, {$cols}) SELECT rowid, {$cols} FROM courses");
        $db->exec('DROP TABLE courses');
        $db->exec('ALTER TABLE courses_new RENAME TO courses');

        foreach ($objects as $o) {
            if ($o['type'] === 'trigger' && isset($canonicalTriggers[$o['name']])) {
                $db->exec($canonicalTriggers[$o['name']]);
                $fromCanonical++;
            } else {
                $db->exec($o['sql']);
            }
        }

        $namesAfter = $db->query("SELECT type || ':' || name FROM sqlite_master
            WHERE tbl_name = 'courses' AND type IN ('index', 'trigger') AND sql IS NOT NULL
            ORDER BY type, name")->fetchAll(PDO::FETCH_COLUMN);
        if ($namesAfter !== $namesBefore) {
            throw new RuntimeException('Index/trigger set on courses changed during the rebuild: before ['
                . implode(', ', $namesBefore) . '] after [' . implode(', ', $namesAfter) . ']');
        }

        // Inside the transaction: if the search index can't be rebuilt, the
        // table rebuild rolls back with it and a re-run tries both again.
        $hasFts = $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'courses_fts'")->fetchColumn() !== false;
        if ($hasFts) {
            $db->exec("INSERT INTO courses_fts(courses_fts) VALUES('rebuild')");
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    } finally {
        $db->exec('PRAGMA foreign_keys = ' . ($fkWasOn ? 'ON' : 'OFF'));
    }

    $report = [sprintf(
        'Schema: rebuilt courses (hub_include_sync NOT NULL DEFAULT 1); rowids kept; recreated %d index(es) and %d trigger(s), %d from schema.sql.',
        count(array_filter($objects, static fn (array $o): bool => $o['type'] === 'index')),
        count(array_filter($objects, static fn (array $o): bool => $o['type'] === 'trigger')),
        $fromCanonical
    )];

    if ($hasFts) {
        $report[] = 'Rebuilt the courses_fts index.';
    }

    // Scoped: production carries unrelated FK orphans in other tables.
    $fkErrors = $db->query("PRAGMA foreign_key_check('courses')")->fetchAll();
    if ($fkErrors !== []) {
        $report[] = 'WARNING: PRAGMA foreign_key_check(courses) returned ' . count($fkErrors) . ' row(s) — they predate this migration; review separately.';
    }

    return $report;
}

// ── CLI entrypoint ──────────────────────────────────────────────────────────
if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0]) && realpath($_SERVER['argv'][0]) === realpath(__FILE__)) {
    enforceCliOnly();
    require_once __DIR__ . '/../includes/config.php';

    if (!is_file(DATABASE_PATH)) {
        fwrite(STDERR, 'Database not found: ' . DATABASE_PATH . "\n");
        exit(1);
    }
    $schema = file_get_contents(__DIR__ . '/../database/schema.sql');
    if ($schema === false) {
        fwrite(STDERR, "Could not read database/schema.sql\n");
        exit(1);
    }

    // db_connection.php registers the audit UDFs the courses triggers call.
    require_once __DIR__ . '/../includes/db_connection.php';
    /** @var PDO $db */
    // Name the migration as the actor so each course's audit history says why
    // its flag changed.
    $db->sqliteCreateFunction('audit_actor', static fn (): string => 'migrate_hub_include_sync_default', 0);

    $apply = in_array('--apply', $argv, true);
    echo $apply ? "Applying to " . DATABASE_PATH . "\n\n" : "DRY RUN against " . DATABASE_PATH . " — nothing will be written. Re-run with --apply.\n\n";

    try {
        foreach (runHubIncludeSyncDefaultMigration($db, $schema, HUB_INCLUDE_SYNC_KEEP_EXCLUDED, $apply) as $line) {
            echo "  {$line}\n";
        }
        echo $apply ? "\nMigration complete.\n" : "\nDry run complete.\n";
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
