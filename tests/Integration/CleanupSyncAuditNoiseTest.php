<?php

namespace App\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * tools/cleanup_sync_audit_noise.php
 *
 * Runs the real script against a throwaway database via the --db override.
 *
 * The unconditional UPDATE in applyMatchedCourse() (fixed in #397) bumped
 * modified_at on every matched course every sync run, so prod carries
 * thousands of audit rows whose entire payload is a modified_at diff. Those
 * rows say nothing an audit log needs to say (sync_runs already records that
 * the sync ran) and drown the real history. The cleanup deletes exactly that
 * signature and nothing else:
 *   - actor elm-course-sync, courses update, changes_json = {modified_at} only.
 * Anything with a second changed field, another actor, or another action is
 * real history and must survive.
 */
class CleanupSyncAuditNoiseTest extends TestCase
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
            ['courses.updated', 'courses', 'C1', 'update', 'elm-course-sync',
                '{"modified_at":{"old":"2026-08-07 09:46:41","new":"2026-08-10 09:10:35"}}'],
            // 2. Real sync change (name + modified_at). MUST survive.
            ['courses.updated', 'courses', 'C2', 'update', 'elm-course-sync',
                '{"course_name":{"old":"Old","new":"New"},"modified_at":{"old":"a","new":"b"}}'],
            // 3. modified_at-only but a HUMAN actor — not the sync's noise. MUST survive.
            ['courses.updated', 'courses', 'C3', 'update', 'ahaggett',
                '{"modified_at":{"old":"a","new":"b"}}'],
            // 4. Sync insert (new course). MUST survive.
            ['courses.inserted', 'courses', 'C4', 'insert', 'elm-course-sync',
                '{"course_name":{"old":null,"new":"Brand New"}}'],
            // 5. Sweep write (hub flags + modified_at). MUST survive.
            ['courses.updated', 'courses', 'C5', 'update', 'elm-course-sync',
                '{"hub_published":{"old":1,"new":0},"modified_at":{"old":"a","new":"b"}}'],
            // 6. Same single-key signature on another entity type. MUST survive.
            ['classes.updated', 'classes', 'K1', 'update', 'elm-course-sync',
                '{"modified_at":{"old":"a","new":"b"}}'],
            // 7. NULL changes_json — must not trip the JSON predicate. MUST survive.
            ['courses.updated', 'courses', 'C6', 'update', 'elm-course-sync', null],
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
            . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/cleanup_sync_audit_noise.php')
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
            ['C2', 'C3', 'C4', 'C5', 'C6', 'K1'],
            $this->survivingEntityIds($result['db']),
            'only the modified_at-only sync row (C1) may be deleted'
        );
    }

    public function testDryRunDeletesNothing(): void
    {
        $this->seed();

        $result = $this->runTool('--dry-run');

        $this->assertStringContainsString('Would delete: 1', $result['output']);
        $this->assertCount(7, $this->survivingEntityIds($result['db']));
    }

    public function testIdempotent(): void
    {
        $this->seed();

        $this->runTool();
        $result = $this->runTool();

        $this->assertStringContainsString('Deleted: 0', $result['output']);
        $this->assertCount(6, $this->survivingEntityIds($result['db']));
    }
}
