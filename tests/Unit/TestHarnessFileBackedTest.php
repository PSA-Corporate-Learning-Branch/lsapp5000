<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use PDO;

/**
 * Guards the opt-in (file-backed) half of the test harness contract (#387).
 *
 * @see \App\Tests\Unit\TestHarnessInMemoryTest for the default half.
 */
class TestHarnessFileBackedTest extends TestCase
{
    /** Exercises the file-backed path deliberately — that is the point of this class. */
    protected bool $usesFileDatabase = true;

    public function testDbPathIsARealFileOutsideTheRepo(): void
    {
        $path = $this->dbPath();

        $this->assertFileExists($path);
        $this->assertStringStartsWith(sys_get_temp_dir(), $path);
        $this->assertStringNotContainsString('/tests/tmp/', $path);
    }

    public function testASecondConnectionSeesTheSameData(): void
    {
        // The whole reason file-backing exists: subprocesses and CLI tools open
        // the database by path and must see what this test has written.
        $this->db->exec("INSERT INTO topics (name, slug) VALUES ('Harness Check', 'harness-check')");

        $second = new PDO('sqlite:' . $this->dbPath());
        $found = $second->query("SELECT name FROM topics WHERE slug = 'harness-check'")->fetchColumn();

        $this->assertSame('Harness Check', $found);
    }
}
