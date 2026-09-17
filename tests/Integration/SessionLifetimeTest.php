<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;

class SessionLifetimeTest extends TestCase
{
    protected bool $usesFileDatabase = true;

    /** @return array<string, array{string, int}> */
    public static function lifetimes(): array
    {
        return [
            'default eight hours' => ['', 28800],
            'explicit two hours' => ['7200', 7200],
            'invalid setting' => ['invalid', 28800],
            'nonpositive setting' => ['0', 28800],
        ];
    }

    /** @dataProvider lifetimes */
    public function testConfiguredLifetimeIsWrittenToSessionExpiry(string $setting, int $expected): void
    {
        $command = escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg(__DIR__ . '/../support/session_lifetime.php') . ' '
            . escapeshellarg($this->dbPath()) . ' ' . escapeshellarg($setting);
        $result = json_decode((string)shell_exec($command), true);
        $this->assertIsArray($result);
        $this->assertSame($expected, $result['lifetime']);
        $this->assertSame($expected, $result['stored_lifetime']);
        $this->assertSame(0, $result['cookie_lifetime'], 'The cookie remains a browser-session cookie.');
    }
}
