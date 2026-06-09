<?php

require_once __DIR__ . '/../includes/runtime_guard.php';

/**
 * Migration: data-driven course models.
 *
 * Two idempotent parts:
 *   A. Create the `course_models` lookup table (+ index, seed, audit triggers)
 *      if absent. Seed is inserted before the triggers are created, so no audit
 *      UDFs are required to run this migration.
 *   B. Drop the legacy CHECK(course_model IN (...)) constraint from `courses` so
 *      models become fully data-driven. SQLite cannot drop a column constraint
 *      in place, so this rebuilds the table:
 *        1. CREATE courses_new from the canonical (no-CHECK) definition in
 *           database/schema.sql
 *        2. Copy rows PRESERVING rowid — courses_fts is an external-content FTS5
 *           table (content='courses'), so the rowids must stay stable
 *        3. DROP courses (drops its 6 triggers + 3 indexes), rename courses_new
 *        4. Recreate the 3 indexes and all 6 triggers (3 FTS + 3 audit) verbatim
 *           from schema.sql
 *        5. Rebuild the FTS index from the content table
 *
 * Run once:  php tools/migrate_course_models.php
 *
 * The core is exposed as runCourseModelsMigration() so it can be unit-tested
 * against a constructed old-schema database.
 */

/**
 * Extract a single SQL block from a schema string by regex, or throw.
 */
function courseModelsExtract(string $schema, string $pattern, string $label): string
{
    if (!preg_match($pattern, $schema, $m)) {
        throw new RuntimeException("Could not locate {$label} in schema.sql");
    }
    return $m[0];
}

/**
 * Apply the migration to an open PDO connection.
 *
 * @param string $schemaSql Contents of database/schema.sql (the canonical, no-CHECK definition)
 * @return string[] Human-readable progress notes
 */
function runCourseModelsMigration(PDO $db, string $schemaSql): array
{
    $report = [];

    // ── Part A: course_models lookup ────────────────────────────────────────
    $hasTable = (bool)$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='course_models'")->fetchColumn();
    if (!$hasTable) {
        $db->exec(<<<'SQL'
            CREATE TABLE course_models (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                description TEXT,
                badge_class TEXT,
                display_order INTEGER NOT NULL DEFAULT 0,
                is_active INTEGER NOT NULL DEFAULT 1 CHECK(is_active IN (0, 1)),
                is_public INTEGER NOT NULL DEFAULT 0 CHECK(is_public IN (0, 1)),
                enables_enrollment INTEGER NOT NULL DEFAULT 1 CHECK(enables_enrollment IN (0, 1)),
                enables_completion_tracking INTEGER NOT NULL DEFAULT 1 CHECK(enables_completion_tracking IN (0, 1)),
                enables_cohorts INTEGER NOT NULL DEFAULT 0 CHECK(enables_cohorts IN (0, 1)),
                default_completion_mode TEXT CHECK(default_completion_mode IN ('content', 'attendance', 'hybrid')),
                default_publish_target TEXT CHECK(default_publish_target IN ('private', 'public')),
                repo_template TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                updated_at TEXT
            )
            SQL);
        $db->exec("CREATE INDEX idx_course_models_active ON course_models(is_active, display_order)");
        // Seed BEFORE triggers exist, so no audit UDFs are needed here.
        $db->exec(<<<'SQL'
            INSERT INTO course_models
             (slug, name, description, badge_class, display_order, is_active,
              is_public, enables_enrollment, enables_completion_tracking, enables_cohorts,
              default_completion_mode, default_publish_target, repo_template) VALUES
             ('catalog',  'Catalog only',            'Catalog-tracked metadata; not delivered via the LMS.',                  'bg-secondary-subtle', 0, 1, 0, 0, 0, 0, NULL,         NULL,      NULL),
             ('simple',   'Simple / Self-paced',     'Self-paced content; the learner self-certifies completion.',            'bg-secondary-subtle', 1, 1, 0, 1, 1, 0, 'content',    'private', 'simple'),
             ('advanced', 'Advanced / Requirements', 'Self-paced with completion requirements (quiz, SCORM, or H5P).',        'bg-info-subtle',      2, 1, 0, 1, 1, 0, 'content',    'private', 'simple'),
             ('cohort',   'Cohort / Facilitated',    'Facilitated group learning; attendance-based completion.',              'bg-primary-subtle',   3, 1, 0, 1, 1, 1, 'attendance', 'private', 'cohort'),
             ('resource', 'Resource / Public',       'Public reference content; no authentication, enrollment, or tracking.', 'bg-warning-subtle',   4, 1, 1, 0, 0, 0, NULL,         'public',  'resource')
            SQL);
        foreach (['ins', 'upd', 'del'] as $kind) {
            $db->exec(courseModelsExtract($schemaSql, '/CREATE TRIGGER audit_course_models_' . $kind . '\b.*?\nEND;/s', "audit_course_models_{$kind}"));
        }
        $report[] = 'Created course_models (table, index, 5 seed rows, audit triggers).';
    } else {
        $report[] = 'course_models already present; left as-is.';
    }

    // ── Part B: drop the courses.course_model CHECK via table rebuild ────────
    $coursesSql = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='courses'")->fetchColumn();
    if (stripos($coursesSql, 'CHECK(course_model') === false) {
        $report[] = 'courses.course_model CHECK already absent; no rebuild needed.';
        return $report;
    }

    // Pull the canonical (no-CHECK) courses table + its triggers/indexes from schema.sql.
    $newTable = courseModelsExtract($schemaSql, '/CREATE TABLE courses \(.*?\n\);/s', 'CREATE TABLE courses');
    $newTable = preg_replace('/^CREATE TABLE courses\b/', 'CREATE TABLE courses_new', $newTable, 1);
    if (stripos($newTable, 'CHECK(course_model') !== false) {
        throw new RuntimeException('database/schema.sql still defines the course_model CHECK; update schema.sql first.');
    }

    $triggerNames = ['courses_fts_insert', 'courses_fts_update', 'courses_fts_delete', 'audit_courses_ins', 'audit_courses_upd', 'audit_courses_del'];
    $triggers = [];
    foreach ($triggerNames as $t) {
        $triggers[$t] = courseModelsExtract($schemaSql, '/CREATE TRIGGER ' . $t . '\b.*?\nEND;/s', $t);
    }
    $indexNames = ['idx_courses_topic_id', 'idx_courses_audience_id', 'idx_courses_delivery_method_id'];
    $indexes = [];
    foreach ($indexNames as $ix) {
        $indexes[$ix] = courseModelsExtract($schemaSql, '/CREATE INDEX ' . $ix . '\b[^;]*;/', $ix);
    }

    $db->exec('PRAGMA foreign_keys = OFF');
    $db->beginTransaction();
    $db->exec($newTable);

    // Copy every shared column, preserving rowid so courses_fts stays linked.
    $newCols = array_column($db->query("PRAGMA table_info(courses_new)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    $oldCols = array_column($db->query("PRAGMA table_info(courses)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    $shared = array_values(array_intersect($newCols, $oldCols));
    $colList = implode(', ', array_map(static fn($c) => '"' . $c . '"', $shared));
    $db->exec("INSERT INTO courses_new (rowid, {$colList}) SELECT rowid, {$colList} FROM courses");

    $db->exec('DROP TABLE courses');
    $db->exec('ALTER TABLE courses_new RENAME TO courses');

    foreach ($indexes as $sql) {
        $db->exec($sql);
    }
    foreach ($triggers as $sql) {
        $db->exec($sql);
    }

    $db->commit();
    $db->exec('PRAGMA foreign_keys = ON');

    // Resync the external-content FTS index from the rebuilt content table.
    $db->exec("INSERT INTO courses_fts(courses_fts) VALUES('rebuild')");

    $fkErrors = $db->query('PRAGMA foreign_key_check')->fetchAll();
    if ($fkErrors) {
        $report[] = 'WARNING: PRAGMA foreign_key_check returned ' . count($fkErrors) . ' row(s) — review before deploying.';
    }
    $report[] = 'Rebuilt courses without the course_model CHECK (rowids + FTS preserved).';
    return $report;
}

// ── CLI entrypoint ──────────────────────────────────────────────────────────
if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0]) && realpath($_SERVER['argv'][0]) === realpath(__FILE__)) {
    enforceCliOnly();
    require_once __DIR__ . '/../includes/config.php';

    $dbFile = DATABASE_PATH;
    if (!file_exists($dbFile)) {
        fwrite(STDERR, "Database not found at {$dbFile}\n");
        exit(1);
    }

    $db = new PDO("sqlite:{$dbFile}");
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    // Defensive: register the audit UDFs the recreated triggers reference, in
    // case any future write fires them during the run.
    $db->sqliteCreateFunction('audit_actor', static fn() => 'migration', 0);
    $db->sqliteCreateFunction('audit_ip', static fn() => 'cli', 0);
    $db->sqliteCreateFunction('audit_diff', static function (?string $o, ?string $n): ?string {
        return ($o === null || $n === null) ? null : ($o === $n ? null : json_encode(['old' => $o, 'new' => $n]));
    }, 2);

    $schema = file_get_contents(__DIR__ . '/../database/schema.sql');
    if ($schema === false) {
        fwrite(STDERR, "Could not read database/schema.sql\n");
        exit(1);
    }

    try {
        foreach (runCourseModelsMigration($db, $schema) as $line) {
            echo "  {$line}\n";
        }
        echo "\nMigration complete.\n";
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
