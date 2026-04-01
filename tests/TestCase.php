<?php

namespace App\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use PDO;

abstract class TestCase extends BaseTestCase
{
    protected ?PDO $db = null;
    protected string $dbPath;

    protected function setUp(): void
    {
        parent::setUp();
        $tmpDir = __DIR__ . '/tmp';
        if (!is_dir($tmpDir) && !mkdir($tmpDir, 0777, true) && !is_dir($tmpDir)) {
            throw new \RuntimeException('Failed to create test tmp directory');
        }
        $this->dbPath = $tmpDir . '/db-' . bin2hex(random_bytes(8)) . '.sqlite';
        $this->setupTestDatabase();
    }

    protected function tearDown(): void
    {
        if ($this->db) {
            $this->db = null;
        }

        if (!empty($this->dbPath) && file_exists($this->dbPath)) {
            unlink($this->dbPath);
        }

        parent::tearDown();
    }

    protected function setupTestDatabase(): void
    {
        $this->db = new PDO('sqlite:' . $this->dbPath);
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
        return $this->requestPage($relativePath, $get, $post, $server, $session, $env, $method, $rawBody, $files)['body'];
    }

    protected function requestPage(string $relativePath, array $get = [], array $post = [], array $server = [], array $session = [], array $env = [], ?string $method = null, ?string $rawBody = null, array $files = []): array
    {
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
        $processEnv['LSAPP_TEST_DB_PATH'] = $this->dbPath;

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
