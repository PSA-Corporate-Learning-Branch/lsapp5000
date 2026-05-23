<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class AuthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadFixture('basic_data.sql');

        // Make the test DB available as the global $db that auth.php expects
        $GLOBALS['db'] = $this->db;
        global $db;
        $db = $this->db;

        // Start a clean session
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $_SESSION = [];

        // Clear server vars
        unset($_SERVER['REMOTE_USER']);
        unset($_SERVER['PHP_AUTH_USER']);

        // Load auth functions (only once)
        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/auth.php';
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        unset($_SERVER['REMOTE_USER']);
        unset($_SERVER['PHP_AUTH_USER']);
        parent::tearDown();
    }

    public function testGetAuthenticatedUserReturnsNullWithNoRemoteUser(): void
    {
        $this->assertNull(getAuthenticatedUser());
    }

    public function testGetAuthenticatedUserStripsIdirPrefix(): void
    {
        $_SERVER['REMOTE_USER'] = 'IDIR\\testuser';
        $this->assertEquals('testuser', getAuthenticatedUser());
    }

    public function testGetAuthenticatedUserHandlesLowercaseIdirPrefix(): void
    {
        $_SERVER['REMOTE_USER'] = 'idir\\testuser';
        $this->assertEquals('testuser', getAuthenticatedUser());
    }

    public function testGetAuthenticatedUserWithoutPrefix(): void
    {
        $_SERVER['REMOTE_USER'] = 'plainuser';
        $this->assertEquals('plainuser', getAuthenticatedUser());
    }

    public function testNormalizeIdirStripsPrefixAndLowercases(): void
    {
        $this->assertSame('testuser', normalizeIdir('IDIR\\TestUser'));
        $this->assertSame('testuser', normalizeIdir('testuser'));
    }

    public function testIdirEqualsIgnoresPrefixAndCase(): void
    {
        $this->assertTrue(idirEquals('IDIR\\TESTUSER', 'testuser'));
        $this->assertTrue(idirEquals('idir\\testuser', 'TESTUSER'));
        $this->assertFalse(idirEquals('testuser', 'otheruser'));
    }

    public function testGetAuthenticatedUserFallsBackToPhpAuthUserInTestMode(): void
    {
        $_SERVER['PHP_AUTH_USER'] = 'IDIR\\fallbackuser';
        $this->assertEquals('fallbackuser', getAuthenticatedUser());
    }

    public function testGetUserDataReturnsDataForExistingUser(): void
    {
        $userData = getUserData('TEST001');
        $this->assertIsArray($userData);
        $this->assertEquals('TEST001', $userData['idir']);
        $this->assertEquals('Test User 1', $userData['name']);
        $this->assertEquals('Instructor', $userData['role']);
    }

    public function testGetUserDataReturnsFalseForNonExistentUser(): void
    {
        $result = getUserData('NONEXISTENT');
        $this->assertFalse($result);
    }

    public function testGetUserDataMatchesCaseInsensitivelyAndWithPrefix(): void
    {
        $userData = getUserData('idir\\test001');
        $this->assertIsArray($userData);
        $this->assertSame('TEST001', $userData['idir']);
    }

    public function testGetUserDataReturnsFalseForEmptyInput(): void
    {
        $result = getUserData('');
        $this->assertFalse($result);
    }

    public function testGetUserDataReturnsFalseForNull(): void
    {
        $result = getUserData(null);
        $this->assertFalse($result);
    }

    public function testGenerateCSRFTokenCreatesToken(): void
    {
        $token = generateCSRFToken();
        $this->assertNotEmpty($token);
        $this->assertEquals(64, strlen($token)); // 32 bytes = 64 hex chars
    }

    public function testGenerateCSRFTokenReturnsSameTokenInSession(): void
    {
        $token1 = generateCSRFToken();
        $token2 = generateCSRFToken();
        $this->assertEquals($token1, $token2, 'Same session should return the same token');
    }

    public function testVerifyCSRFTokenWithValidToken(): void
    {
        $token = generateCSRFToken();
        $this->assertTrue(verifyCSRFToken($token));
    }

    public function testVerifyCSRFTokenWithInvalidToken(): void
    {
        generateCSRFToken();
        $this->assertFalse(verifyCSRFToken('invalid_token'));
    }

    public function testVerifyCSRFTokenWithEmptyToken(): void
    {
        generateCSRFToken();
        $this->assertFalse(verifyCSRFToken(''));
    }

    public function testVerifyCSRFTokenWithNoSessionToken(): void
    {
        // No token generated yet
        unset($_SESSION['csrf_token']);
        $this->assertFalse(verifyCSRFToken('anytoken'));
    }

    public function testCsrfFieldReturnsHiddenInput(): void
    {
        $field = csrfField();
        $this->assertStringContainsString('type="hidden"', $field);
        $this->assertStringContainsString('name="csrf_token"', $field);
        $this->assertStringContainsString('value="', $field);
    }

    public function testGetAuthStatusReturnsExpectedKeys(): void
    {
        $status = getAuthStatus();
        $this->assertArrayHasKey('authenticated', $status);
        $this->assertArrayHasKey('username', $status);
        $this->assertArrayHasKey('name', $status);
        $this->assertArrayHasKey('super_user', $status);
        $this->assertArrayHasKey('remote_user', $status);
        $this->assertArrayHasKey('dev_mode', $status);
    }

    public function testSetTestUserSetsSessionVar(): void
    {
        // No REMOTE_USER set, so setTestUser should work
        setTestUser('IDIR\\devuser');
        $this->assertEquals('IDIR\\devuser', $_SESSION['dev_remote_user']);
    }

    public function testSetTestUserDoesNotOverrideRemoteUser(): void
    {
        $_SERVER['REMOTE_USER'] = 'IDIR\\realuser';
        setTestUser('IDIR\\devuser');
        $this->assertArrayNotHasKey('dev_remote_user', $_SESSION);
    }

    public function testClearTestUserRemovesSessionVar(): void
    {
        $_SESSION['dev_remote_user'] = 'IDIR\\devuser';
        clearTestUser();
        $this->assertArrayNotHasKey('dev_remote_user', $_SESSION);
    }

    public function testGetAuthenticatedUserPrefersCanonicalSessionUserIdir(): void
    {
        $_SESSION['authenticated'] = true;
        $_SESSION['user_idir'] = 'clan';
        $_SERVER['REMOTE_USER'] = 'IDIR\\CLAN';

        $this->assertSame('clan', getAuthenticatedUser());
    }
}
