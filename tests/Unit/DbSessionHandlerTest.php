<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use DbSessionHandler;
use PDO;

/**
 * Unit tests for the database-backed session handler.
 *
 * The expiry comparison must use one clock. The handler stamps expires_at
 * with PHP's date() (app timezone: America/Vancouver), so reads and GC must
 * compare against PHP's clock too — never SQLite's datetime('now','localtime'),
 * which follows the OS timezone. On a UTC host (GitHub Actions, containers)
 * the two clocks differ by 7-8 hours, and mixing them makes every session
 * expire the moment it is written. Run with TZ=UTC to exercise the mismatch.
 */
class DbSessionHandlerTest extends TestCase
{
    /** Opens the database by path (CLI tool or second connection), so needs a file (#387). */
    protected bool $usesFileDatabase = true;

    private PDO $sessionDb;
    private DbSessionHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/session_handler.php';

        $this->sessionDb = new PDO('sqlite::memory:');
        $this->sessionDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->sessionDb->exec("
            CREATE TABLE sessions (
                id TEXT PRIMARY KEY,
                data TEXT NOT NULL DEFAULT '',
                expires_at TEXT NOT NULL,
                updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            )
        ");
        $this->handler = new DbSessionHandler($this->sessionDb);
    }

    public function testWriteThenReadReturnsData(): void
    {
        $this->handler->write('sess-abc', 'csrf_token|s:5:"token";');

        $this->assertSame(
            'csrf_token|s:5:"token";',
            $this->handler->read('sess-abc'),
            'A freshly written session must be readable regardless of the OS timezone'
        );
    }

    public function testFreshSessionExpiresInTheFuture(): void
    {
        $this->handler->write('sess-abc', 'data');

        $expiresAt = $this->sessionDb
            ->query("SELECT expires_at FROM sessions WHERE id = 'sess-abc'")
            ->fetchColumn();

        $this->assertGreaterThan(
            date('Y-m-d H:i:s'),
            $expiresAt,
            'expires_at must be in the future on the clock read() compares against'
        );
    }

    public function testExpiredSessionReadsEmpty(): void
    {
        $past = date('Y-m-d H:i:s', time() - 60);
        $this->sessionDb
            ->prepare("INSERT INTO sessions (id, data, expires_at) VALUES ('sess-old', 'stale', ?)")
            ->execute([$past]);

        $this->assertSame('', $this->handler->read('sess-old'));
    }

    public function testRewriteExtendsExpiry(): void
    {
        $past = date('Y-m-d H:i:s', time() - 60);
        $this->sessionDb
            ->prepare("INSERT INTO sessions (id, data, expires_at) VALUES ('sess-abc', 'old', ?)")
            ->execute([$past]);

        $this->handler->write('sess-abc', 'new');

        $this->assertSame('new', $this->handler->read('sess-abc'));
    }

    public function testGcRemovesOnlyExpiredSessions(): void
    {
        $past = date('Y-m-d H:i:s', time() - 60);
        $this->sessionDb
            ->prepare("INSERT INTO sessions (id, data, expires_at) VALUES ('sess-old', 'stale', ?)")
            ->execute([$past]);
        $this->handler->write('sess-live', 'fresh');

        $removed = $this->handler->gc(1440);

        $this->assertSame(1, $removed);
        $this->assertSame('fresh', $this->handler->read('sess-live'));
        $this->assertSame(
            0,
            (int)$this->sessionDb->query("SELECT COUNT(*) FROM sessions WHERE id = 'sess-old'")->fetchColumn()
        );
    }

    public function testDestroyRemovesSession(): void
    {
        $this->handler->write('sess-abc', 'data');
        $this->handler->destroy('sess-abc');

        $this->assertSame('', $this->handler->read('sess-abc'));
    }
}
