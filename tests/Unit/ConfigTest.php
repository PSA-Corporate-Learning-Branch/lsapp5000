<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../includes/config.php';
    }

    public function testNormalizePathForwardSlashes(): void
    {
        $result = normalizePath('/var/www/data/lsapp/');
        $expected = DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'www' . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'lsapp' . DIRECTORY_SEPARATOR;
        $this->assertEquals($expected, $result);
    }

    public function testNormalizePathBackslashes(): void
    {
        $result = normalizePath('D:\\inetpub\\data\\lsapp\\');
        // On Unix, backslashes become forward slashes; the colon in 'D:' is preserved
        $this->assertStringContainsString('inetpub', $result);
        $this->assertStringContainsString('lsapp', $result);
        $this->assertStringNotContainsString('\\', $result);
    }

    public function testNormalizePathRemovesDuplicateSeparators(): void
    {
        $result = normalizePath('/var//www///data/');
        $expected = DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'www' . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR;
        $this->assertEquals($expected, $result);
    }

    public function testNormalizePathMixedSlashes(): void
    {
        $result = normalizePath('/var\\www/data\\lsapp');
        $expected = DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'www' . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'lsapp';
        $this->assertEquals($expected, $result);
    }

    public function testJoinPathsBasic(): void
    {
        $result = joinPaths('storage', 'sync', 'logs');
        $expected = 'storage' . DIRECTORY_SEPARATOR . 'sync' . DIRECTORY_SEPARATOR . 'logs';
        $this->assertEquals($expected, $result);
    }

    public function testJoinPathsIgnoresEmptySegments(): void
    {
        $result = joinPaths('storage', '', 'sync');
        $expected = 'storage' . DIRECTORY_SEPARATOR . 'sync';
        $this->assertEquals($expected, $result);
    }

    public function testJoinPathsSingleSegment(): void
    {
        $result = joinPaths('storage');
        $expected = 'storage';
        $this->assertEquals($expected, $result);
    }

    public function testConstantsAreDefined(): void
    {
        $this->assertTrue(defined('PROJECT_ROOT'));
        $this->assertTrue(defined('APP_BASE_PATH'));
        $this->assertTrue(defined('STORAGE_DIR'));
        $this->assertTrue(defined('DATABASE_PATH'));
        $this->assertTrue(defined('SYNC_DIR'));
        $this->assertTrue(defined('SYNC_LOGS_DIR'));
        $this->assertTrue(defined('UPLOADS_DIR'));
        $this->assertTrue(defined('IMPORT_DATA_DIR'));
    }

    public function testStorageDirEndsWithSeparator(): void
    {
        $this->assertStringEndsWith(DIRECTORY_SEPARATOR, STORAGE_DIR);
    }

    public function testDatabasePathContainsDbFile(): void
    {
        $this->assertStringEndsWith('course_management.db', DATABASE_PATH);
    }

    public function testEnsureDirectoryExistsCreatesDir(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lsapp_test_' . uniqid();
        $this->assertFalse(is_dir($tmpDir));

        $result = ensureDirectoryExists($tmpDir);
        $this->assertTrue($result);
        $this->assertTrue(is_dir($tmpDir));

        rmdir($tmpDir);
    }

    public function testEnsureDirectoryExistsReturnsTrueForExisting(): void
    {
        $result = ensureDirectoryExists(sys_get_temp_dir());
        $this->assertTrue($result);
    }
}
