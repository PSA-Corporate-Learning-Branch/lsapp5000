<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Add person_id INTEGER column to notification_digest_items.
 *
 * Phase 2a of the people.id migration (issue #78). Backfills person_id
 * from people.id via case-insensitive IDIR match. The legacy person_idir
 * column and its FK to people(IDIR) are kept; Phase 4 will drop them.
 *
 * Idempotent. Safe to re-run.
 *
 * Run once:  php tools/migrate_notification_digest_items_person_id.php
 *
 * Prerequisite: tools/migrate_people_id_surrogate.php must have run.
 */

require_once __DIR__ . '/../includes/config.php';

$dbFile = DATABASE_PATH;
if (!file_exists($dbFile)) {
    echo "Database not found at $dbFile\n";
    exit(1);
}

$db = new PDO("sqlite:$dbFile");
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$peopleCols = array_column($db->query("PRAGMA table_info(people)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('id', $peopleCols, true)) {
    echo "people.id is missing — run tools/migrate_people_id_surrogate.php first.\n";
    exit(1);
}

// notification_digest_items table may not exist yet on older installs
$tableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='notification_digest_items'")->fetchColumn();
if (!$tableExists) {
    echo "notification_digest_items table missing — run tools/migrate_notification_digest_items_table.php first.\n";
    exit(1);
}

$cols = array_column($db->query("PRAGMA table_info(notification_digest_items)")->fetchAll(PDO::FETCH_ASSOC), 'name');

if (!in_array('person_id', $cols, true)) {
    echo "Adding person_id column...\n";
    $db->exec("ALTER TABLE notification_digest_items ADD COLUMN person_id INTEGER REFERENCES people(id)");
} else {
    echo "person_id column already exists.\n";
}

$nullCount = (int)$db->query("SELECT COUNT(*) FROM notification_digest_items WHERE person_id IS NULL")->fetchColumn();
if ($nullCount > 0) {
    echo "Backfilling person_id for $nullCount row(s)...\n";
    $db->exec("
        UPDATE notification_digest_items
        SET person_id = (
            SELECT p.id FROM people p WHERE LOWER(p.IDIR) = LOWER(notification_digest_items.person_idir)
        )
        WHERE person_id IS NULL
    ");

    $orphans = (int)$db->query("SELECT COUNT(*) FROM notification_digest_items WHERE person_id IS NULL")->fetchColumn();
    if ($orphans > 0) {
        echo "  WARNING: $orphans digest item(s) reference an idir not in people.\n";
        $rows = $db->query("SELECT id, person_idir FROM notification_digest_items WHERE person_id IS NULL")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            echo "    id={$r['id']} person_idir={$r['person_idir']}\n";
        }
    }
} else {
    echo "All notification_digest_items rows already have person_id.\n";
}

$indexes = array_column($db->query("PRAGMA index_list(notification_digest_items)")->fetchAll(PDO::FETCH_ASSOC), 'name');
if (!in_array('idx_notification_digest_items_person_id', $indexes, true)) {
    echo "Creating idx_notification_digest_items_person_id...\n";
    $db->exec("CREATE INDEX idx_notification_digest_items_person_id ON notification_digest_items(person_id)");
} else {
    echo "Index idx_notification_digest_items_person_id already exists.\n";
}

$total = (int)$db->query("SELECT COUNT(*) FROM notification_digest_items")->fetchColumn();
$linked = (int)$db->query("SELECT COUNT(*) FROM notification_digest_items WHERE person_id IS NOT NULL")->fetchColumn();

echo "\nMigration complete.\n";
echo "  notification_digest_items rows total : $total\n";
echo "  notification_digest_items with person_id : $linked\n";
