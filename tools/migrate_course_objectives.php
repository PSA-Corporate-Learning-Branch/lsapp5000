<?php

require_once __DIR__ . '/../includes/runtime_guard.php';

/**
 * Migration: Learning Outcomes taxonomy.
 *
 * Two idempotent parts, each built from the canonical database/schema.sql
 * definitions (extracted by regex so this file cannot drift out of sync):
 *   A. Create the `learning_outcomes` taxonomy (table + audit triggers).
 *      No seed — rows arrive via tools/import_course_objectives.php and the
 *      course.php outcome picker.
 *   B. Create the `courses_learning_outcomes` junction (+ index + audit
 *      triggers).
 *
 * Run once:  php tools/migrate_course_objectives.php
 *
 * The core is exposed as runCourseObjectivesMigration() for unit testing
 * against a constructed pre-migration database.
 */

/** Extract a single SQL block from a schema string by regex, or throw. */
function courseObjectivesExtract(string $schema, string $pattern, string $label): string
{
    if (!preg_match($pattern, $schema, $m)) {
        throw new RuntimeException("Could not locate {$label} in schema.sql");
    }
    return $m[0];
}

function courseObjectivesTableExists(PDO $db, string $name): bool
{
    $stmt = $db->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name = ?");
    $stmt->execute([$name]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Apply the migration to an open PDO connection.
 *
 * @param string $schemaSql Contents of database/schema.sql
 * @return string[] Human-readable progress notes
 */
function runCourseObjectivesMigration(PDO $db, string $schemaSql): array
{
    $report = [];

    // ── Part A: learning_outcomes ────────────────────────────────────────────
    if (!courseObjectivesTableExists($db, 'learning_outcomes')) {
        $db->exec(courseObjectivesExtract($schemaSql, '/CREATE TABLE learning_outcomes \(.*?\n\);/s', 'CREATE TABLE learning_outcomes'));
        $report[] = 'Created learning_outcomes.';
    } else {
        $report[] = 'learning_outcomes already present; left as-is.';
    }
    foreach (['ins', 'upd', 'del'] as $kind) {
        $db->exec("DROP TRIGGER IF EXISTS audit_learning_outcomes_{$kind}");
        $db->exec(courseObjectivesExtract($schemaSql, '/CREATE TRIGGER audit_learning_outcomes_' . $kind . '\b.*?\nEND;/s', "audit_learning_outcomes_{$kind}"));
    }

    // ── Part B: courses_learning_outcomes junction ───────────────────────────
    if (!courseObjectivesTableExists($db, 'courses_learning_outcomes')) {
        $db->exec(courseObjectivesExtract($schemaSql, '/CREATE TABLE courses_learning_outcomes \(.*?\n\);/s', 'CREATE TABLE courses_learning_outcomes'));
        $report[] = 'Created courses_learning_outcomes.';
    } else {
        $report[] = 'courses_learning_outcomes already present; left as-is.';
    }
    $db->exec('CREATE INDEX IF NOT EXISTS idx_courses_learning_outcomes_outcome ON courses_learning_outcomes(learning_outcome_id)');
    foreach (['ins', 'del'] as $kind) {
        $db->exec("DROP TRIGGER IF EXISTS audit_courses_learning_outcomes_{$kind}");
        $db->exec(courseObjectivesExtract($schemaSql, '/CREATE TRIGGER audit_courses_learning_outcomes_' . $kind . '\b.*?\nEND;/s', "audit_courses_learning_outcomes_{$kind}"));
    }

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
    // case any write fires them during the run.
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
        foreach (runCourseObjectivesMigration($db, $schema) as $line) {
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
