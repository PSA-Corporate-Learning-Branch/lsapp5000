<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class DemographicClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $GLOBALS['db'] = $this->db;
        global $db;
        $db = $this->db;

        if (!defined('APP_ENCRYPTION_KEY')) {
            define('APP_ENCRYPTION_KEY', base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        }

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/demographic_client.php';
    }

    public function testExtractDisplayNameFromLastCommaFirst(): void
    {
        $record = ['name' => 'Haggett,Allan'];
        $this->assertEquals('Allan Haggett', extractDisplayName($record));
    }

    public function testExtractDisplayNameWithSpaces(): void
    {
        $record = ['name' => 'Smith, Jane'];
        $this->assertEquals('Jane Smith', extractDisplayName($record));
    }

    public function testExtractDisplayNameWithoutComma(): void
    {
        $record = ['name' => 'SingleName'];
        $this->assertEquals('SingleName', extractDisplayName($record));
    }

    public function testExtractDisplayNameEmptyName(): void
    {
        $record = ['name' => ''];
        $this->assertEquals('', extractDisplayName($record));
    }

    public function testExtractDisplayNameMissingKey(): void
    {
        $record = [];
        $this->assertEquals('', extractDisplayName($record));
    }

    public function testExtractEmailFromName(): void
    {
        $record = ['name' => 'Haggett,Allan'];
        $this->assertEquals('Allan.Haggett@gov.bc.ca', extractEmail($record));
    }

    public function testExtractEmailNoCommaReturnsEmpty(): void
    {
        $record = ['name' => 'SingleName'];
        $this->assertEquals('', extractEmail($record));
    }

    public function testExtractEmailEmptyName(): void
    {
        $record = ['name' => ''];
        $this->assertEquals('', extractEmail($record));
    }

    public function testQueryDemographicAPIReturnsNullWhenNotConfigured(): void
    {
        // No URL or token set in app_settings
        $result = queryDemographicAPI('testuser');
        $this->assertNull($result);
    }

    public function testTestDemographicAPIReportsNotConfigured(): void
    {
        $result = testDemographicAPI('testuser');
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not configured', $result['message']);
    }
}
