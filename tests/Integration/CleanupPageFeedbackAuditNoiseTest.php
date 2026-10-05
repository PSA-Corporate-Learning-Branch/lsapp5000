<?php

namespace App\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

/** Runs the real cleanup against a disposable database. */
class CleanupPageFeedbackAuditNoiseTest extends TestCase
{
    private string $dbPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = sys_get_temp_dir() . '/lsapp-auditnoise-' . bin2hex(random_bytes(6)) . '.db';
    }

    protected function tearDown(): void
    {
        foreach ([$this->dbPath, $this->dbPath . '-wal', $this->dbPath . '-shm'] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        parent::tearDown();
    }

    private function seed(): PDO
    {
        $db = new PDO('sqlite:' . $this->dbPath);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec("CREATE TABLE audit_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            event_type TEXT NOT NULL,
            entity_type TEXT NOT NULL,
            entity_id TEXT,
            action TEXT NOT NULL,
            actor TEXT,
            ip_address TEXT,
            changes_json TEXT,
            context_json TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
        )");

        $ins = $db->prepare("INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, changes_json)
                             VALUES (?, ?, ?, ?, ?, ?)");
        $rows = [
            // 1. Pure noise — the no-op UPDATE signature. MUST be deleted.
            ['page_feedback_threads.updated', 'page_feedback_threads', 'C1', 'update', 'cli',
                '{"updated_at":{"old":"2026-08-07 09:46:41","new":"2026-08-10 09:10:35"}}'],
            // 2. Real feedback edit (body + updated_at). MUST survive.
            ['page_feedback_threads.updated', 'page_feedback_threads', 'C2', 'update', 'cli',
                '{"note_body":{"old":"Old","new":"New"},"updated_at":{"old":"a","new":"b"}}'],
            // 3. updated_at-only but a HUMAN actor — not the sync's noise. MUST survive.
            ['page_feedback_threads.updated', 'page_feedback_threads', 'C3', 'update', 'ahaggett',
                '{"updated_at":{"old":"a","new":"b"}}'],
            // 4. Thread insert. MUST survive.
            ['page_feedback_threads.inserted', 'page_feedback_threads', 'C4', 'insert', 'cli',
                '{"note_body":{"old":null,"new":"Brand New"}}'],
            // 5. Sync health change + updated_at. MUST survive.
            ['page_feedback_threads.updated', 'page_feedback_threads', 'C5', 'update', 'cli',
                '{"sync_status":{"old":"error","new":"synced"},"updated_at":{"old":"a","new":"b"}}'],
            // 6. Same single-key signature on another entity type. MUST survive.
            ['classes.updated', 'classes', 'K1', 'update', 'cli',
                '{"updated_at":{"old":"a","new":"b"}}'],
            // 7. NULL changes_json — must not trip the JSON predicate. MUST survive.
            ['page_feedback_threads.updated', 'page_feedback_threads', 'C6', 'update', 'cli', null],
            // 8. Malformed JSON must survive without breaking the cleanup.
            ['page_feedback_threads.updated', 'page_feedback_threads', 'C7', 'update', 'cli', '{invalid'],
            // 9. Empty diff must survive.
            ['page_feedback_threads.updated', 'page_feedback_threads', 'C8', 'update', 'cli', '{}'],
            // 10. The timestamp key without a diff object must survive.
            ['page_feedback_threads.updated', 'page_feedback_threads', 'C9', 'update', 'cli', '{"updated_at":null}'],
        ];
        foreach ($rows as $r) {
            $ins->execute($r);
        }
        return $db;
    }

    /** @return array{output: string, db: PDO} */
    private function runTool(string ...$args): array
    {
        $cmd = escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/cleanup_page_feedback_audit_noise.php')
            . ' --db=' . escapeshellarg($this->dbPath)
            . ($args !== [] ? ' ' . implode(' ', array_map('escapeshellarg', $args)) : '')
            . ' 2>&1';
        return ['output' => (string) shell_exec($cmd), 'db' => new PDO('sqlite:' . $this->dbPath)];
    }

    private function survivingEntityIds(PDO $db): array
    {
        return $db->query("SELECT entity_id FROM audit_log ORDER BY entity_id")->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testDeletesOnlyTheNoOpSyncSignature(): void
    {
        $this->seed();

        $result = $this->runTool();

        $this->assertStringContainsString('Deleted: 1', $result['output']);
        $this->assertSame(
            ['C2', 'C3', 'C4', 'C5', 'C6', 'C7', 'C8', 'C9', 'K1'],
            $this->survivingEntityIds($result['db']),
            'only the updated_at-only sync row (C1) may be deleted'
        );
    }

    public function testDryRunDeletesNothing(): void
    {
        $this->seed();

        $result = $this->runTool('--dry-run');

        $this->assertStringContainsString('Would delete: 1', $result['output']);
        $this->assertCount(10, $this->survivingEntityIds($result['db']));
    }

    public function testIdempotent(): void
    {
        $this->seed();

        $this->runTool();
        $result = $this->runTool();

        $this->assertStringContainsString('Deleted: 0', $result['output']);
        $this->assertCount(9, $this->survivingEntityIds($result['db']));
    }
}
