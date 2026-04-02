<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class DemographicClientTest extends TestCase
{
    private string|false $previousErrorLog = false;
    private ?string $errorLogPath = null;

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

        $this->previousErrorLog = ini_get('error_log');
        $this->errorLogPath = tempnam(sys_get_temp_dir(), 'lsapp-demographic-test-');
        if ($this->errorLogPath !== false) {
            ini_set('error_log', $this->errorLogPath);
        }
    }

    protected function tearDown(): void
    {
        if ($this->previousErrorLog !== false) {
            ini_set('error_log', $this->previousErrorLog);
        }
        if ($this->errorLogPath && file_exists($this->errorLogPath)) {
            unlink($this->errorLogPath);
        }

        parent::tearDown();
    }

    public function testExtractDisplayNameFromFirstLastFields(): void
    {
        $record = ['first_name' => 'Allan', 'last_name' => 'Haggett', 'name' => 'Haggett,Allan'];
        $this->assertEquals('Allan Haggett', extractDisplayName($record));
    }

    public function testExtractDisplayNameFallsBackToCommaFormat(): void
    {
        $record = ['name' => 'Haggett,Allan'];
        $this->assertEquals('Allan Haggett', extractDisplayName($record));
    }

    public function testExtractDisplayNameWithSpaces(): void
    {
        $record = ['name' => 'Smith, Jane'];
        $this->assertEquals('Jane Smith', extractDisplayName($record));
    }

    public function testExtractFirstName(): void
    {
        $record = ['first_name' => 'Allan', 'name' => 'Haggett,Allan'];
        $this->assertEquals('Allan', extractFirstName($record));
    }

    public function testExtractFirstNameFallback(): void
    {
        $record = ['name' => 'Haggett,Allan'];
        $this->assertEquals('Allan', extractFirstName($record));
    }

    public function testExtractLastName(): void
    {
        $record = ['last_name' => 'Haggett', 'name' => 'Haggett,Allan'];
        $this->assertEquals('Haggett', extractLastName($record));
    }

    public function testExtractLastNameFallback(): void
    {
        $record = ['name' => 'Haggett,Allan'];
        $this->assertEquals('Haggett', extractLastName($record));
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

    public function testExtractEmailFromApiField(): void
    {
        $record = ['email' => 'Allan.Haggett@gov.bc.ca', 'name' => 'Haggett,Allan'];
        $this->assertEquals('Allan.Haggett@gov.bc.ca', extractEmail($record));
    }

    public function testExtractEmailPrefersApiFieldOverName(): void
    {
        $record = ['email' => 'real.email@gov.bc.ca', 'name' => 'Haggett,Allan'];
        $this->assertEquals('real.email@gov.bc.ca', extractEmail($record));
    }

    public function testExtractEmailFallsBackToName(): void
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

    public function testResolveTeamFromBranchDirectMatch(): void
    {
        $result = resolveTeamFromBranch('Corp Learning - Ops & Tech');
        $this->assertEquals('Operations', $result);
    }

    public function testResolveTeamFromBranchPeopleLeaders(): void
    {
        $result = resolveTeamFromBranch('Corp Learning - People Leaders');
        $this->assertEquals('Leaders', $result);
    }

    public function testResolveTeamFromBranchPreservesChildTeam(): void
    {
        // Person is in Coaching (child of Leaders) and API says "People Leaders"
        // They should stay in Coaching
        $result = resolveTeamFromBranch('Corp Learning - People Leaders', 'Coaching');
        $this->assertEquals('Coaching', $result);
    }

    public function testResolveTeamFromBranchPreservesLeadershipDev(): void
    {
        $result = resolveTeamFromBranch('Corp Learning - People Leaders', 'LeadershipDev');
        $this->assertEquals('LeadershipDev', $result);
    }

    public function testResolveTeamFromBranchAssignsLeadersWhenNotInChild(): void
    {
        // Person has no role or a different role — should get Leaders
        $result = resolveTeamFromBranch('Corp Learning - People Leaders', 'Operations');
        $this->assertEquals('Leaders', $result);
    }

    public function testResolveTeamFromBranchNullForUnknown(): void
    {
        $result = resolveTeamFromBranch('Some Unknown Branch');
        $this->assertNull($result);
    }

    public function testResolveTeamFromBranchNoCurrentRole(): void
    {
        $result = resolveTeamFromBranch('Corp Learning - All EEs', null);
        $this->assertEquals('Employees', $result);
    }

    public function testResolveEmplStatusActive(): void
    {
        $result = resolveEmplStatus('A');
        $this->assertEquals('Active', $result['status']);
        $this->assertNull($result['flag']);
    }

    public function testResolveEmplStatusOnHold(): void
    {
        $result = resolveEmplStatus('P');
        $this->assertEquals('On Hold', $result['status']);
        $this->assertNull($result['flag']);
    }

    public function testResolveEmplStatusTerminated(): void
    {
        $result = resolveEmplStatus('T');
        $this->assertEquals('Active', $result['status']);
        $this->assertEquals('empl_status_T', $result['flag']);
    }

    public function testResolveEmplStatusInactive(): void
    {
        $result = resolveEmplStatus('I');
        $this->assertEquals('Active', $result['status']);
        $this->assertEquals('empl_status_I', $result['flag']);
    }

    public function testResolveEmplStatusUnknown(): void
    {
        $result = resolveEmplStatus('X');
        $this->assertEquals('Active', $result['status']);
        $this->assertEquals('empl_status_X', $result['flag']);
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
