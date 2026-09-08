<?php

namespace App\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use PDO;

abstract class TestCase extends BaseTestCase
{
    protected ?PDO $db = null;

    /**
     * Private on purpose — subclasses read this through dbPath(), which refuses
     * to hand out a path that no other connection can actually open.
     */
    private string $databaseFile;

    /**
     * Page-rendering tests spawn a PHP subprocess (see requestPage()) that opens
     * the database by path, so those classes must set this to true. Everything
     * else runs against an in-memory database: no file creation and no fsync,
     * which is ~12x faster per test and dominates total suite runtime (#387).
     */
    protected bool $usesFileDatabase = false;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->usesFileDatabase) {
            // Deliberately outside the repo tree — on WSL2 the working copy sits
            // on a VHDX-backed filesystem where every fsync is expensive.
            $tmpDir = sys_get_temp_dir() . '/lsapp-tests';
            if (!is_dir($tmpDir) && !mkdir($tmpDir, 0777, true) && !is_dir($tmpDir)) {
                throw new \RuntimeException('Failed to create test tmp directory');
            }
            $this->databaseFile = $tmpDir . '/db-' . bin2hex(random_bytes(8)) . '.sqlite';
        } else {
            $this->databaseFile = ':memory:';
        }

        $this->setupTestDatabase();
    }

    /**
     * Filesystem path to this test's database.
     *
     * Only meaningful when $usesFileDatabase is true. An in-memory database is
     * private to the connection that opened it, so passing ':memory:' to a
     * subprocess, a CLI tool, or a second PDO handle silently produces a
     * different, empty database — which surfaces later as a confusing "no such
     * table" rather than at the point of the mistake. Throwing here makes the
     * cause obvious (#387).
     */
    protected function dbPath(): string
    {
        if (!$this->usesFileDatabase) {
            throw new \LogicException(sprintf(
                '%s asked for the database path while running against an in-memory '
                . 'database, which cannot be shared with another connection or '
                . 'process. Add "protected bool $usesFileDatabase = true;" to the '
                . 'test class.',
                static::class
            ));
        }

        return $this->databaseFile;
    }

    protected function tearDown(): void
    {
        if ($this->db) {
            $this->db = null;
        }

        // An in-memory database dies with its connection; only files need removing.
        if ($this->usesFileDatabase && !empty($this->databaseFile)) {
            foreach ([$this->databaseFile, $this->databaseFile . '-wal', $this->databaseFile . '-shm'] as $f) {
                if (file_exists($f)) {
                    unlink($f);
                }
            }
        }

        parent::tearDown();
    }

    protected function setupTestDatabase(): void
    {
        $this->db = new PDO('sqlite:' . $this->databaseFile);
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        // Register custom functions used by audit triggers (must be registered
        // before createTables() since schema seed data fires the triggers).
        $this->db->sqliteCreateFunction('audit_actor', fn () => 'cli', 0);
        $this->db->sqliteCreateFunction('audit_ip', fn () => 'cli', 0);
        $this->db->sqliteCreateFunction('audit_diff', function (?string $oldJson, ?string $newJson): ?string {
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

        $this->createTables();
    }

    protected function createTables(): void
    {
        $sql = file_get_contents(__DIR__ . '/setup.sql');
        if ($sql === false || empty($sql)) {
            throw new \RuntimeException('Could not read setup.sql file');
        }
        $this->db->exec($sql);
    }

    protected function loadFixture(string $fixture): void
    {
        $sql = file_get_contents(__DIR__ . '/fixtures/' . $fixture);
        $this->db->exec($sql);
    }

    protected function renderPage(string $relativePath, array $get = [], array $post = [], array $server = [], array $session = [], array $env = [], ?string $method = null, ?string $rawBody = null, array $files = []): string
    {
        $response = $this->requestPage($relativePath, $get, $post, $server, $session, $env, $method, $rawBody, $files);

        if ($response['error'] !== null) {
            $err = $response['error'];
            $this->fail(sprintf(
                "PHP %s rendering %s: %s in %s:%d",
                self::errorTypeName($err['type'] ?? 0),
                $relativePath,
                $err['message'] ?? 'Unknown error',
                $err['file'] ?? 'unknown',
                $err['line'] ?? 0
            ));
        }

        return $response['body'];
    }

    protected function assertPageRenders(array $response, int $expectedStatus = 200): void
    {
        if ($response['error'] !== null) {
            $err = $response['error'];
            $this->fail(sprintf(
                "PHP %s in page response: %s in %s:%d",
                self::errorTypeName($err['type'] ?? 0),
                $err['message'] ?? 'Unknown error',
                $err['file'] ?? 'unknown',
                $err['line'] ?? 0
            ));
        }
        $this->assertSame($expectedStatus, $response['status']);
    }

    /**
     * Assert the page redirected, and to where.
     *
     * The target cannot be read back from the SAPI: render_page.php runs under
     * CLI, where header() keeps the response code but discards the header string,
     * so headers_list() is always empty (#489). Redirects that go through
     * redirectTo()/redirectWithFlash() record their target for us. A page that
     * still calls header('Location: ...') directly is invisible here, so say so
     * plainly rather than reporting a missing header the SAPI was never going to
     * provide.
     */
    protected function assertRedirectsTo(array $response, string $expectedPath): void
    {
        $status = $response['status'];
        $this->assertTrue(
            in_array($status, [301, 302, 303, 307, 308], true),
            "Expected redirect status, got $status"
        );

        $location = $response['redirect'] ?? null;

        // Kept for any SAPI that does report headers; under CLI this finds nothing.
        if ($location === null) {
            foreach ($response['headers'] ?? [] as $header) {
                if (stripos($header, 'Location:') === 0) {
                    $location = trim(substr($header, 9));
                    break;
                }
            }
        }

        $this->assertNotNull(
            $location,
            "The page redirected ($status) but did not record where to. It is very "
            . "likely calling header('Location: ...') directly — route it through "
            . 'redirectTo() or redirectWithFlash() in includes/flash.php to make the '
            . 'target assertable (#489). Where the target is chosen by logic worth '
            . 'pinning, a pure function plus a unit test beats asserting through this '
            . 'harness at all.'
        );
        $this->assertStringContainsString($expectedPath, $location);
    }

    protected function assertFlashMessage(array $response, string $message, string $type = 'success'): void
    {
        $flash = $response['session']['_flash'] ?? null;
        $this->assertNotNull($flash, 'No flash message set in session');
        $this->assertStringContainsString($message, $flash['message']);
        $this->assertSame($type, $flash['type']);
    }

    protected function assertHtmlContainsOnce(string $html, string $needle, string $message = ''): void
    {
        $count = substr_count($html, $needle);
        $this->assertSame(1, $count, $message ?: "Expected exactly 1 occurrence of '$needle', found $count");
    }

    private static function errorTypeName(int $type): string
    {
        return match ($type) {
            E_ERROR => 'E_ERROR',
            E_WARNING => 'E_WARNING',
            E_NOTICE => 'E_NOTICE',
            E_PARSE => 'E_PARSE',
            E_DEPRECATED => 'E_DEPRECATED',
            E_STRICT => 'E_STRICT',
            E_CORE_ERROR => 'E_CORE_ERROR',
            E_CORE_WARNING => 'E_CORE_WARNING',
            E_COMPILE_ERROR => 'E_COMPILE_ERROR',
            E_COMPILE_WARNING => 'E_COMPILE_WARNING',
            E_USER_ERROR => 'E_USER_ERROR',
            E_USER_WARNING => 'E_USER_WARNING',
            E_USER_NOTICE => 'E_USER_NOTICE',
            E_USER_DEPRECATED => 'E_USER_DEPRECATED',
            E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
            default => "E_UNKNOWN($type)",
        };
    }

    protected function requestPage(string $relativePath, array $get = [], array $post = [], array $server = [], array $session = [], array $env = [], ?string $method = null, ?string $rawBody = null, array $files = []): array
    {
        if (!$this->usesFileDatabase) {
            throw new \LogicException(sprintf(
                '%s renders a page in a subprocess, which opens the database by path '
                . 'and so cannot use the default in-memory database. Add '
                . '"protected bool $usesFileDatabase = true;" to the test class.',
                static::class
            ));
        }

        $requestMethod = $method ?? (empty($post) ? 'GET' : 'POST');
        $payload = [
            'get' => $get,
            'post' => $post,
            'files' => $files,
            'raw_body' => $rawBody,
            'session' => $session,
            'server' => array_merge($_SERVER, [
                'REQUEST_METHOD' => $requestMethod,
                'REMOTE_USER' => 'IDIR\\TEST001',
                'PHP_SELF' => '/lsapp/' . ltrim($relativePath, '/'),
            ], $server),
        ];

        $command = escapeshellarg(PHP_BINARY)
            . ' '
            . escapeshellarg(__DIR__ . '/support/render_page.php')
            . ' '
            . escapeshellarg($relativePath)
            . ' '
            . escapeshellarg(base64_encode(json_encode($payload)));

        $processEnv = array_merge($_ENV, $env);
        $processEnv['LSAPP_TEST_DB_PATH'] = $this->dbPath();

        $descriptorspec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptorspec, $pipes, dirname(__DIR__), $processEnv);
        if (!is_resource($process)) {
            throw new \RuntimeException('Failed to start page render process');
        }

        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errorOutput = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            throw new \RuntimeException("Page render failed for $relativePath: " . trim($errorOutput));
        }

        $response = json_decode($output, true);
        if (!is_array($response)) {
            throw new \RuntimeException("Invalid page response for $relativePath: " . trim($output));
        }

        if (($response['body_encoding'] ?? null) === 'base64') {
            $response['body'] = base64_decode((string)($response['body'] ?? ''), true);
        }

        return $response;
    }
}
