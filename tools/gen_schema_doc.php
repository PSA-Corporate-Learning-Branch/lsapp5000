<?php

/**
 * gen_schema_doc.php — regenerate docs/reference/schema.md from the canonical schema.
 *
 * The schema reference used to be hand-maintained and drifted badly (it still
 * described the pre-#83 PascalCase tables and phantom API tables). This tool
 * builds a fresh in-memory database from database/schema.sql — exactly what a
 * clean install gets — and introspects it via PRAGMA so the doc cannot rot.
 *
 * Re-run after any schema change:
 *   php tools/gen_schema_doc.php            # writes docs/reference/schema.md
 *   php tools/gen_schema_doc.php --stdout   # print instead of writing
 *
 * Secondary databases (newsletters, content_inventory, surveys) have no single
 * canonical .sql file — they are built by migration scripts — so they are
 * introspected from the live storage/*.db files when present and labelled as
 * such.
 */

require_once __DIR__ . '/../includes/runtime_guard.php';

$root = dirname(__DIR__);
$schemaPath = $root . '/database/schema.sql';
$outPath = $root . '/docs/reference/schema.md';
$toStdout = in_array('--stdout', $argv, true);

if (!is_readable($schemaPath)) {
    fwrite(STDERR, "Cannot read schema file: $schemaPath\n");
    exit(1);
}

/**
 * Logical grouping for the main-database tables. Anything not listed falls into
 * "Other tables" automatically, so a newly added table is never silently
 * omitted — it just lands in Other until someone slots it into a group here.
 *
 * @var array<string, string[]>
 */
$GROUPS = [
    'Core' => [
        'people', 'venues', 'courses', 'classes', 'courses_people', 'classes_people',
        'courses_notes', 'courses_links', 'classes_notes',
    ],
    'Taxonomies' => [
        'topics', 'audiences', 'delivery_methods', 'link_types', 'relationship_types',
        'completion_models', 'hosting_platforms', 'course_technologies', 'learning_outcomes',
        'courses_hosting_platforms', 'courses_course_technologies', 'courses_learning_outcomes',
        'courses_related_courses', 'ministries',
    ],
    'Partners & platforms' => [
        'partners', 'partner_aliases', 'partner_contacts', 'platforms',
        'development_partners', 'courses_development_partners',
    ],
    'Teams & functions' => [
        'teams', 'functions', 'functions_people', 'functions_teams',
        'course_team_roles',
    ],
    'Change requests' => [
        'courses_changes', 'courses_changes_categories', 'courses_changes_comments',
        'courses_changes_timeline', 'courses_changes_links', 'courses_changes_files',
        'classes_changes',
    ],
    'Footer links' => ['link_categories', 'links'],
    'Access, settings & tokens' => [
        'access_requests', 'app_settings', 'calendar_tokens',
    ],
    'Sync & audit' => ['sync_runs', 'course_changes', 'audit_log'],
    'Email & notifications' => [
        'email_templates', 'email_log', 'email_queue', 'notification_digest_items',
    ],
    'Page feedback' => [
        'page_feedback_threads', 'page_feedback_comments', 'page_feedback_comment_mentions',
        'page_feedback_attachments', 'page_feedback_relationships', 'page_feedback_sync_runs',
    ],
    'Scheduling' => [
        'scheduling_terms', 'scheduling_classes', 'scheduling_assignments',
        'course_scheduling_config', 'scheduling_frequencies', 'course_scheduling_notes',
    ],
    'Leave calendar' => ['leave_types', 'leave_entries', 'holiday_calendar'],
    'Learner tracking' => [
        'learners', 'enrollments', 'completions', 'cohorts', 'cohort_sessions',
        'cohort_enrollments', 'session_attendance', 'cohort_completions', 'scorm_data',
        'facilitators', 'sessions',
    ],
    'GitHub repo index' => [
        'github_repos', 'repo_files', 'repo_links', 'repo_index_runs',
    ],
    'Documentation & tasks' => [
        'github_docs', 'documentation_write_limits', 'scheduled_tasks',
        'course_repo_conversion_jobs',
    ],
    'Other domains' => ['resource_reviews', 'saved_queries'],
];

/**
 * Extract balanced-paren CHECK(...) clauses from a CREATE TABLE statement.
 *
 * @return string[] Each returned string is the full `CHECK(...)` text.
 */
function extractChecks(string $ddl): array
{
    $out = [];
    $len = strlen($ddl);
    $pos = 0;
    while (($hit = stripos($ddl, 'CHECK', $pos)) !== false) {
        // Skip to the opening paren, tolerating whitespace.
        $i = $hit + 5;
        while ($i < $len && ctype_space($ddl[$i])) {
            $i++;
        }
        if ($i >= $len || $ddl[$i] !== '(') {
            $pos = $hit + 5;
            continue;
        }
        $depth = 0;
        $start = $i;
        for (; $i < $len; $i++) {
            if ($ddl[$i] === '(') {
                $depth++;
            } elseif ($ddl[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    $i++;
                    break;
                }
            }
        }
        $clause = substr($ddl, $start, $i - $start);
        $out[] = 'CHECK' . preg_replace('/\s+/', ' ', $clause);
        $pos = $i;
    }
    return $out;
}

/** Format a default value for display. */
function fmtDefault(?string $v): string
{
    if ($v === null) {
        return '';
    }
    return preg_replace('/\s+/', ' ', trim($v));
}

/**
 * Introspect one PDO connection into a table => info structure.
 *
 * @return array<string, array{columns: list<array{name:string,type:string,notnull:int,dflt:?string,pk:int}>, fks: list<array{from:string,table:string,to:string}>, checks: string[], indexes: list<array{name:string,sql:string}>, kind:string}>
 */
function introspect(PDO $db): array
{
    $master = $db->query(
        "SELECT name, type, sql FROM sqlite_master
         WHERE type IN ('table','view') AND name NOT LIKE 'sqlite_%'
         ORDER BY name"
    )->fetchAll(PDO::FETCH_ASSOC);

    // FTS5 virtual tables spawn shadow tables (_data/_idx/_docsize/_config/_content).
    // Collect the real virtual-table names so we can drop their shadows.
    $ftsNames = [];
    foreach ($master as $m) {
        if ($m['sql'] && stripos($m['sql'], 'USING fts5') !== false) {
            $ftsNames[$m['name']] = true;
        }
    }
    $isShadow = static function (string $name) use ($ftsNames): bool {
        foreach (array_keys($ftsNames) as $fts) {
            if (preg_match('/^' . preg_quote($fts, '/') . '_(data|idx|docsize|config|content)$/', $name)) {
                return true;
            }
        }
        return false;
    };

    $result = [];
    foreach ($master as $m) {
        $name = $m['name'];
        if ($isShadow($name)) {
            continue;
        }
        $isFts = isset($ftsNames[$name]);
        $isView = $m['type'] === 'view';

        $columns = [];
        // PRAGMA needs a bare identifier, not a bound/quoted string.
        $safe = '"' . str_replace('"', '""', $name) . '"';
        if (!$isFts) {
            foreach ($db->query("PRAGMA table_info($safe)") as $c) {
                $columns[] = [
                    'name' => $c['name'],
                    'type' => $c['type'] !== '' ? $c['type'] : '—',
                    'notnull' => (int) $c['notnull'],
                    'dflt' => $c['dflt_value'],
                    'pk' => (int) $c['pk'],
                ];
            }
        }

        $fks = [];
        if (!$isFts && !$isView) {
            foreach ($db->query("PRAGMA foreign_key_list($safe)") as $fk) {
                $fks[] = ['from' => $fk['from'], 'table' => $fk['table'], 'to' => $fk['to']];
            }
        }

        $indexes = [];
        $ix = $db->prepare(
            "SELECT name, sql FROM sqlite_master
             WHERE type='index' AND tbl_name = ? AND sql IS NOT NULL ORDER BY name"
        );
        $ix->execute([$name]);
        foreach ($ix->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $indexes[] = ['name' => $row['name'], 'sql' => preg_replace('/\s+/', ' ', $row['sql'])];
        }

        $result[$name] = [
            'columns' => $columns,
            'fks' => $fks,
            'checks' => $m['sql'] ? extractChecks($m['sql']) : [],
            'indexes' => $indexes,
            'kind' => $isFts ? 'fts' : ($isView ? 'view' : 'table'),
        ];
    }
    return $result;
}

/** Render one table's markdown block. */
function renderTable(string $name, array $info): string
{
    $fkByCol = [];
    foreach ($info['fks'] as $fk) {
        $fkByCol[$fk['from']][] = "{$fk['table']}({$fk['to']})";
    }

    $md = "### `$name`\n\n";
    $md .= "| Column | Type | Null | Default | Key |\n|---|---|---|---|---|\n";
    foreach ($info['columns'] as $c) {
        $keyBits = [];
        if ($c['pk']) {
            $keyBits[] = 'PK';
        }
        if (isset($fkByCol[$c['name']])) {
            $keyBits[] = '→ ' . implode(', ', $fkByCol[$c['name']]);
        }
        $md .= sprintf(
            "| `%s` | %s | %s | %s | %s |\n",
            $c['name'],
            $c['type'],
            $c['notnull'] ? 'NOT NULL' : '',
            $c['dflt'] !== null ? '`' . fmtDefault($c['dflt']) . '`' : '',
            implode(' ', $keyBits)
        );
    }

    if ($info['checks']) {
        $md .= "\n**Constraints:**\n";
        foreach ($info['checks'] as $chk) {
            $md .= "- `$chk`\n";
        }
    }

    if ($info['indexes']) {
        $md .= "\n**Indexes:** ";
        $md .= implode(', ', array_map(fn($ix) => "`{$ix['name']}`", $info['indexes'])) . "\n";
    }

    return $md . "\n";
}

// --- Build the canonical main database in memory. -------------------------
$mainDb = new PDO('sqlite::memory:');
$mainDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$mainDb->exec('PRAGMA foreign_keys = OFF;');
// Seed statements can fire audit triggers already declared earlier in the schema.
$mainDb->sqliteCreateFunction('audit_actor', static fn () => 'schema-doc', 0);
$mainDb->sqliteCreateFunction('audit_ip', static fn () => 'cli', 0);
$mainDb->sqliteCreateFunction('audit_diff', static fn ($old, $new) => null, 2);
$mainDb->exec(file_get_contents($schemaPath));
$main = introspect($mainDb);

// Separate FTS/view tables from ordinary ones.
$ftsTables = array_keys(array_filter($main, fn($i) => $i['kind'] === 'fts'));
$viewTables = array_keys(array_filter($main, fn($i) => $i['kind'] === 'view'));
$plain = array_filter($main, fn($i) => $i['kind'] === 'table');

// Assign every plain table to a group; unlisted tables fall into "Other tables".
$assigned = [];
foreach ($GROUPS as $g => $names) {
    foreach ($names as $n) {
        if (isset($plain[$n])) {
            $assigned[$n] = $g;
        }
    }
}
$grouped = [];
foreach ($plain as $name => $_info) {
    $grouped[$assigned[$name] ?? 'Other tables'][] = $name;
}

// --- Emit markdown. -------------------------------------------------------
$generatedNote = 'This page is generated from `database/schema.sql` by '
    . '`tools/gen_schema_doc.php`. Do not edit it by hand — re-run the generator '
    . 'after a schema change. `database/schema.sql` is the canonical source.';

$md = "# Database Schema\n\n";
$md .= "> $generatedNote\n\n";
$md .= "The application uses SQLite. The main database holds "
    . count($plain) . " tables plus " . count($ftsTables) . " FTS5 search tables"
    . ($viewTables ? ' and ' . count($viewTables) . ' views' : '')
    . ". Audit triggers (`audit_*`) mirror row changes into `audit_log`; they are "
    . "numerous and generated alongside the tables, so they are not enumerated here "
    . "— see the `CREATE TRIGGER audit_*` statements in `database/schema.sql`.\n\n";

// Table of contents by group.
$md .= "## Table groups\n\n";
$groupOrder = array_keys($GROUPS);
$groupOrder[] = 'Other tables';
foreach ($groupOrder as $g) {
    if (empty($grouped[$g])) {
        continue;
    }
    sort($grouped[$g]);
    $md .= "- **$g** — " . implode(', ', array_map(fn($n) => "`$n`", $grouped[$g])) . "\n";
}
$md .= "\n";

foreach ($groupOrder as $g) {
    if (empty($grouped[$g])) {
        continue;
    }
    $md .= "## $g\n\n";
    foreach ($grouped[$g] as $name) {
        $md .= renderTable($name, $main[$name]);
    }
}

// FTS + views.
if ($ftsTables) {
    sort($ftsTables);
    $md .= "## Full-text search tables\n\n";
    $md .= "FTS5 virtual tables backing global and per-subsystem search. Each mirrors "
        . "columns from its base table and is kept in sync by triggers.\n\n";
    $md .= implode(', ', array_map(fn($n) => "`$n`", $ftsTables)) . "\n\n";
}
if ($viewTables) {
    sort($viewTables);
    $md .= "## Views\n\n" . implode(', ', array_map(fn($n) => "`$n`", $viewTables)) . "\n\n";
}

// --- Secondary databases (best-effort introspection of live files). -------
$md .= "## Separate databases\n\n";
$md .= "These run as independent SQLite files to avoid lock contention and audit "
    . "overhead, reached through `getSecondaryDb()` in `includes/secondary_db.php`. "
    . "They have no single canonical schema file (migration scripts build them), so "
    . "the tables below are introspected from the live database when present.\n\n";

$secondary = [
    'newsletters' => 'NEWSLETTER_DB_PATH',
    'content_inventory' => 'CONTENT_INVENTORY_DB_PATH',
    'surveys' => 'SURVEYS_DB_PATH',
];
require_once $root . '/includes/config.php';
foreach ($secondary as $label => $const) {
    $md .= "### `$label`\n\n";
    if (!defined($const) || !is_readable(constant($const))) {
        $md .= "_Not present in this environment; run its migration to create it._\n\n";
        continue;
    }
    try {
        $sdb = new PDO('sqlite:' . constant($const));
        $sdb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $tables = $sdb->query(
            "SELECT name FROM sqlite_master WHERE type='table'
             AND name NOT LIKE 'sqlite_%' ORDER BY name"
        )->fetchAll(PDO::FETCH_COLUMN);
        // Drop FTS shadow tables from the flat listing.
        $tables = array_values(array_filter(
            $tables,
            fn($n) => !preg_match('/_(data|idx|docsize|config|content)$/', $n)
        ));
        $md .= implode(', ', array_map(fn($n) => "`$n`", $tables)) . "\n\n";
    } catch (Throwable $e) {
        $md .= "_Could not introspect: " . $e->getMessage() . "_\n\n";
    }
}

$md .= "## Related\n\n";
$md .= "- [Subsystem Inventory](subsystem-inventory.md) — sub-apps, integrations, and scheduled tasks\n";
$md .= "- [Migration Runbook](../development/migrations.md) — how the schema evolves in existing databases\n";

if ($toStdout) {
    echo $md;
} else {
    file_put_contents($outPath, $md);
    fwrite(STDERR, "Wrote $outPath (" . count($plain) . " tables, "
        . count($ftsTables) . " FTS, " . count($viewTables) . " views)\n");
}
