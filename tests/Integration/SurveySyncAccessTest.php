<?php

namespace App\Tests\Integration;

use App\Tests\TestCase;
use PDO;

class SurveySyncAccessTest extends TestCase
{
    protected bool $usesFileDatabase = true;
    private string $surveyDatabaseFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE people SET role_level = 1, Super = '0' WHERE IDIR = 'TEST002'");

        $this->surveyDatabaseFile = sys_get_temp_dir() . '/lsapp-survey-' . bin2hex(random_bytes(8)) . '.sqlite';
        $surveyDb = new PDO('sqlite:' . $this->surveyDatabaseFile);
        $surveyDb->exec('CREATE TABLE surveys (id INTEGER PRIMARY KEY)');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ([$this->surveyDatabaseFile, $this->surveyDatabaseFile . '-wal', $this->surveyDatabaseFile . '-shm'] as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
    }

    public function testAdminCannotForgeFullSyncRequest(): void
    {
        $response = $this->requestPage(
            'surveys/sync.php',
            [],
            ['id' => '1', 'sync' => 'full', 'csrf_token' => 'valid-csrf'],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf']
        );

        $this->assertPageRenders($response, 403);
        $this->assertStringContainsString('requires super user privileges', $response['body']);
    }

    public function testNormalSyncWithoutModeDoesNotRaiseUndefinedIndexWarning(): void
    {
        $response = $this->requestPage(
            'surveys/sync.php',
            [],
            ['id' => '1', 'csrf_token' => 'valid-csrf'],
            ['REMOTE_USER' => 'IDIR\\TEST002'],
            ['csrf_token' => 'valid-csrf'],
            ['LSAPP_TEST_SURVEYS_DB_PATH' => $this->surveyDatabaseFile]
        );

        $this->assertPageRenders($response, 302);
    }
}
