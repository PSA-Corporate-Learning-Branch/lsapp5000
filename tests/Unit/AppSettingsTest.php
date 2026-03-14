<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

class AppSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Make the test DB available as the global $db
        $GLOBALS['db'] = $this->db;
        global $db;
        $db = $this->db;

        // Define a test encryption key (32 bytes, base64 encoded)
        if (!defined('APP_ENCRYPTION_KEY')) {
            define('APP_ENCRYPTION_KEY', base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        }

        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/app_settings.php';
    }

    public function testIsEncryptionConfiguredReturnsTrue(): void
    {
        $this->assertTrue(isEncryptionConfigured());
    }

    public function testSetAndGetPlaintextSetting(): void
    {
        setAppSetting('test_url', 'https://example.com/api');
        $this->assertEquals('https://example.com/api', getAppSetting('test_url'));
    }

    public function testGetNonExistentSettingReturnsNull(): void
    {
        $this->assertNull(getAppSetting('nonexistent_key'));
    }

    public function testSetAndGetEncryptedSetting(): void
    {
        $secret = 'my-super-secret-token-12345';
        setAppSetting('api_token_encrypted', $secret);

        // The stored value should be encrypted (not plaintext)
        $raw = $this->db->query("SELECT value FROM app_settings WHERE key = 'api_token_encrypted'")->fetchColumn();
        $this->assertNotEquals($secret, $raw, 'Token should be stored encrypted, not as plaintext');

        // But getAppSetting should return the decrypted value
        $this->assertEquals($secret, getAppSetting('api_token_encrypted'));
    }

    public function testDeleteAppSetting(): void
    {
        setAppSetting('to_delete', 'temp_value');
        $this->assertEquals('temp_value', getAppSetting('to_delete'));

        deleteAppSetting('to_delete');
        $this->assertNull(getAppSetting('to_delete'));
    }

    public function testSetAppSettingOverwritesExistingValue(): void
    {
        setAppSetting('overwrite_test', 'first');
        $this->assertEquals('first', getAppSetting('overwrite_test'));

        setAppSetting('overwrite_test', 'second');
        $this->assertEquals('second', getAppSetting('overwrite_test'));
    }

    public function testEncryptDecryptRoundTrip(): void
    {
        $plaintext = 'test-value-with-special-chars!@#$%^&*()';
        $encrypted = encryptValue($plaintext);

        $this->assertNotEquals($plaintext, $encrypted);

        $decrypted = decryptValue($encrypted);
        $this->assertEquals($plaintext, $decrypted);
    }

    public function testDecryptWithCorruptDataReturnsNull(): void
    {
        $this->assertNull(decryptValue('not-valid-base64-encrypted-data'));
    }

    public function testDecryptWithEmptyStringReturnsNull(): void
    {
        // Base64 of too-short data
        $this->assertNull(decryptValue(base64_encode('short')));
    }

    public function testSetAppSettingAuditsInsert(): void
    {
        setAppSetting('audit_test', 'value1');

        $audit = $this->db->query(
            "SELECT * FROM audit_log WHERE entity_type = 'app_settings' AND entity_id = 'audit_test' AND action = 'insert'"
        )->fetch();

        $this->assertNotFalse($audit);
        $this->assertEquals('app_settings.inserted', $audit['event_type']);
    }
}
