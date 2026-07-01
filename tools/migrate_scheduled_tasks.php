<?php

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

/**
 * Migration: Create scheduled_tasks table and seed default tasks.
 *
 * Run once:  php tools/migrate_scheduled_tasks.php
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

echo "Creating scheduled_tasks table...\n";
$db->exec("
    CREATE TABLE IF NOT EXISTS scheduled_tasks (
        key TEXT PRIMARY KEY,
        label TEXT NOT NULL,
        command TEXT NOT NULL,
        schedule TEXT NOT NULL,
        platform TEXT DEFAULT 'any' CHECK(platform IN ('any', 'linux', 'windows')),
        enabled INTEGER DEFAULT 1,
        last_run_at TEXT,
        last_duration_seconds REAL,
        last_exit_code INTEGER,
        last_output TEXT,
        next_run_at TEXT,
        sort_order INTEGER DEFAULT 0
    )
");

$db->exec("CREATE INDEX IF NOT EXISTS idx_scheduled_tasks_enabled ON scheduled_tasks(enabled)");

echo "Seeding default tasks...\n";
$stmt = $db->prepare("
    INSERT OR IGNORE INTO scheduled_tasks (key, label, command, schedule, platform, sort_order)
    VALUES (?, ?, ?, ?, ?, ?)
");

$tasks = [
    ['email_queue',              'Process Email Queue',           'tools/process_email_queue.php --batch=30',    '* * * * *',    'any',     1],
    ['newsletter_email_queue',   'Process Newsletter Email Queue','newsletters/process_email_queue.php',         '* * * * *',    'any',     2],
    ['scheduled_campaigns',      'Process Scheduled Campaigns',   'tools/process-scheduled-campaigns.php',       '*/15 * * * *', 'any',     3],
    ['subscriber_audit',         'Newsletter Subscriber Audit',   'tools/newsletter-subscriber-audit.php',       '0 * * * *',    'any',     4],
    ['people_audit',             'People Audit',                  'tools/people-audit.php',                      '0 6 * * *',    'any',     5],
    ['github_docs_sync',         'GitHub Docs Sync',              'tools/github-docs-sync.php',                  '0 */6 * * *',  'any',     6],
    ['unassigned_reminder',      'Unassigned Changes Reminder',   'tools/unassigned-changes-reminder.php',       '0 9 * * 1',   'any',     7],
    ['content_folder_scan',      'Content Folder Scan',           'tools/content-folder-scan.php',               '0 * * * *',   'windows', 8],
    ['content_inventory_trash',  'Content Inventory Trash Mover', 'tools/content-inventory-trash.php',           '0 3 * * *',   'windows', 9],
    ['content_inventory_purge',  'Content Inventory Purge',       'tools/content-inventory-purge.php --days=30', '0 4 * * 0',   'windows', 10],
    ['sqlite_backup',            'SQLite Backup',                 'tools/sqlite-backup.php',                     '15 1 * * *',  'any',     11],
    ['sqlite_backup_health',     'SQLite Backup Health Monitor',  'tools/sqlite-backup-health.php',              '20 * * * *',  'any',     12],
];

foreach ($tasks as $t) {
    $stmt->execute($t);
    echo "  - {$t[0]}\n";
}

// Create lock directory
$lockDir = STORAGE_DIR . 'scheduler/locks/';
if (!is_dir($lockDir)) {
    mkdir($lockDir, 0777, true);
    echo "Created lock directory: $lockDir\n";
}

// Create audit triggers
echo "Creating audit triggers...\n";
$db->exec("
    CREATE TRIGGER IF NOT EXISTS audit_scheduled_tasks_ins AFTER INSERT ON scheduled_tasks BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('scheduled_tasks.inserted', 'scheduled_tasks', NEW.key, 'insert',
            audit_actor(), audit_ip(),
            json_object('key', NEW.key, 'label', NEW.label, 'command', NEW.command,
                'schedule', NEW.schedule, 'platform', NEW.platform, 'enabled', NEW.enabled,
                'sort_order', NEW.sort_order));
    END
");

$db->exec("
    CREATE TRIGGER IF NOT EXISTS audit_scheduled_tasks_upd AFTER UPDATE ON scheduled_tasks BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
        SELECT 'scheduled_tasks.updated', 'scheduled_tasks', NEW.key, 'update',
            audit_actor(), audit_ip(),
            audit_diff(
                json_object('key', OLD.key, 'label', OLD.label, 'command', OLD.command,
                    'schedule', OLD.schedule, 'platform', OLD.platform, 'enabled', OLD.enabled,
                    'sort_order', OLD.sort_order),
                json_object('key', NEW.key, 'label', NEW.label, 'command', NEW.command,
                    'schedule', NEW.schedule, 'platform', NEW.platform, 'enabled', NEW.enabled,
                    'sort_order', NEW.sort_order))
        WHERE audit_diff(
            json_object('key', OLD.key, 'label', OLD.label, 'command', OLD.command,
                'schedule', OLD.schedule, 'platform', OLD.platform, 'enabled', OLD.enabled,
                'sort_order', OLD.sort_order),
            json_object('key', NEW.key, 'label', NEW.label, 'command', NEW.command,
                'schedule', NEW.schedule, 'platform', NEW.platform, 'enabled', NEW.enabled,
                'sort_order', NEW.sort_order)) IS NOT NULL;
    END
");

$db->exec("
    CREATE TRIGGER IF NOT EXISTS audit_scheduled_tasks_del AFTER DELETE ON scheduled_tasks BEGIN
        INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
        VALUES ('scheduled_tasks.deleted', 'scheduled_tasks', OLD.key, 'delete',
            audit_actor(), audit_ip(),
            json_object('key', OLD.key, 'label', OLD.label, 'command', OLD.command,
                'schedule', OLD.schedule, 'platform', OLD.platform, 'enabled', OLD.enabled,
                'sort_order', OLD.sort_order));
    END
");

echo "\nMigration complete.\n";
