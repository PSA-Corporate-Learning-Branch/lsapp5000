<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;
use RuntimeException;

/**
 * The visitor-key pepper (#424 review).
 *
 * Every hit's visitor_key is HMAC(pepper, idir). The pepper is therefore the
 * one secret that makes a key meaningful, and losing or replacing it orphans
 * every key recorded under it — silently, because nothing downstream can tell
 * a re-keyed visitor from a new one.
 */
class AnalyticsPepperTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('APP_ENCRYPTION_KEY')) {
            define('APP_ENCRYPTION_KEY', base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
        }
        require_once __DIR__ . '/../../includes/config.php';
        require_once __DIR__ . '/../../includes/app_settings.php';
        require_once __DIR__ . '/../../includes/analytics_service.php';
        // Re-bind after the require chain: db_connection.php's top-level code
        // replaces $GLOBALS['db'] on first include.
        $GLOBALS['db'] = $this->db;
    }

    public function testAnUndecryptablePepperThrowsInsteadOfMintingAReplacement(): void
    {
        // getAppSetting() returns null both for "no row" and for "row failed to
        // decrypt", so a wrong or rotated LSAPP_ENCRYPTION_KEY looked exactly
        // like a first run — and the pepper was silently replaced. Every
        // historical visitor key would be orphaned, with no rotation stamp, no
        // log line, and no way to notice until the numbers quietly changed.
        $this->db->prepare("INSERT INTO app_settings (key, value) VALUES ('analytics_pepper_encrypted', ?)")
            ->execute(['not-a-valid-sodium-box']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/could not be decrypted|LSAPP_ENCRYPTION_KEY/i');
        analyticsPepper();
    }

    public function testAnUndecryptablePepperIsNotOverwritten(): void
    {
        $this->db->prepare("INSERT INTO app_settings (key, value) VALUES ('analytics_pepper_encrypted', ?)")
            ->execute(['not-a-valid-sodium-box']);

        try {
            analyticsPepper();
        } catch (RuntimeException) {
            // expected
        }

        $stored = $this->db->query("SELECT value FROM app_settings WHERE key = 'analytics_pepper_encrypted'")->fetchColumn();
        $this->assertSame('not-a-valid-sodium-box', $stored, 'the unreadable pepper must be left alone — it may be recoverable with the right key');
    }

    public function testAFirstRunStillMintsAPepper(): void
    {
        $p = analyticsPepper();
        $this->assertNotSame('', $p);
        $this->assertSame($p, analyticsPepper(), 'and the same one on the next call');
    }
}
