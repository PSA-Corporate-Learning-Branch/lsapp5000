<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

/**
 * Smoke test for tools/migrate_rename_courses_pascalcase.php:
 *   - the script exists and is executable
 *   - it short-circuits cleanly against an already-migrated DB (idempotent)
 *
 * Full pre→post migration coverage is provided by
 * CoursesPascalCaseCompatibilityViewTest, which asserts the shape that
 * the migration produces. The setup.sql under tests/ matches that
 * post-migration shape exactly, so running the script against a fresh
 * test DB is the no-op idempotency check.
 */
class MigrateRenameCoursesPascalCaseTest extends TestCase
{
    public function testMigrationScriptExists(): void
    {
        $script = dirname(__DIR__, 2) . '/tools/migrate_rename_courses_pascalcase.php';
        $this->assertFileExists($script, 'Phase E.1 migration script must exist');
        $this->assertFileIsReadable($script);
    }

    public function testMigrationIsIdempotentAgainstPostMigrationShape(): void
    {
        $script = dirname(__DIR__, 2) . '/tools/migrate_rename_courses_pascalcase.php';

        $cmd = sprintf(
            '%s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($script)
        );

        $env = array_merge($_ENV, [
            'DATABASE_PATH' => $this->dbPath,
            'STORAGE_DIR' => dirname($this->dbPath),
            'LSAPP_ENCRYPTION_KEY' => str_repeat('A', 64),
        ]);

        $descriptorspec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($cmd, $descriptorspec, $pipes, dirname(__DIR__, 2), $env);
        $this->assertIsResource($process);

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $this->assertSame(0, $exitCode, "Migration script exited non-zero. Output:\n$stdout");
        $this->assertStringContainsString('_courses already exists', $stdout, 'Expected idempotency short-circuit');
    }
}
