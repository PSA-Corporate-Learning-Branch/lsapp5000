<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add description column to topics, audiences, and delivery_methods tables.
 * Also recreates audit triggers to include the new column.
 *
 * Run once:  php tools/migrate_taxonomy_descriptions.php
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
    return $diff ? json_encode($diff) : null;
}, 2);

// --- Helper: check if column exists ---
function columnExists(PDO $db, string $table, string $column): bool
{
    $cols = $db->query("PRAGMA table_info($table)")->fetchAll();
    foreach ($cols as $col) {
        if ($col['name'] === $column) {
            return true;
        }
    }
    return false;
}

// --- Add description column to each table ---
$tables = ['topics', 'audiences', 'delivery_methods'];
foreach ($tables as $table) {
    if (columnExists($db, $table, 'description')) {
        echo "  $table.description already exists, skipping ALTER.\n";
    } else {
        $db->exec("ALTER TABLE $table ADD COLUMN description TEXT");
        echo "  Added description column to $table.\n";
    }
}

// --- Populate descriptions ---

echo "\nPopulating topic descriptions...\n";
$topicDescriptions = [
    'Being a Public Service Employee' => 'Unique to the public service or public service context. Might not be found outside of the PS. Might address our responsibilities & expectations as BCPS employees.',
    'Communication and Facilitation' => 'Skills and techniques for effective communication, presentation, and facilitation in the workplace.',
    'Equity, Diversity and Inclusion' => 'Equity, diversity, accessibility, anti-racism, and inclusion. Does not include courses where Indigenous learning is the primary focus.',
    'Ethics and Integrity' => 'Conceptual approach to ethical principles, practices, and procedures.',
    'Finance and Accounting' => 'The recording and summarizing of business and financial transactions including analyzing, forecasting, verifying, and reporting the results.',
    'Health, Safety and Well-Being' => 'The legislative, contractual, and operational requirements around safety and health, as well as our overall physical, mental and social well-being.',
    'Human Resources Management' => 'Day-to-day management of operational and administrative aspects of HR such as managing and processing STIIP, Time & Leave, performance development, labour relations, etc.',
    'IT and Digital' => 'Digital ways of working in the BCPS including how to use and work with tech tools.',
    'Indigenous Learning' => 'Supports government commitments to reconciliation.',
    'Information Management' => 'Modernized information use and management in the BC public service context. Familiarizing yourself with the integrated legislation and policy surrounding information management.',
    'Innovation' => 'Learning that promotes innovative ways of working in the BCPS.',
    'Leadership' => 'Fosters the desired organizational culture within the BCPS, including practicing leadership skills regardless of position.',
    'Policy and Regulation' => 'How to write, develop, and implement policy and key government documents such as briefing notes, business cases, and treasury board and cabinet operation submissions.',
    'Procurement and Contract Management' => 'Legislative requirements and conceptual approach to procurement and contract management principles, practices, and procedures.',
    'Project Management' => 'Design, communication, execution, and evaluation of projects, including Agile, Lean and Change Management.',
    'Respectful Workplaces' => 'Creating and maintaining respectful, inclusive, and psychologically safe workplace environments.',
];

$stmt = $db->prepare("UPDATE topics SET description = :desc WHERE name = :name AND (description IS NULL OR description = '')");
foreach ($topicDescriptions as $name => $desc) {
    $stmt->execute([':desc' => $desc, ':name' => $name]);
    if ($stmt->rowCount()) {
        echo "  Updated: $name\n";
    }
}

echo "\nPopulating audience descriptions...\n";
$audienceDescriptions = [
    'All Employees' => 'All BCPS employees (whether they supervise or not).',
    'Executive' => 'ADMs, DMs, Executive Leads.',
    'People Leaders' => 'Any BCPS member with direct reports.',
    'Senior Leaders' => 'Directors, Bands 4-6.',
];

$stmt = $db->prepare("UPDATE audiences SET description = :desc WHERE name = :name AND (description IS NULL OR description = '')");
foreach ($audienceDescriptions as $name => $desc) {
    $stmt->execute([':desc' => $desc, ':name' => $name]);
    if ($stmt->rowCount()) {
        echo "  Updated: $name\n";
    }
}

echo "\nPopulating delivery method descriptions...\n";
$deliveryDescriptions = [
    'Blended' => 'An offering with any combination of self-paced learning plus live virtual or classroom sessions.',
    'Classroom' => 'Learning that takes place in a physical location with in-person presence required.',
    'Curated Pathway' => 'These eLearning items step you through to a specific learning goal with a collection of readings, courses, activities and media chosen by BC Public Service subject-matter experts.',
    'Webinar' => 'A live presentation that includes interaction with learners via Q & As, polls, or other engagement techniques.',
    'eLearning' => 'Broadly refers to all formal online learning. This includes live sessions and self-paced courses.',
];

$stmt = $db->prepare("UPDATE delivery_methods SET description = :desc WHERE name = :name AND (description IS NULL OR description = '')");
foreach ($deliveryDescriptions as $name => $desc) {
    $stmt->execute([':desc' => $desc, ':name' => $name]);
    if ($stmt->rowCount()) {
        echo "  Updated: $name\n";
    }
}

// --- Recreate audit triggers to include description ---
echo "\nRecreating audit triggers...\n";

foreach ($tables as $table) {
    $singular = rtrim($table, 's');
    if ($table === 'delivery_methods') {
        $singular = 'delivery_method';
    }

    $db->exec("DROP TRIGGER IF EXISTS audit_{$table}_ins");
    $db->exec("DROP TRIGGER IF EXISTS audit_{$table}_upd");
    $db->exec("DROP TRIGGER IF EXISTS audit_{$table}_del");

    $db->exec("
        CREATE TRIGGER audit_{$table}_ins AFTER INSERT ON $table BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('{$table}.inserted', '$table', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
                json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'slug', NEW.slug, 'display_order', NEW.display_order));
        END
    ");

    $db->exec("
        CREATE TRIGGER audit_{$table}_upd AFTER UPDATE ON $table BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
            VALUES ('{$table}.updated', '$table', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
                audit_diff(
                    json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description, 'slug', OLD.slug, 'display_order', OLD.display_order),
                    json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'slug', NEW.slug, 'display_order', NEW.display_order)));
        END
    ");

    $db->exec("
        CREATE TRIGGER audit_{$table}_del AFTER DELETE ON $table BEGIN
            INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
            VALUES ('{$table}.deleted', '$table', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
                json_object('id', OLD.id, 'name', OLD.name));
        END
    ");

    echo "  Recreated triggers for $table.\n";
}

echo "\nDone.\n";
