<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Guards the default (in-memory) half of the test harness contract (#387).
 *
 * @see \App\Tests\Unit\TestHarnessFileBackedTest for the opt-in half.
 */
class TestHarnessInMemoryTest extends TestCase
{
    public function testDatabaseIsUsableWithoutTouchingDisk(): void
    {
        $this->assertNotNull($this->db);
        $this->assertSame(1, (int)$this->db->query('SELECT 1')->fetchColumn());
        // Seeded from tests/setup.sql, so the schema really is present.
        $this->assertNotFalse($this->db->query('SELECT COUNT(*) FROM courses')->fetchColumn());
    }

    public function testDbPathRefusesToHandOutAnUnshareablePath(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/usesFileDatabase/');
        $this->dbPath();
    }

    public function testRenderingAPageWithoutOptingInFailsLoudly(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches('/usesFileDatabase/');
        $this->requestPage('index.php');
    }
}
