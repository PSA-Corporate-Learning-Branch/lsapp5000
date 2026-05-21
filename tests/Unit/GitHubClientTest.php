<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class GitHubClientTest extends TestCase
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
        if (!defined('STORAGE_DIR')) {
            define('STORAGE_DIR', sys_get_temp_dir() . '/lsapp_test_' . getmypid() . '/');
        }

        require_once __DIR__ . '/../../includes/app_settings.php';
        require_once __DIR__ . '/../../includes/github_client.php';
    }

    public function testGetGitHubConfigReturnsNullWhenNotConfigured(): void
    {
        $config = getGitHubConfig();
        $this->assertNull($config);
    }

    public function testGetGitHubConfigReturnsDefaultOrg(): void
    {
        // Use setAppSetting to properly encrypt the token
        setAppSetting('github_api_token_encrypted', 'ghp_test_token_12345');
        $config = getGitHubConfig();
        $this->assertNotNull($config);
        $this->assertEquals('PSA-Corporate-Learning-Branch', $config['org']);
        $this->assertEquals('ghp_test_token_12345', $config['token']);
    }

    public function testGetGitHubConfigReturnsCustomOrg(): void
    {
        setAppSetting('github_api_token_encrypted', 'ghp_test_token_12345');
        setAppSetting('github_org', 'my-org');
        $config = getGitHubConfig();
        $this->assertNotNull($config);
        $this->assertEquals('my-org', $config['org']);
    }

    public function testParseGitHubRepoUrlStandard(): void
    {
        $result = parseGitHubRepoUrl('https://github.com/PSA-Corporate-Learning-Branch/lsapp5000');
        $this->assertNotNull($result);
        $this->assertEquals('PSA-Corporate-Learning-Branch', $result['owner']);
        $this->assertEquals('lsapp5000', $result['repo']);
    }

    public function testParseGitHubRepoUrlWithGitSuffix(): void
    {
        $result = parseGitHubRepoUrl('https://github.com/owner/repo.git');
        $this->assertNotNull($result);
        $this->assertEquals('owner', $result['owner']);
        $this->assertEquals('repo', $result['repo']);
    }

    public function testParseGitHubRepoUrlWithTrailingSlash(): void
    {
        $result = parseGitHubRepoUrl('https://github.com/org/repo/');
        $this->assertNotNull($result);
        $this->assertEquals('org', $result['owner']);
        $this->assertEquals('repo', $result['repo']);
    }

    public function testParseGitHubRepoUrlWithSubpath(): void
    {
        $result = parseGitHubRepoUrl('https://github.com/org/repo/tree/main/src');
        $this->assertNotNull($result);
        $this->assertEquals('org', $result['owner']);
        $this->assertEquals('repo', $result['repo']);
    }

    public function testParseGitHubRepoUrlReturnsNullForNonGitHub(): void
    {
        $this->assertNull(parseGitHubRepoUrl('https://gitlab.com/org/repo'));
        $this->assertNull(parseGitHubRepoUrl('https://example.com'));
        $this->assertNull(parseGitHubRepoUrl('not a url'));
        $this->assertNull(parseGitHubRepoUrl(''));
    }

    public function testParseGitHubRepoUrlWithQueryString(): void
    {
        $result = parseGitHubRepoUrl('https://github.com/org/repo?tab=readme');
        $this->assertNotNull($result);
        $this->assertEquals('org', $result['owner']);
        $this->assertEquals('repo', $result['repo']);
    }

    public function testParseGitHubRepoUrlWithFragment(): void
    {
        $result = parseGitHubRepoUrl('https://github.com/org/repo#readme');
        $this->assertNotNull($result);
        $this->assertEquals('repo', $result['repo']);
    }

    public function testTestGitHubConnectionReportsNotConfigured(): void
    {
        $result = testGitHubConnection();
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not configured', $result['message']);
    }

    public function testGitHubApiRequestReturnsNullWhenNotConfigured(): void
    {
        $result = githubApiRequest('/user');
        $this->assertNull($result);
    }

    public function testGitHubHandleColumnExistsOnPeople(): void
    {
        $columns = $this->db->query("PRAGMA table_info(people)")->fetchAll();
        $names = array_column($columns, 'name');
        $this->assertContains('github_handle', $names);
    }

    public function testRepositoryUrlColumnExistsOnCourses(): void
    {
        $columns = $this->db->query("PRAGMA table_info(_courses)")->fetchAll();
        $names = array_column($columns, 'name');
        $this->assertContains('repository_url', $names);
    }

    public function testGitHubHandleStoredAndRetrieved(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, Name, Status, github_handle) VALUES ('testuser', 'Test User', 'Active', 'octocat')");

        $stmt = $this->db->prepare("SELECT github_handle FROM people WHERE IDIR = ?");
        $stmt->execute(['testuser']);
        $this->assertEquals('octocat', $stmt->fetchColumn());
    }

    public function testRepositoryUrlStoredAndRetrieved(): void
    {
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE _courses SET repository_url = 'https://github.com/org/repo' WHERE course_id = 'COURSE001'");

        $stmt = $this->db->prepare("SELECT repository_url FROM _courses WHERE course_id = ?");
        $stmt->execute(['COURSE001']);
        $this->assertEquals('https://github.com/org/repo', $stmt->fetchColumn());
    }

    public function testGitHubHandleAuditTrigger(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, Name, Status, github_handle) VALUES ('audituser', 'Audit User', 'Active', 'myhandle')");

        $stmt = $this->db->prepare("SELECT context_json FROM audit_log WHERE entity_type = 'people' AND entity_id = 'audituser' ORDER BY id DESC LIMIT 1");
        $stmt->execute();
        $context = json_decode($stmt->fetchColumn(), true);

        $this->assertArrayHasKey('github_handle', $context);
        $this->assertEquals('myhandle', $context['github_handle']);
    }

    public function testRepositoryUrlAuditTrigger(): void
    {
        $this->loadFixture('basic_data.sql');
        $this->db->exec("UPDATE _courses SET repository_url = 'https://github.com/org/repo' WHERE course_id = 'COURSE001'");

        $stmt = $this->db->prepare("SELECT changes_json FROM audit_log WHERE entity_type = 'courses' AND entity_id = 'COURSE001' AND action = 'update' ORDER BY id DESC LIMIT 1");
        $stmt->execute();
        $changes = json_decode($stmt->fetchColumn(), true);

        $this->assertArrayHasKey('repository_url', $changes);
        $this->assertEquals('https://github.com/org/repo', $changes['repository_url']['new']);
    }

    public function testGitHubStatsColumnsExistOnPeople(): void
    {
        $columns = $this->db->query("PRAGMA table_info(people)")->fetchAll();
        $names = array_column($columns, 'name');
        $this->assertContains('github_commits', $names);
        $this->assertContains('github_prs', $names);
        $this->assertContains('github_issues', $names);
        $this->assertContains('github_last_synced', $names);
    }

    public function testGitHubStatsDefaultToZero(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, Name, Status, github_handle) VALUES ('ghuser', 'GH User', 'Active', 'octocat')");

        $stmt = $this->db->prepare("SELECT github_commits, github_prs, github_issues, github_last_synced FROM people WHERE IDIR = ?");
        $stmt->execute(['ghuser']);
        $row = $stmt->fetch();

        $this->assertEquals(0, $row['github_commits']);
        $this->assertEquals(0, $row['github_prs']);
        $this->assertEquals(0, $row['github_issues']);
        $this->assertNull($row['github_last_synced']);
    }

    public function testGitHubStatsStoredAndRetrieved(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, Name, Status, github_handle, github_commits, github_prs, github_issues, github_last_synced)
            VALUES ('ghdev', 'GH Dev', 'Active', 'devuser', 150, 25, 10, '2026-04-01 12:00:00')");

        $stmt = $this->db->prepare("SELECT github_commits, github_prs, github_issues, github_last_synced FROM people WHERE IDIR = ?");
        $stmt->execute(['ghdev']);
        $row = $stmt->fetch();

        $this->assertEquals(150, $row['github_commits']);
        $this->assertEquals(25, $row['github_prs']);
        $this->assertEquals(10, $row['github_issues']);
        $this->assertEquals('2026-04-01 12:00:00', $row['github_last_synced']);
    }

    public function testSyncGitHubUserStatsReturnsNullWhenNotConfigured(): void
    {
        $result = syncGitHubUserStats($this->db, 'testuser', 'octocat');
        $this->assertNull($result);
    }

    public function testTopContributorsQuery(): void
    {
        $this->db->exec("INSERT INTO people (IDIR, Name, Status, github_handle, github_commits, github_prs, github_issues) VALUES
            ('dev1', 'Dev One', 'Active', 'dev1gh', 100, 20, 5),
            ('dev2', 'Dev Two', 'Active', 'dev2gh', 50, 10, 3),
            ('dev3', 'Dev Three', 'Active', 'dev3gh', 200, 30, 10),
            ('nogh', 'No GitHub', 'Active', NULL, 0, 0, 0)");

        $top = $this->db->query("
            SELECT IDIR, (github_commits + github_prs + github_issues) as total_activity
            FROM people
            WHERE github_handle IS NOT NULL AND github_handle != ''
            AND github_commits + github_prs + github_issues > 0
            AND Status = 'Active'
            ORDER BY total_activity DESC
            LIMIT 3
        ")->fetchAll();

        $this->assertCount(3, $top);
        $this->assertEquals('dev3', $top[0]['IDIR']);
        $this->assertEquals(240, $top[0]['total_activity']);
        $this->assertEquals('dev1', $top[1]['IDIR']);
        $this->assertEquals('dev2', $top[2]['IDIR']);
    }
}
