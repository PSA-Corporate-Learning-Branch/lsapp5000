<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Database not found at $dbFile\n");
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$sql = $db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='courses_changes'")->fetchColumn();
if (str_contains($sql, "'In Review'")) {
    echo "courses_changes.progress CHECK already includes 'In Review' — nothing to do.\n";
    exit(0);
}

echo "Rebuilding courses_changes to add 'In Review' to progress CHECK constraint...\n";

$db->exec("PRAGMA foreign_keys = OFF");
$db->beginTransaction();

$db->exec("ALTER TABLE courses_changes RENAME TO _courses_changes_old");

$newSql = str_replace(
    "('Not Started', 'In Progress', 'Ready to Publish', 'Closed')",
    "('Not Started', 'In Progress', 'In Review', 'Ready to Publish', 'Closed')",
    $sql
);
$db->exec($newSql);

$db->exec("INSERT INTO courses_changes SELECT * FROM _courses_changes_old");
$db->exec("DROP TABLE _courses_changes_old");

$db->exec("CREATE INDEX IF NOT EXISTS idx_changes_courseid ON courses_changes(courseid)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_changes_progress ON courses_changes(progress)");
$db->exec("CREATE INDEX IF NOT EXISTS idx_changes_date ON courses_changes(date_created)");

// ALTER TABLE RENAME cascades to FK references in child tables — rebuild them
// so their REFERENCES point at courses_changes, not _courses_changes_old.
$childTables = ['courses_changes_comments', 'courses_changes_timeline', 'courses_changes_links', 'courses_changes_files'];
foreach ($childTables as $child) {
    $childSql = $db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='$child'")->fetchColumn();
    if (!$childSql || !str_contains($childSql, '_courses_changes_old')) {
        continue;
    }
    $fixedSql = str_replace('"_courses_changes_old"', 'courses_changes', $childSql);
    $fixedSql = str_replace('_courses_changes_old', 'courses_changes', $fixedSql);
    $db->exec("ALTER TABLE $child RENAME TO _{$child}_fix");
    $db->exec($fixedSql);
    $cols = array_column(
        $db->query("PRAGMA table_info(_{$child}_fix)")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
    $colList = implode(', ', $cols);
    $db->exec("INSERT INTO $child ($colList) SELECT $colList FROM _{$child}_fix");
    $db->exec("DROP TABLE _{$child}_fix");
}

$db->commit();
$db->exec("PRAGMA foreign_keys = ON");

$count = (int)$db->query("SELECT COUNT(*) FROM courses_changes")->fetchColumn();
echo "Done. courses_changes has $count rows.\n";
