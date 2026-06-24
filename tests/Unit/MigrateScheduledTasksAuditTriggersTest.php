<?php

namespace App\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the scheduled_tasks audit triggers (now canonical in schema.sql +
 * tests/setup.sql, with a catch-up migration in
 * tools/migrate_scheduled_tasks_audit_triggers.php) install on a DB that lacks
 * them and emit the expected audit_log rows. Uses its own in-memory PDO + the
 * real audit UDFs, mirroring MigrateRenameVenuesSnakeCaseTest.
 */
class MigrateScheduledTasksAuditTriggersTest extends TestCase
{
    private PDO $db;

    /** The three trigger bodies, verbatim from the migration / schema.sql. */
    private const TRIGGERS = [
        'audit_scheduled_tasks_ins' => "
            CREATE TRIGGER audit_scheduled_tasks_ins AFTER INSERT ON scheduled_tasks BEGIN
                INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
                VALUES ('scheduled_tasks.inserted', 'scheduled_tasks', NEW.key, 'insert', audit_actor(), audit_ip(),
                    json_object('key', NEW.key, 'label', NEW.label, 'command', NEW.command,
                        'schedule', NEW.schedule, 'platform', NEW.platform, 'enabled', NEW.enabled,
                        'sort_order', NEW.sort_order));
            END
        ",
        'audit_scheduled_tasks_upd' => "
            CREATE TRIGGER audit_scheduled_tasks_upd AFTER UPDATE ON scheduled_tasks BEGIN
                INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
                SELECT 'scheduled_tasks.updated', 'scheduled_tasks', NEW.key, 'update', audit_actor(), audit_ip(),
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
        ",
        'audit_scheduled_tasks_del' => "
            CREATE TRIGGER audit_scheduled_tasks_del AFTER DELETE ON scheduled_tasks BEGIN
                INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
                VALUES ('scheduled_tasks.deleted', 'scheduled_tasks', OLD.key, 'delete', audit_actor(), audit_ip(),
                    json_object('key', OLD.key, 'label', OLD.label, 'command', OLD.command,
                        'schedule', OLD.schedule, 'platform', OLD.platform, 'enabled', OLD.enabled,
                        'sort_order', OLD.sort_order));
            END
        ",
    ];

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $this->db->exec("CREATE TABLE audit_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            event_type TEXT, entity_type TEXT, entity_id TEXT, action TEXT,
            actor TEXT, ip_address TEXT, context_json TEXT, changes_json TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )");

        $this->db->exec("CREATE TABLE scheduled_tasks (
            key TEXT PRIMARY KEY, label TEXT NOT NULL, command TEXT NOT NULL,
            schedule TEXT NOT NULL,
            platform TEXT DEFAULT 'any' CHECK(platform IN ('any', 'linux', 'windows')),
            enabled INTEGER DEFAULT 1 CHECK(enabled IN (0, 1)),
            sort_order INTEGER DEFAULT 0
        )");

        // Real audit UDFs (audit_diff returns null when nothing changed).
        $this->db->sqliteCreateFunction('audit_actor', static fn () => 'cli', 0);
        $this->db->sqliteCreateFunction('audit_ip', static fn () => 'cli', 0);
        $this->db->sqliteCreateFunction('audit_diff', static function (?string $oldJson, ?string $newJson): ?string {
            if ($oldJson === null || $newJson === null) {
                return null;
            }
            $old = json_decode($oldJson, true) ?? [];
            $new = json_decode($newJson, true) ?? [];
            $diff = [];
            foreach ($new as $k => $v) {
                if ((string) ($old[$k] ?? '') !== (string) ($v ?? '')) {
                    $diff[$k] = ['old' => $old[$k] ?? null, 'new' => $v];
                }
            }
            return $diff ? json_encode($diff) : null;
        }, 2);
    }

    /** Mirrors tools/migrate_scheduled_tasks_audit_triggers.php. */
    private function runMigration(): void
    {
        foreach (self::TRIGGERS as $name => $sql) {
            $this->db->exec("DROP TRIGGER IF EXISTS $name");
            $this->db->exec($sql);
        }
    }

    private function triggerNames(): array
    {
        return $this->db
            ->query("SELECT name FROM sqlite_master WHERE type='trigger' AND name LIKE 'audit_scheduled_tasks%' ORDER BY name")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testInstallsAllThreeTriggers(): void
    {
        $this->assertSame([], $this->triggerNames());

        $this->runMigration();

        $this->assertSame(
            ['audit_scheduled_tasks_del', 'audit_scheduled_tasks_ins', 'audit_scheduled_tasks_upd'],
            $this->triggerNames()
        );
    }

    public function testInsertUpdateDeleteEmitAuditRows(): void
    {
        $this->runMigration();

        $this->db->exec("INSERT INTO scheduled_tasks (key, label, command, schedule, platform, sort_order)
            VALUES ('email_queue', 'Process Email Queue', 'tools/process_email_queue.php', '* * * * *', 'any', 1)");
        $this->db->exec("UPDATE scheduled_tasks SET enabled = 0 WHERE key = 'email_queue'");
        $this->db->exec("DELETE FROM scheduled_tasks WHERE key = 'email_queue'");

        $events = $this->db
            ->query("SELECT event_type FROM audit_log WHERE entity_type = 'scheduled_tasks' ORDER BY id")
            ->fetchAll(PDO::FETCH_COLUMN);

        $this->assertSame(
            ['scheduled_tasks.inserted', 'scheduled_tasks.updated', 'scheduled_tasks.deleted'],
            $events
        );
    }

    public function testNoOpUpdateDoesNotLog(): void
    {
        $this->runMigration();

        $this->db->exec("INSERT INTO scheduled_tasks (key, label, command, schedule, platform, sort_order)
            VALUES ('email_queue', 'Process Email Queue', 'tools/process_email_queue.php', '* * * * *', 'any', 1)");
        // Update that changes nothing → the WHERE audit_diff(...) IS NOT NULL guard suppresses the row.
        $this->db->exec("UPDATE scheduled_tasks SET enabled = 1 WHERE key = 'email_queue'");

        $updates = (int) $this->db
            ->query("SELECT COUNT(*) FROM audit_log WHERE event_type = 'scheduled_tasks.updated'")
            ->fetchColumn();

        $this->assertSame(0, $updates);
    }

    public function testRerunIsIdempotent(): void
    {
        $this->runMigration();
        $this->runMigration(); // drop-and-recreate must not throw

        $this->assertCount(3, $this->triggerNames());
    }
}
