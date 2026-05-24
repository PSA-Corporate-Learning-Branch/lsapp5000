<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

echo "=== CHECK Constraint Migration ===\n\n";

$db->exec("PRAGMA foreign_keys = OFF");

$dryRun = in_array('--dry-run', $argv);
if ($dryRun) {
    echo "DRY RUN — no changes will be written.\n\n";
}

function tableHasCheck(PDO $db, string $table, string $checkFragment): bool
{
    $sql = $db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='$table'")->fetchColumn();
    return $sql && str_contains($sql, $checkFragment);
}

function rebuildTableWithConstraints(PDO $db, string $table, string $newCreateSql, bool $dryRun, ?string $dataTransform = null): bool
{
    $tmpTable = "_{$table}_new";

    $existingIndexes = $db->query(
        "SELECT sql FROM sqlite_master WHERE type='index' AND tbl_name='$table' AND sql IS NOT NULL"
    )->fetchAll(PDO::FETCH_COLUMN);

    $existingTriggers = $db->query(
        "SELECT sql FROM sqlite_master WHERE type='trigger' AND tbl_name='$table' AND sql IS NOT NULL"
    )->fetchAll(PDO::FETCH_COLUMN);

    $newSql = str_replace("CREATE TABLE $table", "CREATE TABLE $tmpTable", $newCreateSql);
    $newSql = str_replace("CREATE TABLE IF NOT EXISTS $table", "CREATE TABLE $tmpTable", $newSql);

    if ($dryRun) {
        echo "    Would rebuild $table with new constraints.\n";
        return true;
    }

    $db->beginTransaction();
    try {
        $db->exec($newSql);

        if ($dataTransform) {
            $db->exec("INSERT INTO $tmpTable $dataTransform");
        } else {
            $db->exec("INSERT INTO $tmpTable SELECT * FROM $table");
        }

        $db->exec("DROP TABLE $table");
        $db->exec("ALTER TABLE $tmpTable RENAME TO $table");

        foreach ($existingIndexes as $idxSql) {
            $db->exec($idxSql);
        }
        foreach ($existingTriggers as $trigSql) {
            $db->exec($trigSql);
        }

        $db->commit();
        return true;
    } catch (\Exception $e) {
        $db->rollBack();
        echo "    ERROR: {$e->getMessage()}\n";
        return false;
    }
}

$migrations = [
    [
        'table' => 'people',
        'check' => "status IN ('Active'",
        'sql' => "CREATE TABLE people (
            idir TEXT PRIMARY KEY,
            id INTEGER UNIQUE,
            role TEXT,
            name TEXT,
            email TEXT,
            status TEXT CHECK(status IN ('Active', 'Inactive', 'On Hold')),
            phone TEXT,
            title TEXT,
            super TEXT,
            director TEXT,
            pronouns TEXT,
            colors TEXT,
            istore TEXT,
            kepler TEXT,
            last_audited_at TEXT,
            audit_flag TEXT,
            level1_program TEXT,
            level2_division TEXT,
            level3_branch TEXT,
            jobcode_desc TEXT,
            preferred_name TEXT,
            first_name TEXT,
            last_name TEXT,
            guid TEXT,
            profile_image TEXT,
            github_handle TEXT,
            github_commits INTEGER DEFAULT 0,
            github_prs INTEGER DEFAULT 0,
            github_issues INTEGER DEFAULT 0,
            github_last_synced TEXT,
            last_accessed_at TEXT,
            contractor_org TEXT,
            role_level INTEGER DEFAULT 0,
            flex_schedule TEXT,
            email_notification_mode TEXT NOT NULL DEFAULT 'instant' CHECK(email_notification_mode IN ('instant', 'daily_digest'))
        )",
    ],
    [
        'table' => 'partners',
        'check' => "status IN ('active'",
        'sql' => "CREATE TABLE partners (
            id INTEGER PRIMARY KEY,
            name TEXT,
            slug TEXT,
            description TEXT,
            link TEXT,
            employee_facing_contact TEXT,
            status TEXT DEFAULT 'active' CHECK(status IN ('active', 'inactive'))
        )",
    ],
    [
        'table' => 'development_partners',
        'check' => "type IN ('development'",
        'sql' => "CREATE TABLE development_partners (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            status TEXT DEFAULT 'active' CHECK(status IN ('active', 'inactive')),
            type TEXT DEFAULT 'development' CHECK(type IN ('development', 'external', 'government')),
            name TEXT NOT NULL,
            description TEXT,
            url TEXT,
            contact_name TEXT,
            contact_email TEXT
        )",
    ],
    [
        'table' => 'course_team_roles',
        'check' => "importance IN ('required'",
        'sql' => "CREATE TABLE course_team_roles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            description TEXT,
            importance TEXT NOT NULL DEFAULT 'optional' CHECK(importance IN ('required', 'recommended', 'optional')),
            sort_order INTEGER DEFAULT 0
        )",
    ],
    [
        'table' => 'courses_changes',
        'check' => "progress IN ('Not Started'",
        'sql' => "CREATE TABLE IF NOT EXISTS courses_changes (
            changeid TEXT PRIMARY KEY,
            courseid TEXT NOT NULL,
            category TEXT NOT NULL,
            description TEXT,
            scope TEXT CHECK(scope IN ('Minor', 'Moderate', 'Major', 'Unknown')),
            urgent INTEGER DEFAULT 0,
            progress TEXT DEFAULT 'Not Started' CHECK(progress IN ('Not Started', 'In Progress', 'Ready to Publish', 'Closed')),
            approval_status TEXT CHECK(approval_status IN ('Pending', 'Approved', 'On Hold', 'Not Required', '')),
            assign_to TEXT,
            crm_ticket_reference TEXT,
            date_created INTEGER DEFAULT (strftime('%s', 'now')),
            date_modified INTEGER DEFAULT (strftime('%s', 'now')),
            created_by TEXT,
            modified_by TEXT,
            github_issue_number INTEGER,
            github_issue_url TEXT,
            FOREIGN KEY (courseid) REFERENCES courses(course_id)
        )",
    ],
    [
        'table' => 'courses_changes_categories',
        'check' => "active IN (0, 1)",
        'sql' => "CREATE TABLE IF NOT EXISTS courses_changes_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category TEXT NOT NULL UNIQUE,
            summary TEXT,
            guidance TEXT,
            active INTEGER DEFAULT 1 CHECK(active IN (0, 1)),
            sort_order INTEGER DEFAULT 0
        )",
    ],
    [
        'table' => 'teams',
        'check' => "is_branch IN (0, 1)",
        'sql' => "CREATE TABLE teams (
            id TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            description TEXT,
            is_branch INTEGER DEFAULT 1 CHECK(is_branch IN (0, 1)),
            sort_order INTEGER DEFAULT 0,
            level3_branch TEXT,
            parent_team_id TEXT REFERENCES teams(id)
        )",
    ],
    [
        'table' => 'email_templates',
        'check' => "is_active IN (0, 1)",
        'sql' => "CREATE TABLE IF NOT EXISTS email_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            slug TEXT NOT NULL UNIQUE,
            event_trigger TEXT NOT NULL,
            name TEXT NOT NULL,
            description TEXT,
            subject TEXT NOT NULL,
            body_html TEXT,
            body_text TEXT,
            recipient_type TEXT NOT NULL CHECK(recipient_type IN ('function', 'submitter', 'dynamic', 'superusers')),
            recipient_function_id INTEGER,
            from_email TEXT DEFAULT 'Corporate.Learning.NoReply@gov.bc.ca',
            is_active INTEGER DEFAULT 1 CHECK(is_active IN (0, 1)),
            allow_daily_digest INTEGER NOT NULL DEFAULT 0 CHECK(allow_daily_digest IN (0, 1)),
            created_at DATETIME DEFAULT (datetime('now', 'localtime')),
            updated_at DATETIME DEFAULT (datetime('now', 'localtime')),
            FOREIGN KEY (recipient_function_id) REFERENCES functions(id)
        )",
    ],
    [
        'table' => 'page_feedback_relationships',
        'check' => "github_synced IN (0, 1)",
        'sql' => "CREATE TABLE IF NOT EXISTS page_feedback_relationships (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            source_id INTEGER NOT NULL,
            target_id INTEGER NOT NULL,
            type TEXT NOT NULL CHECK(type IN ('parent', 'blocks')),
            created_by TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            github_synced INTEGER NOT NULL DEFAULT 0 CHECK(github_synced IN (0, 1)),
            github_last_synced_at TEXT,
            sync_error TEXT,
            UNIQUE(source_id, target_id, type),
            FOREIGN KEY (source_id) REFERENCES page_feedback_threads(id) ON DELETE CASCADE,
            FOREIGN KEY (target_id) REFERENCES page_feedback_threads(id) ON DELETE CASCADE,
            CHECK(source_id <> target_id)
        )",
    ],
    [
        'table' => 'scheduled_tasks',
        'check' => "enabled IN (0, 1)",
        'sql' => "CREATE TABLE IF NOT EXISTS scheduled_tasks (
            key TEXT PRIMARY KEY,
            label TEXT NOT NULL,
            command TEXT NOT NULL,
            schedule TEXT NOT NULL,
            platform TEXT DEFAULT 'any' CHECK(platform IN ('any', 'linux', 'windows')),
            enabled INTEGER DEFAULT 1 CHECK(enabled IN (0, 1)),
            last_run_at TEXT,
            last_duration_seconds REAL,
            last_exit_code INTEGER,
            last_output TEXT,
            next_run_at TEXT,
            sort_order INTEGER DEFAULT 0
        )",
    ],
    [
        'table' => 'completions',
        'check' => "posted_to_elm IN (0, 1)",
        'sql' => "CREATE TABLE IF NOT EXISTS completions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            enrollment_id INTEGER NOT NULL,
            completed_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            posted_to_elm INTEGER DEFAULT 0 CHECK(posted_to_elm IN (0, 1)),
            posted_at TEXT,
            post_response TEXT,
            FOREIGN KEY (enrollment_id) REFERENCES enrollments(id),
            UNIQUE(enrollment_id)
        )",
    ],
    [
        'table' => 'cohorts',
        'check' => "auto_complete IN (0, 1)",
        'sql' => "CREATE TABLE IF NOT EXISTS cohorts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            course_id TEXT NOT NULL,
            name TEXT NOT NULL,
            elm_course_id TEXT,
            completion_mode TEXT DEFAULT 'attendance' CHECK(completion_mode IN ('content', 'attendance', 'hybrid')),
            sessions_required INTEGER,
            auto_complete INTEGER DEFAULT 1 CHECK(auto_complete IN (0, 1)),
            excused_counts INTEGER DEFAULT 1 CHECK(excused_counts IN (0, 1)),
            facilitator_name TEXT,
            facilitator_email TEXT,
            start_date TEXT,
            end_date TEXT,
            notes TEXT,
            active INTEGER DEFAULT 1 CHECK(active IN (0, 1)),
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
            updated_at TEXT,
            FOREIGN KEY (course_id) REFERENCES courses(course_id)
        )",
    ],
];

$migrated = 0;
$skipped = 0;
$failed = 0;

foreach ($migrations as $m) {
    echo "  {$m['table']}: ";
    if (tableHasCheck($db, $m['table'], $m['check'])) {
        echo "already has constraint, skipping.\n";
        $skipped++;
        continue;
    }

    if (rebuildTableWithConstraints($db, $m['table'], $m['sql'], $dryRun)) {
        echo "OK\n";
        $migrated++;
    } else {
        $failed++;
    }
}

echo "\n=== courses.open_access_optin + hub_include_sync TEXT → INTEGER ===\n";
$coursesTable = $db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='courses'")->fetchColumn();
if (str_contains($coursesTable, "open_access_optin INTEGER")) {
    echo "  courses: already migrated, skipping.\n";
    $skipped++;
} else {
    echo "  courses: ";
    if ($dryRun) {
        echo "would normalize open_access_optin and hub_include_sync to INTEGER 0/1.\n";
        $migrated++;
    } else {
        $db->exec("
            UPDATE courses SET open_access_optin = CASE
                WHEN LOWER(open_access_optin) IN ('yes', 'on', 'true', '1') THEN '1'
                ELSE '0'
            END
        ");
        $db->exec("
            UPDATE courses SET hub_include_sync = CASE
                WHEN LOWER(hub_include_sync) IN ('yes', '1') THEN '1'
                ELSE '0'
            END
        ");

        $existingIndexes = $db->query(
            "SELECT sql FROM sqlite_master WHERE type='index' AND tbl_name='courses' AND sql IS NOT NULL"
        )->fetchAll(PDO::FETCH_COLUMN);
        $existingTriggers = $db->query(
            "SELECT sql FROM sqlite_master WHERE type='trigger' AND tbl_name='courses' AND sql IS NOT NULL"
        )->fetchAll(PDO::FETCH_COLUMN);

        $coursesSql = $db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='courses'")->fetchColumn();
        $newSql = str_replace('open_access_optin TEXT', 'open_access_optin INTEGER DEFAULT 0 CHECK(open_access_optin IN (0, 1))', $coursesSql);
        $newSql = str_replace('hub_include_sync TEXT', 'hub_include_sync INTEGER DEFAULT 0 CHECK(hub_include_sync IN (0, 1))', $newSql);
        $newSql = str_replace("revoke_access_on_completion INTEGER DEFAULT 0,", "revoke_access_on_completion INTEGER DEFAULT 0 CHECK(revoke_access_on_completion IN (0, 1)),", $newSql);
        $newSql = str_replace('CREATE TABLE courses', 'CREATE TABLE _courses_new', $newSql);

        $db->beginTransaction();
        try {
            $db->exec($newSql);
            $db->exec("INSERT INTO _courses_new SELECT * FROM courses");
            $db->exec("DROP TABLE courses");
            $db->exec("ALTER TABLE _courses_new RENAME TO courses");
            foreach ($existingIndexes as $idxSql) {
                $db->exec($idxSql);
            }
            foreach ($existingTriggers as $trigSql) {
                $db->exec($trigSql);
            }
            $db->commit();
            echo "OK\n";
            $migrated++;
        } catch (\Exception $e) {
            $db->rollBack();
            echo "ERROR: {$e->getMessage()}\n";
            $failed++;
        }
    }
}

$db->exec("PRAGMA foreign_keys = ON");
$fkCheck = $db->query("PRAGMA foreign_key_check")->fetchAll();
if (!empty($fkCheck)) {
    echo "\n  WARNING: " . count($fkCheck) . " FK violations detected after migration!\n";
}

echo "\n=== Summary ===\n";
echo "  Migrated: $migrated\n";
echo "  Skipped:  $skipped (already done)\n";
echo "  Failed:   $failed\n";
if ($dryRun) {
    echo "  (DRY RUN — no changes written)\n";
}
