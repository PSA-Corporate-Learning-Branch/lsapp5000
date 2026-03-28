<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add summary column to courses_changes_categories and
 * create/update audit triggers.
 *
 * Run once:  php tools/migrate_course_change_summary.php
 *
 * The summary is a one-liner shown in the category selection step
 * before the user expands the full guidance.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
$db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
    if ($oldJson === null || $newJson === null) {
        return null;
    }
    $old = json_decode($oldJson, true) ?? [];
    $new = json_decode($newJson, true) ?? [];
    $diff = [];
    foreach ($old as $key => $val) {
        $newVal = $new[$key] ?? null;
        if ((string)($val ?? '') !== (string)($newVal ?? '')) {
            $diff[$key] = ['old' => $val, 'new' => $newVal];
        }
    }
    foreach ($new as $key => $val) {
        if (!array_key_exists($key, $old)) {
            $diff[$key] = ['old' => null, 'new' => $val];
        }
    }
    return $diff ? json_encode($diff) : null;
}, 2);

// Add summary column
$columns = $db->query("PRAGMA table_info(courses_changes_categories)")->fetchAll(PDO::FETCH_ASSOC);
$columnNames = array_column($columns, 'name');

if (!in_array('summary', $columnNames)) {
    echo "Adding summary column to courses_changes_categories...\n";
    $db->exec("ALTER TABLE courses_changes_categories ADD COLUMN summary TEXT");
} else {
    echo "summary column already exists.\n";
}

// Populate summaries for existing categories
echo "Populating default summaries...\n";

$summaries = [
    'Open Course' => 'Publish or activate a course on ELM or Moodle.',
    'Content Update' => 'Update course content, materials, or eLearning modules.',
    'New Moodle Cohort' => 'Create a new Moodle cohort for ministry-specific delivery.',
    'Close Course' => 'Retire or decommission a course and its associated classes.',
    'Course Delivery Method Update' => 'Change how a course is delivered (classroom, eLearning, blended, etc.).',
    'Curated Pathway Update' => 'Update links, content, or structure of a Moodle curated pathway.',
    'Course Info Change' => 'Change course name, description, abstract, or partner assignment.',
];

$stmt = $db->prepare("UPDATE courses_changes_categories SET summary = :summary WHERE category = :category AND (summary IS NULL OR summary = '')");
foreach ($summaries as $category => $summary) {
    $stmt->execute([':summary' => $summary, ':category' => $category]);
    $affected = $stmt->rowCount();
    if ($affected > 0) {
        echo "  $category: $summary\n";
    }
}

// Create/update audit triggers
echo "Updating audit triggers for courses_changes_categories...\n";

$db->exec("DROP TRIGGER IF EXISTS audit_changes_categories_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_changes_categories_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_changes_categories_del");

$db->exec("
CREATE TRIGGER audit_changes_categories_ins AFTER INSERT ON courses_changes_categories BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_categories.inserted', 'courses_changes_categories',
        CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'category', NEW.category, 'summary', NEW.summary,
            'guidance', NEW.guidance, 'active', NEW.active, 'sort_order', NEW.sort_order));
END
");

$db->exec("
CREATE TRIGGER audit_changes_categories_upd AFTER UPDATE ON courses_changes_categories BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_changes_categories.updated', 'courses_changes_categories',
        CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'category', OLD.category, 'summary', OLD.summary,
                'guidance', OLD.guidance, 'active', OLD.active, 'sort_order', OLD.sort_order),
            json_object('id', NEW.id, 'category', NEW.category, 'summary', NEW.summary,
                'guidance', NEW.guidance, 'active', NEW.active, 'sort_order', NEW.sort_order)));
END
");

$db->exec("
CREATE TRIGGER audit_changes_categories_del AFTER DELETE ON courses_changes_categories BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_changes_categories.deleted', 'courses_changes_categories',
        CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'category', OLD.category, 'summary', OLD.summary,
            'guidance', OLD.guidance, 'active', OLD.active, 'sort_order', OLD.sort_order));
END
");

echo "\nMigration complete.\n";
