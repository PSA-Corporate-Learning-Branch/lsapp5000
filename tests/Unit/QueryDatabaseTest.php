<?php

namespace App\Tests\Unit;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

class QueryDatabaseTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../queries/includes/query_helpers.php';
        $this->directory = sys_get_temp_dir() . '/lsapp-query-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        foreach (['main', 'newsletters', 'surveys', 'ci'] as $name) {
            $db = new PDO('sqlite:' . $this->filename($name));
            $db->exec('CREATE TABLE subscriptions (email TEXT); INSERT INTO subscriptions VALUES (\'test@example.com\')');
        }
    }

    private function filename(string $name): string
    {
        return $this->directory . '/' . $name . " '?#%.db";
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testNewsletterSchemaAutocompleteAndCrossDatabaseQueries(): void
    {
        $db = openReadOnlyQueryDb($this->filename('main'), [
            'newsletters' => $this->filename('newsletters'),
            'surveys' => $this->filename('surveys'),
            'ci' => $this->filename('ci'),
            'missing' => $this->filename('missing'),
        ]);
        $schemas = getAttachedSchemas($db);
        $this->assertSame(['newsletters', 'surveys', 'ci'], array_keys($schemas));
        $editor = buildEditorSchema(getDatabaseSchema($db), $schemas);
        $this->assertSame(['email'], $editor['newsletters.subscriptions']);
        $this->assertSame('test@example.com', $db->query('SELECT n.email FROM newsletters.subscriptions n
            JOIN main.subscriptions p ON p.email = n.email')->fetchColumn());
        $this->assertFileDoesNotExist($this->filename('missing'));
        foreach (['main', 'newsletters', 'surveys', 'ci'] as $alias) {
            try {
                // Prove engine-level read-only protection independently of the query_only guard.
                $db->exec('PRAGMA query_only = OFF');
                $db->exec("DELETE FROM $alias.subscriptions");
                $this->fail("$alias allowed a write");
            } catch (PDOException $e) {
                $this->assertStringContainsString('readonly', $e->getMessage());
            }
        }
    }

    public function testMissingMainDatabaseFailsWithoutCreatingIt(): void
    {
        try {
            openReadOnlyQueryDb($this->filename('absent'), []);
            $this->fail('Expected missing database failure');
        } catch (PDOException $e) {
            $this->assertFileDoesNotExist($this->filename('absent'));
        }
    }
}
