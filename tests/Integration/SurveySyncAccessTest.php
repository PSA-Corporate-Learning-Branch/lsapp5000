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

        $this->db->exec("UPDATE people SET role_level = 0, Super = '0' WHERE IDIR = 'TEST001'");

        $this->surveyDatabaseFile = sys_get_temp_dir() . '/lsapp-survey-' . bin2hex(random_bytes(8)) . '.sqlite';
        $surveyDb = new PDO('sqlite:' . $this->surveyDatabaseFile);
        $surveyDb->exec(
            'CREATE TABLE surveys (id INTEGER PRIMARY KEY, form_secret_encrypted TEXT,'
            . ' last_responses_synced_at TEXT)'
        );
        // A survey synced just now, so the 60-second rate limit fires before the
        // code reaches anything that would need a real CHEFS secret.
        $surveyDb->exec(
            "INSERT INTO surveys (id, form_secret_encrypted, last_responses_synced_at)"
            . " VALUES (2, 'not-a-real-secret', datetime('now', 'localtime'))"
        );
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

    /**
     * #476: facilitators need evaluation results in the room, right after a
     * session. course.php shows them a Sync Responses button; sync.php has to
     * accept the POST behind it, or the button is a 403 with extra steps.
     */
    public function testOrdinaryUserMaySyncResponses(): void
    {
        $response = $this->requestPage(
            'surveys/sync.php',
            [],
            ['id' => '1', 'csrf_token' => 'valid-csrf'],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf'],
            ['LSAPP_TEST_SURVEYS_DB_PATH' => $this->surveyDatabaseFile]
        );

        $this->assertNotSame(403, $response['status'], 'Sync is no longer admin-only (#476)');
        $this->assertPageRenders($response, 302);
    }

    /**
     * Every exit from sync.php has to land somewhere the user can actually open.
     * The rate-limit and decrypt-failure branches used to redirect to
     * surveys/edit.php unconditionally, which is requireAuth(1) — so opening sync
     * to everyone would have replaced "wait 60 seconds" with a 403 for exactly
     * the people the message is for. The 60-second window is the one they hit,
     * since a room full of facilitators syncs the same survey after a session.
     */
    public function testRateLimitedOrdinaryUserIsNotSentToAnAdminOnlyPage(): void
    {
        $response = $this->requestPage(
            'surveys/sync.php',
            [],
            ['id' => '2', 'csrf_token' => 'valid-csrf'],
            ['REMOTE_USER' => 'IDIR\\TEST001'],
            ['csrf_token' => 'valid-csrf'],
            ['LSAPP_TEST_SURVEYS_DB_PATH' => $this->surveyDatabaseFile]
        );

        // A non-admin reaches the rate limit and is told so, rather than being
        // bounced into surveys/edit.php for a 403. Which page they land on is
        // pinned by SurveySyncTest: this harness runs under the CLI SAPI, where
        // header() is a no-op and headers_list() is always empty.
        $this->assertPageRenders($response, 302);
        $this->assertFlashMessage($response, 'at least 60 seconds', 'warning');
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
