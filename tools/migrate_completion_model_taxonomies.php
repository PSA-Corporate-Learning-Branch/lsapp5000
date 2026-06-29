<?php

require_once __DIR__ . '/../includes/runtime_guard.php';

/**
 * Migration: rename course_models -> completion_models, and add the
 * hosting_platforms + course_technologies taxonomies (retiring courses.is_moodle).
 *
 * Five idempotent parts:
 *   A. Rename the `course_models` lookup table to `completion_models` (index +
 *      audit triggers rebuilt). If neither table exists, create completion_models
 *      from the canonical schema.sql definition.
 *   B. Create the `hosting_platforms` taxonomy (table, index, seed, audit triggers).
 *   C. Create the `course_technologies` taxonomy (table, index, seed, audit triggers).
 *   D. Rebuild `courses` to: rename course_model -> completion_model, add
 *      hosting_platform (porting is_moodle = 1 -> 'moodle'), and drop is_moodle.
 *      SQLite cannot rename/drop columns referenced by triggers in place, so this
 *      rebuilds the table:
 *        1. CREATE courses_new from the canonical definition in database/schema.sql
 *        2. Copy rows PRESERVING rowid (courses_fts is external-content FTS5), mapping
 *           course_model -> completion_model and is_moodle=1 -> hosting_platform='moodle'
 *        3. DROP courses, rename courses_new, recreate indexes + triggers from schema.sql
 *        4. Rebuild the FTS index
 *   E. Create the `courses_course_technologies` junction (+ index + audit triggers).
 *
 * Run once:  php tools/migrate_completion_model_taxonomies.php
 *
 * The core is exposed as runCompletionModelTaxonomiesMigration() for unit testing
 * against a constructed pre-migration database.
 */

/** Extract a single SQL block from a schema string by regex, or throw. */
function completionTaxExtract(string $schema, string $pattern, string $label): string
{
    if (!preg_match($pattern, $schema, $m)) {
        throw new RuntimeException("Could not locate {$label} in schema.sql");
    }
    return $m[0];
}

/** @return string[] column names of $table */
function completionTaxColumns(PDO $db, string $table): array
{
    return array_column($db->query("PRAGMA table_info(" . $table . ")")->fetchAll(PDO::FETCH_ASSOC), 'name');
}

function completionTaxTableExists(PDO $db, string $name): bool
{
    $stmt = $db->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name = ?");
    $stmt->execute([$name]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Apply the migration to an open PDO connection.
 *
 * @param string $schemaSql Contents of database/schema.sql (the canonical, post-rename definition)
 * @return string[] Human-readable progress notes
 */
function runCompletionModelTaxonomiesMigration(PDO $db, string $schemaSql): array
{
    $report = [];

    // ── Part A: course_models -> completion_models ──────────────────────────
    $hasOldModels = completionTaxTableExists($db, 'course_models');
    $hasNewModels = completionTaxTableExists($db, 'completion_models');
    if ($hasNewModels) {
        $report[] = 'completion_models already present; left as-is.';
    } elseif ($hasOldModels) {
        foreach (['ins', 'upd', 'del'] as $kind) {
            $db->exec("DROP TRIGGER IF EXISTS audit_course_models_{$kind}");
        }
        $db->exec('ALTER TABLE course_models RENAME TO completion_models');
        $db->exec('DROP INDEX IF EXISTS idx_course_models_active');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_completion_models_active ON completion_models(is_active, display_order)');
        foreach (['ins', 'upd', 'del'] as $kind) {
            $db->exec(completionTaxExtract($schemaSql, '/CREATE TRIGGER audit_completion_models_' . $kind . '\b.*?\nEND;/s', "audit_completion_models_{$kind}"));
        }
        // Repurpose the former 'catalog' default into 'undefined' (completion model not yet defined).
        $db->exec("UPDATE completion_models SET slug = 'undefined', name = 'Undefined', description = 'This course has not had its completion model defined.' WHERE slug = 'catalog' AND NOT EXISTS (SELECT 1 FROM completion_models cm WHERE cm.slug = 'undefined')");
        $report[] = 'Renamed course_models -> completion_models (index + audit triggers rebuilt; catalog default repurposed to undefined).';
    } else {
        // Neither exists: build completion_models from the canonical schema.
        $db->exec(completionTaxExtract($schemaSql, '/CREATE TABLE completion_models \(.*?\n\);/s', 'CREATE TABLE completion_models'));
        $db->exec(completionTaxExtract($schemaSql, '/CREATE INDEX idx_completion_models_active\b[^;]*;/', 'idx_completion_models_active'));
        // Match the whole multi-row INSERT up to its terminating ');' — NOT the
        // first bare ';' (seed descriptions contain semicolons, e.g. "Self-paced
        // content; the learner self-certifies completion.").
        $db->exec(completionTaxExtract($schemaSql, '/INSERT INTO completion_models\b.*?\);/s', 'completion_models seed'));
        foreach (['ins', 'upd', 'del'] as $kind) {
            $db->exec(completionTaxExtract($schemaSql, '/CREATE TRIGGER audit_completion_models_' . $kind . '\b.*?\nEND;/s', "audit_completion_models_{$kind}"));
        }
        $report[] = 'Created completion_models (was absent).';
    }

    // ── Part B: hosting_platforms taxonomy ──────────────────────────────────
    if (!completionTaxTableExists($db, 'hosting_platforms')) {
        $db->exec(<<<'SQL'
            CREATE TABLE hosting_platforms (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                description TEXT,
                badge_class TEXT,
                display_order INTEGER NOT NULL DEFAULT 0,
                is_active INTEGER NOT NULL DEFAULT 1 CHECK(is_active IN (0, 1)),
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                updated_at TEXT
            )
            SQL);
        $db->exec('CREATE INDEX idx_hosting_platforms_active ON hosting_platforms(is_active, display_order)');
        $db->exec(<<<'SQL'
            INSERT INTO hosting_platforms (slug, name, description, badge_class, display_order) VALUES
             ('moodle',       'Moodle',             'Hosted in Moodle (registration via the PSA Learning System / ELM).', 'bg-primary-subtle',   0),
             ('website',      'Standalone website', 'Served as a standalone website outside any LMS.',                    'bg-secondary-subtle', 1),
             ('github-pages', 'GitHub Pages',       'Published as a static site via GitHub Pages.',                       'bg-info-subtle',      2)
            SQL);
        foreach (['ins', 'upd', 'del'] as $kind) {
            $db->exec(completionTaxExtract($schemaSql, '/CREATE TRIGGER audit_hosting_platforms_' . $kind . '\b.*?\nEND;/s', "audit_hosting_platforms_{$kind}"));
        }
        $report[] = 'Created hosting_platforms (table, index, 3 seed rows, audit triggers).';
    } else {
        $report[] = 'hosting_platforms already present; left as-is.';
    }

    // ── Part C: course_technologies taxonomy ────────────────────────────────
    if (!completionTaxTableExists($db, 'course_technologies')) {
        $db->exec(<<<'SQL'
            CREATE TABLE course_technologies (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                slug TEXT NOT NULL UNIQUE,
                name TEXT NOT NULL,
                description TEXT,
                badge_class TEXT,
                display_order INTEGER NOT NULL DEFAULT 0,
                is_active INTEGER NOT NULL DEFAULT 1 CHECK(is_active IN (0, 1)),
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                updated_at TEXT
            )
            SQL);
        $db->exec('CREATE INDEX idx_course_technologies_active ON course_technologies(is_active, display_order)');
        $db->exec(<<<'SQL'
            INSERT INTO course_technologies (slug, name, description, badge_class, display_order) VALUES
             ('h5p',       'H5P',                  'Interactive HTML5 content (reports completion via xAPI).', 'bg-info-subtle',      0),
             ('storyline', 'Articulate Storyline', 'Articulate Storyline-authored content.',                  'bg-secondary-subtle', 1),
             ('rise',      'Articulate Rise',      'Articulate Rise-authored content.',                        'bg-secondary-subtle', 2),
             ('scorm',     'SCORM package',        'Content packaged to the SCORM standard.',                  'bg-primary-subtle',   3),
             ('custom-js', 'Custom JavaScript',    'Bespoke JavaScript-driven content.',                       'bg-warning-subtle',   4)
            SQL);
        foreach (['ins', 'upd', 'del'] as $kind) {
            $db->exec(completionTaxExtract($schemaSql, '/CREATE TRIGGER audit_course_technologies_' . $kind . '\b.*?\nEND;/s', "audit_course_technologies_{$kind}"));
        }
        $report[] = 'Created course_technologies (table, index, 5 seed rows, audit triggers).';
    } else {
        $report[] = 'course_technologies already present; left as-is.';
    }

    // ── Part D: rebuild courses (rename course_model, add hosting_platform, drop is_moodle) ──
    $oldCols = completionTaxColumns($db, 'courses');
    $hasOldModel = in_array('course_model', $oldCols, true);
    $hasOldMoodle = in_array('is_moodle', $oldCols, true);
    $hasScalarHosting = in_array('hosting_platform', $oldCols, true); // a prior single-select run of this migration

    // Capture each course's hosting platform(s) BEFORE the rebuild drops the
    // source columns, so Part F can populate the courses_hosting_platforms
    // junction. Sources: the legacy is_moodle flag (=1 -> 'moodle') and/or a
    // scalar hosting_platform column left by an earlier single-select run.
    $hostingMap = []; // course_id => string[] of hosting-platform slugs
    if ($hasOldMoodle || $hasScalarHosting) {
        $parts = ['course_id'];
        if ($hasOldMoodle) {
            $parts[] = "CASE WHEN is_moodle = 1 THEN 'moodle' END AS hp_moodle";
        }
        if ($hasScalarHosting) {
            $parts[] = 'hosting_platform AS hp_scalar';
        }
        foreach ($db->query('SELECT ' . implode(', ', $parts) . ' FROM courses')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $slugs = [];
            if (!empty($r['hp_moodle'])) {
                $slugs[] = (string)$r['hp_moodle'];
            }
            if (!empty($r['hp_scalar'])) {
                $slugs[] = (string)$r['hp_scalar'];
            }
            if ($slugs) {
                $hostingMap[(string)$r['course_id']] = array_values(array_unique($slugs));
            }
        }
    }

    if (!$hasOldModel && !$hasOldMoodle && !$hasScalarHosting) {
        $report[] = 'courses already migrated (no course_model / is_moodle / scalar hosting_platform); no rebuild needed.';
    } else {
        $newTable = completionTaxExtract($schemaSql, '/CREATE TABLE courses \(.*?\n\);/s', 'CREATE TABLE courses');
        $newTable = preg_replace('/^CREATE TABLE courses\b/', 'CREATE TABLE courses_new', $newTable, 1);
        // Match column DEFINITIONS (line-start), not mentions inside comments.
        if (preg_match('/^\s*is_moodle\s/m', $newTable) || preg_match('/^\s*course_model\s/m', $newTable)) {
            throw new RuntimeException('database/schema.sql still defines is_moodle/course_model columns on courses; update schema.sql first.');
        }
        if (!preg_match('/^\s*completion_model\s/m', $newTable) || preg_match('/^\s*hosting_platform\s/m', $newTable)) {
            throw new RuntimeException('database/schema.sql courses must define completion_model and must NOT define a hosting_platform column (hosting is now the courses_hosting_platforms junction); update schema.sql first.');
        }

        $triggerNames = ['courses_fts_insert', 'courses_fts_update', 'courses_fts_delete', 'audit_courses_ins', 'audit_courses_upd', 'audit_courses_del'];
        $triggers = [];
        foreach ($triggerNames as $t) {
            $triggers[$t] = completionTaxExtract($schemaSql, '/CREATE TRIGGER ' . $t . '\b.*?\nEND;/s', $t);
        }
        $indexNames = ['idx_courses_topic_id', 'idx_courses_audience_id', 'idx_courses_delivery_method_id'];
        $indexes = [];
        foreach ($indexNames as $ix) {
            $indexes[$ix] = completionTaxExtract($schemaSql, '/CREATE INDEX ' . $ix . '\b[^;]*;/', $ix);
        }

        $db->exec('PRAGMA foreign_keys = OFF');
        $db->beginTransaction();
        $db->exec($newTable);

        // Columns common to both tables (excludes course_model/is_moodle which are old-only
        // and completion_model/hosting_platform which are new-only) — copied verbatim.
        $newCols = completionTaxColumns($db, 'courses_new');
        $shared = array_values(array_intersect($newCols, $oldCols));
        $sharedList = implode(', ', array_map(static fn($c) => '"' . $c . '"', $shared));

        // Map the renamed/retired columns into the new table.
        $insertCols = $sharedList;
        $selectCols = $sharedList;
        if ($hasOldModel) {
            // The former 'catalog' default (and any NULL/blank) becomes 'undefined'
            // (completion model not yet defined).
            $insertCols .= ', "completion_model"';
            $selectCols .= ", CASE WHEN course_model IS NULL OR course_model = '' OR course_model = 'catalog' THEN 'undefined' ELSE course_model END";
        }
        $db->exec("INSERT INTO courses_new (rowid, {$insertCols}) SELECT rowid, {$selectCols} FROM courses");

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
        $report[] = 'Rebuilt courses: course_model -> completion_model, dropped is_moodle' . ($hasScalarHosting ? ' and the scalar hosting_platform column' : '') . ' (rowids + FTS preserved).';
    }

    // ── Part E: courses_course_technologies junction ────────────────────────
    if (!completionTaxTableExists($db, 'courses_course_technologies')) {
        $db->exec(<<<'SQL'
            CREATE TABLE courses_course_technologies (
                course_id TEXT NOT NULL,
                course_technology_id INTEGER NOT NULL,
                PRIMARY KEY (course_id, course_technology_id),
                FOREIGN KEY (course_id) REFERENCES courses(course_id) ON DELETE CASCADE,
                FOREIGN KEY (course_technology_id) REFERENCES course_technologies(id) ON DELETE CASCADE
            )
            SQL);
        $db->exec('CREATE INDEX idx_courses_course_technologies_tech ON courses_course_technologies(course_technology_id)');
        foreach (['ins', 'del'] as $kind) {
            $db->exec(completionTaxExtract($schemaSql, '/CREATE TRIGGER audit_courses_course_technologies_' . $kind . '\b.*?\nEND;/s', "audit_courses_course_technologies_{$kind}"));
        }
        $report[] = 'Created courses_course_technologies junction (table, index, audit triggers).';
    } else {
        $report[] = 'courses_course_technologies already present; left as-is.';
    }

    // ── Part F: courses_hosting_platforms junction (multi-select) ────────────
    if (!completionTaxTableExists($db, 'courses_hosting_platforms')) {
        $db->exec(<<<'SQL'
            CREATE TABLE courses_hosting_platforms (
                course_id TEXT NOT NULL,
                hosting_platform_id INTEGER NOT NULL,
                PRIMARY KEY (course_id, hosting_platform_id),
                FOREIGN KEY (course_id) REFERENCES courses(course_id) ON DELETE CASCADE,
                FOREIGN KEY (hosting_platform_id) REFERENCES hosting_platforms(id) ON DELETE CASCADE
            )
            SQL);
        $db->exec('CREATE INDEX idx_courses_hosting_platforms_platform ON courses_hosting_platforms(hosting_platform_id)');
        foreach (['ins', 'del'] as $kind) {
            $db->exec(completionTaxExtract($schemaSql, '/CREATE TRIGGER audit_courses_hosting_platforms_' . $kind . '\b.*?\nEND;/s', "audit_courses_hosting_platforms_{$kind}"));
        }

        // Port the hosting platform(s) captured before the rebuild (slug -> id).
        $slugToId = [];
        foreach ($db->query('SELECT id, slug FROM hosting_platforms')->fetchAll(PDO::FETCH_ASSOC) as $hp) {
            $slugToId[(string)$hp['slug']] = (int)$hp['id'];
        }
        $ins = $db->prepare('INSERT OR IGNORE INTO courses_hosting_platforms (course_id, hosting_platform_id) VALUES (?, ?)');
        $portedLinks = 0;
        foreach ($hostingMap as $courseId => $slugs) {
            foreach ($slugs as $slug) {
                if (isset($slugToId[$slug])) {
                    $ins->execute([$courseId, $slugToId[$slug]]);
                    $portedLinks += $ins->rowCount() > 0 ? 1 : 0;
                }
            }
        }
        $report[] = "Created courses_hosting_platforms junction (table, index, audit triggers); ported {$portedLinks} hosting link(s).";
    } else {
        $report[] = 'courses_hosting_platforms already present; left as-is.';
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
        foreach (runCompletionModelTaxonomiesMigration($db, $schema) as $line) {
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
