<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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
        $this->assertTrue(defined('PANDOC_BINARY_PATH'));
        $this->assertTrue(defined('DOCUMENTATION_IMPORT_MAX_BYTES'));
        $this->assertTrue(defined('DOCUMENTATION_IMPORT_TIMEOUT_SECONDS'));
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

    // --- Absolute URL helpers (issue #246) --------------------------------
    // These assert structural properties (scheme+host present, path preserved)
    // so they hold whether or not APP_PUBLIC_URL is set on the host running CI.

    public function testAbsoluteUrlAddsSchemeAndHost(): void
    {
        $url = absoluteUrl(APP_BASE_PATH . '/course.php?id=ABC');
        $this->assertMatchesRegularExpression('#^https?://[^/]+#', $url, 'Absolute URL must carry scheme + host');
        $this->assertStringEndsWith(APP_BASE_PATH . '/course.php?id=ABC', $url);
    }

    public function testAbsoluteUrlTreatsLeadingSlashIdempotently(): void
    {
        $this->assertSame(absoluteUrl('/lsapp/x'), absoluteUrl('lsapp/x'));
    }

    public function testAbsoluteUrlPreservesLearningHubPath(): void
    {
        // A LearningHUB link must NOT be forced under APP_BASE_PATH.
        $url = absoluteUrl(LEARNINGHUB_BASE_PATH . '/partners/');
        $this->assertMatchesRegularExpression('#^https?://[^/]+#', $url);
        $this->assertStringEndsWith(LEARNINGHUB_BASE_PATH . '/partners/', $url);
        $this->assertStringNotContainsString(APP_BASE_PATH . LEARNINGHUB_BASE_PATH, $url);
    }

    public function testAppOriginHasSchemeAndNoTrailingSlash(): void
    {
        $origin = appOrigin();
        $this->assertMatchesRegularExpression('#^https?://[^/]+$#', $origin);
    }

    public function testAppAbsoluteBaseUrlEndsWithSlashAndIncludesBasePath(): void
    {
        $base = appAbsoluteBaseUrl();
        $this->assertStringEndsWith(APP_BASE_PATH . '/', $base);
        $this->assertMatchesRegularExpression('#^https?://#', $base);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAbsoluteUrlUsesConfiguredPublicUrl(): void
    {
        if (!defined('APP_PUBLIC_URL')) {
            define('APP_PUBLIC_URL', 'https://learn.example.gov.bc.ca');
        }
        // absoluteUrl reads APP_PUBLIC_URL at call time.
        $this->assertSame('https://learn.example.gov.bc.ca', appOrigin());
        $this->assertSame(
            'https://learn.example.gov.bc.ca' . APP_BASE_PATH . '/course-changes/view.php?id=CR-1',
            absoluteUrl(APP_BASE_PATH . '/course-changes/view.php?id=CR-1')
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAppOriginIgnoresPathInPublicUrl(): void
    {
        // The exact prod misconfig (issue #248): APP_PUBLIC_URL includes the app
        // path and a trailing slash. appOrigin() must strip it so the base path
        // is not doubled.
        if (!defined('APP_PUBLIC_URL')) {
            define('APP_PUBLIC_URL', 'https://gww.example.gov.bc.ca/lsapp5000/');
        }
        $this->assertSame('https://gww.example.gov.bc.ca', appOrigin());
        // No doubled base path.
        $this->assertSame(
            'https://gww.example.gov.bc.ca' . APP_BASE_PATH . '/feedback/thread.php?id=22',
            absoluteUrl(APP_BASE_PATH . '/feedback/thread.php?id=22')
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAppOriginPreservesPort(): void
    {
        if (!defined('APP_PUBLIC_URL')) {
            define('APP_PUBLIC_URL', 'https://host.example:8443/lsapp5000');
        }
        $this->assertSame('https://host.example:8443', appOrigin());
    }
}
