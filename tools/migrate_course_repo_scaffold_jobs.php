<?php

require_once __DIR__ . '/../includes/runtime_guard.php';

/**
 * Migration: extend course_repo_conversion_jobs for repo scaffolding (Phase B).
 *
 * The async harness for "convert a legacy folder into a repo" is reused, by a
 * single worker, to also "create a new repo from a course-model template". Two
 * schema changes are needed on the existing queue table:
 *
 *   1. add a `job_type` discriminator (`convert` | `scaffold`, default convert)
 *   2. widen the `status` CHECK to allow `awaiting_approval` — the parked state
 *      for a requester's deferred opt-in until an admin approves it.
 *
 * SQLite cannot alter a column CHECK in place, and adding a column does not
 * change the CHECK, so the change is a table rebuild from the canonical
 * (no-CHECK-drift) definition in database/schema.sql. The table carries NO
 * audit triggers (by design — see spec T4), so only its two indexes need
 * recreating; existing rows (and their ids) are preserved.
 *
 * Run once:  php tools/migrate_course_repo_scaffold_jobs.php
 *
 * The core is exposed as runCourseRepoScaffoldJobsMigration() so it can be
 * unit-tested against a constructed old-schema database. The CLI entrypoint
 * additionally seeds the scaffold notification email templates, which an
 * already-migrated production DB will not otherwise receive.
 */

/**
 * Extract a single SQL block from a schema string by regex, or throw.
 */
function scaffoldJobsExtract(string $schema, string $pattern, string $label): string
{
    if (!preg_match($pattern, $schema, $m)) {
        throw new RuntimeException("Could not locate {$label} in schema.sql");
    }
    return $m[0];
}

/**
 * Apply the table extension to an open PDO connection.
 *
 * @param string $schemaSql Contents of database/schema.sql (the canonical definition)
 * @return string[] Human-readable progress notes
 */
function runCourseRepoScaffoldJobsMigration(PDO $db, string $schemaSql): array
{
    $report = [];

    // The base queue table is owned by tools/migrate_course_repo_conversions.php.
    // If it is absent the DB predates the conversion feature entirely; create it
    // there first so the scheduler task and convert templates are also seeded.
    $tableSql = (string)($db->query(
        "SELECT sql FROM sqlite_master WHERE type='table' AND name='course_repo_conversion_jobs'"
    )->fetchColumn() ?: '');
    if ($tableSql === '') {
        throw new RuntimeException(
            'course_repo_conversion_jobs is missing. Run tools/migrate_course_repo_conversions.php first.'
        );
    }

    $cols = array_column(
        $db->query("PRAGMA table_info(course_repo_conversion_jobs)")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
    $hasJobType = in_array('job_type', $cols, true);
    $allowsAwaiting = stripos($tableSql, 'awaiting_approval') !== false;

    if ($hasJobType && $allowsAwaiting) {
        $report[] = 'course_repo_conversion_jobs already extended (job_type + awaiting_approval); left as-is.';
        return $report;
    }

    // Pull the canonical table definition (which carries job_type + the widened
    // status CHECK) and rebuild under a temp name.
    $newTable = scaffoldJobsExtract(
        $schemaSql,
        '/CREATE TABLE IF NOT EXISTS course_repo_conversion_jobs \(.*?\n\);/s',
        'CREATE TABLE course_repo_conversion_jobs'
    );
    $newTable = preg_replace(
        '/CREATE TABLE IF NOT EXISTS course_repo_conversion_jobs\b/',
        'CREATE TABLE course_repo_conversion_jobs_new',
        $newTable,
        1
    );
    if (stripos((string)$newTable, 'job_type') === false || stripos((string)$newTable, 'awaiting_approval') === false) {
        throw new RuntimeException(
            'database/schema.sql does not yet define job_type / awaiting_approval on course_repo_conversion_jobs; update schema.sql first.'
        );
    }

    $db->beginTransaction();
    $db->exec((string)$newTable);

    // Copy every shared column (old table lacks job_type; the rebuilt table
    // supplies its 'convert' default), preserving ids.
    $newCols = array_column($db->query("PRAGMA table_info(course_repo_conversion_jobs_new)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    $oldCols = array_column($db->query("PRAGMA table_info(course_repo_conversion_jobs)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    $shared = array_values(array_intersect($newCols, $oldCols));
    $colList = implode(', ', array_map(static fn($c) => '"' . $c . '"', $shared));
    $db->exec("INSERT INTO course_repo_conversion_jobs_new ({$colList}) SELECT {$colList} FROM course_repo_conversion_jobs");

    $db->exec('DROP TABLE course_repo_conversion_jobs');
    $db->exec('ALTER TABLE course_repo_conversion_jobs_new RENAME TO course_repo_conversion_jobs');

    $db->exec("CREATE INDEX IF NOT EXISTS idx_course_repo_conversion_jobs_status ON course_repo_conversion_jobs(status)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_course_repo_conversion_jobs_course ON course_repo_conversion_jobs(course_id)");

    $db->commit();

    $report[] = 'Rebuilt course_repo_conversion_jobs with job_type + awaiting_approval (rows + ids preserved).';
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
    // email_templates carries audit triggers; register the UDFs so the seed
    // INSERTs below don't fail with "no such function".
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
        foreach (runCourseRepoScaffoldJobsMigration($db, $schema) as $line) {
            echo "  {$line}\n";
        }

        // Seed the scaffold notification templates (no-op if already present).
        // body_html/body_text are editable in-app, so the canonical copy lives in
        // schema.sql; here we just ensure the rows exist on an established DB.
        $tpl = $db->prepare(
            "INSERT OR IGNORE INTO email_templates
                (slug, event_trigger, name, description, subject, body_html, body_text, recipient_type, from_email)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'submitter', 'Corporate.Learning.NoReply@gov.bc.ca')"
        );
        $tpl->execute([
            'course-repo-scaffolded', 'course.repo.scaffolded', 'Course Repo Scaffold — Complete',
            'Notifies the person who requested a new course repository that it was created and seeded with a starter template.',
            'Your course repository “{{repo_name}}” is ready',
            '<h2>Your course repository is ready</h2><p>A new GitHub repository for <strong>{{course_name}}</strong> has been created and seeded with the starter template for its course model.</p><p><strong>Repository:</strong> <a href="{{repo_url}}">{{repo_url}}</a></p><p>The course is now linked to it — add content and publish it as a course site from the course page.</p><p><a href="{{course_url}}">Open the course</a></p>',
            "Your course repository is ready\n\nA new GitHub repository for {{course_name}} has been created and seeded with the starter template for its course model.\n\nRepository: {{repo_url}}\n\nThe course is now linked to it — add content and publish it from the course page.\n\nOpen the course: {{course_url}}",
        ]);
        $tpl->execute([
            'course-repo-scaffold-failed', 'course.repo.scaffold_failed', 'Course Repo Scaffold — Failed',
            'Notifies the person who requested a new course repository that creation did not complete.',
            'Course repository creation failed: {{repo_name}}',
            '<h2>Course repository creation failed</h2><p>Creating the repository <code>{{repo_name}}</code> for <strong>{{course_name}}</strong> did not complete.</p><p><strong>Reason:</strong> {{error_message}}</p><p>You can retry from the course page.</p><p><a href="{{course_url}}">Open the course</a></p>',
            "Course repository creation failed\n\nCreating the repository {{repo_name}} for {{course_name}} did not complete.\n\nReason: {{error_message}}\n\nYou can retry from the course page: {{course_url}}",
        ]);
        echo "  Seeded course.repo.scaffolded / scaffold_failed email templates (if absent).\n";

        echo "\nMigration complete.\n";
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
