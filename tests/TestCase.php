<?php

namespace App\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use PDO;

abstract class TestCase extends BaseTestCase
{
    protected ?PDO $db = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupTestDatabase();
    }

    protected function tearDown(): void
    {
        if ($this->db) {
            $this->db = null;
        }

        if (file_exists(TEST_DB_PATH)) {
            unlink(TEST_DB_PATH);
        }

        parent::tearDown();
    }

    protected function setupTestDatabase(): void
    {
        $this->db = new PDO('sqlite:' . TEST_DB_PATH);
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
}
