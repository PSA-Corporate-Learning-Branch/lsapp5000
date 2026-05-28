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

$tables = array_column(
    $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_ASSOC),
    'name'
);

if (in_array('link_types', $tables, true)) {
    $linkTypeCols = array_column(
        $db->query("PRAGMA table_info(link_types)")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
    if (!in_array('url_type', $linkTypeCols, true)) {
        echo "Adding url_type column to link_types...\n";
        $db->exec("ALTER TABLE link_types ADD COLUMN url_type TEXT NOT NULL DEFAULT 'url' CHECK(url_type IN ('url', 'path'))");
        $db->exec("UPDATE link_types SET url_type = 'path' WHERE slug IN ('production-path', 'lan-path', 'kepler-nik-path', 'staging-path')");
        echo "  Done.\n";
    }
    $cols = array_column(
        $db->query("PRAGMA table_info(courses_links)")->fetchAll(PDO::FETCH_ASSOC),
        'name'
    );
    if (in_array('link_type_id', $cols, true) && !in_array('title', $cols, true)) {
        echo "Migration already complete — link_types exists and courses_links.title is gone.\n";
        exit(0);
    }
}

echo "=== Migrating courses_links: title → link_type_id ===\n\n";

$db->exec("PRAGMA foreign_keys = OFF");
$db->beginTransaction();

if (!in_array('link_types', $tables, true)) {
    echo "Creating link_types table...\n";
    $db->exec("
        CREATE TABLE link_types (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            description TEXT,
            slug TEXT,
            url_type TEXT NOT NULL DEFAULT 'url' CHECK(url_type IN ('url', 'path')),
            display_order INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT (datetime('now', 'localtime'))
        )
    ");

    $db->exec("
        INSERT INTO link_types (id, name, slug, url_type, display_order) VALUES
        (1, 'ELM Direct Link', 'elm-direct-link', 'url', 0),
        (2, 'Registration Link', 'registration-link', 'url', 10),
        (3, 'Evaluations Link', 'evaluations-link', 'url', 20),
        (4, 'Production Path', 'production-path', 'path', 30),
        (5, 'LAN Path', 'lan-path', 'path', 40),
        (6, 'Kepler (NIK) Path', 'kepler-nik-path', 'path', 50),
        (7, 'Staging Path', 'staging-path', 'path', 60),
        (8, 'eLearning / Webinar Link', 'elearning-webinar-link', 'url', 70),
        (9, 'Repository', 'repository', 'url', 80)
    ");
    echo "  Seeded 9 link types.\n";
}

$cols = array_column(
    $db->query("PRAGMA table_info(courses_links)")->fetchAll(PDO::FETCH_ASSOC),
    'name'
);

if (!in_array('link_type_id', $cols, true)) {
    echo "Adding link_type_id column...\n";
    $db->exec("ALTER TABLE courses_links ADD COLUMN link_type_id INTEGER REFERENCES link_types(id)");
}

if (in_array('title', $cols, true)) {
    echo "Backfilling link_type_id from title...\n";
    $db->exec("UPDATE courses_links SET link_type_id = (SELECT id FROM link_types WHERE name = courses_links.title)");

    $unmapped = $db->query("SELECT DISTINCT title FROM courses_links WHERE link_type_id IS NULL AND title IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($unmapped)) {
        echo "  Creating link types for unmapped titles: " . implode(', ', $unmapped) . "\n";
        $insertType = $db->prepare("INSERT INTO link_types (name, slug, display_order) VALUES (?, ?, ?)");
        $maxOrder = (int)$db->query("SELECT MAX(display_order) FROM link_types")->fetchColumn();
        foreach ($unmapped as $title) {
            $maxOrder += 10;
            $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', trim($title)));
            $insertType->execute([$title, $slug, $maxOrder]);
        }
        $db->exec("UPDATE courses_links SET link_type_id = (SELECT id FROM link_types WHERE name = courses_links.title) WHERE link_type_id IS NULL");
    }

    $total = (int)$db->query("SELECT COUNT(*) FROM courses_links")->fetchColumn();
    $filled = (int)$db->query("SELECT COUNT(*) FROM courses_links WHERE link_type_id IS NOT NULL")->fetchColumn();
    echo "  Backfilled $filled / $total rows.\n";

    echo "Dropping title column...\n";
    $db->exec("ALTER TABLE courses_links DROP COLUMN title");
}

$db->exec("CREATE INDEX IF NOT EXISTS idx_courses_links_link_type_id ON courses_links(link_type_id)");

echo "Rebuilding courses_links audit triggers...\n";
$db->exec("DROP TRIGGER IF EXISTS audit_courses_links_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_courses_links_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_courses_links_del");

$db->exec("
CREATE TRIGGER audit_courses_links_ins AFTER INSERT ON courses_links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_links.inserted', 'courses_links', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'course_id', NEW.course_id, 'url', NEW.url, 'link_type_id', NEW.link_type_id,
            'description', NEW.description, 'created_by_id', NEW.created_by_id));
END
");
$db->exec("
CREATE TRIGGER audit_courses_links_upd AFTER UPDATE ON courses_links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('courses_links.updated', 'courses_links', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'course_id', OLD.course_id, 'url', OLD.url, 'link_type_id', OLD.link_type_id,
                'description', OLD.description, 'sort_order', OLD.sort_order,
                'created_by_id', OLD.created_by_id),
            json_object('id', NEW.id, 'course_id', NEW.course_id, 'url', NEW.url, 'link_type_id', NEW.link_type_id,
                'description', NEW.description, 'sort_order', NEW.sort_order,
                'created_by_id', NEW.created_by_id)));
END
");
$db->exec("
CREATE TRIGGER audit_courses_links_del AFTER DELETE ON courses_links BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('courses_links.deleted', 'courses_links', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'course_id', OLD.course_id, 'url', OLD.url, 'link_type_id', OLD.link_type_id,
            'description', OLD.description, 'created_by_id', OLD.created_by_id));
END
");

echo "Creating link_types audit triggers...\n";
$db->exec("DROP TRIGGER IF EXISTS audit_link_types_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_link_types_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_link_types_del");

$db->exec("
CREATE TRIGGER audit_link_types_ins AFTER INSERT ON link_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('link_types.inserted', 'link_types', CAST(NEW.id AS TEXT), 'insert', audit_actor(), audit_ip(),
        json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'slug', NEW.slug, 'url_type', NEW.url_type, 'display_order', NEW.display_order));
END
");
$db->exec("
CREATE TRIGGER audit_link_types_upd AFTER UPDATE ON link_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('link_types.updated', 'link_types', CAST(NEW.id AS TEXT), 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('id', OLD.id, 'name', OLD.name, 'description', OLD.description, 'slug', OLD.slug, 'url_type', OLD.url_type, 'display_order', OLD.display_order),
            json_object('id', NEW.id, 'name', NEW.name, 'description', NEW.description, 'slug', NEW.slug, 'url_type', NEW.url_type, 'display_order', NEW.display_order)));
END
");
$db->exec("
CREATE TRIGGER audit_link_types_del AFTER DELETE ON link_types BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('link_types.deleted', 'link_types', CAST(OLD.id AS TEXT), 'delete', audit_actor(), audit_ip(),
        json_object('id', OLD.id, 'name', OLD.name));
END
");

$db->commit();
$db->exec("PRAGMA foreign_keys = ON");

$linkCount = (int)$db->query("SELECT COUNT(*) FROM courses_links")->fetchColumn();
$typeCount = (int)$db->query("SELECT COUNT(*) FROM link_types")->fetchColumn();
echo "\nDone. $typeCount link types, $linkCount course links.\n";
