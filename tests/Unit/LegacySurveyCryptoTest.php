<?php

namespace App\Tests\Unit;

use App\Tests\TestCase;

require_once __DIR__ . '/../../includes/legacy_survey_crypto.php';

class LegacySurveyCryptoTest extends TestCase
{
    /**
     * Encrypt the way the legacy survey app did
     * (lsapp/inc/encryption_helper.php): base64(IV . tag . ciphertext), AES-256-GCM.
     */
    private function legacyEncrypt(string $plaintext, string $base64Key): string
    {
        $key = base64_decode($base64Key);
        $ivLen = (int) openssl_cipher_iv_length('aes-256-gcm');
        $iv = random_bytes($ivLen);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

        return base64_encode($iv . $tag . $ciphertext);
    }

    public function testDecryptsLegacyGcmBlobRoundTrip(): void
    {
        $key = base64_encode(random_bytes(32));
        $secret = 'b305b9db-739c-4f6c-aa00-fd8e4c419477'; // 36-char CHEFS UUID

        $blob = $this->legacyEncrypt($secret, $key);

        // Sanity: 12 (IV) + 16 (tag) + 36 (ciphertext) = 64 bytes, the layout we
        // observed across all production secrets.
        $this->assertSame(64, strlen((string) base64_decode($blob)));
        $this->assertSame($secret, legacyChefsDecrypt($blob, $key));
    }

    public function testWrongKeyReturnsNull(): void
    {
        $key = base64_encode(random_bytes(32));
        $wrongKey = base64_encode(random_bytes(32));

        $blob = $this->legacyEncrypt('some-secret-value-1234567890', $key);

        $this->assertNull(legacyChefsDecrypt($blob, $wrongKey));
    }

    public function testEmptyInputsReturnNull(): void
    {
        $key = base64_encode(random_bytes(32));
        $blob = $this->legacyEncrypt('whatever-secret-value', $key);

        $this->assertNull(legacyChefsDecrypt('', $key));
        $this->assertNull(legacyChefsDecrypt($blob, ''));
    }

    public function testTooShortBlobReturnsNull(): void
    {
        $key = base64_encode(random_bytes(32));

        $this->assertNull(legacyChefsDecrypt(base64_encode('short'), $key));
    }

    public function testNon32ByteKeyReturnsNull(): void
    {
        $shortKey = base64_encode(random_bytes(16));
        $blob = $this->legacyEncrypt('secret-value-padding-here', base64_encode(random_bytes(32)));

        $this->assertNull(legacyChefsDecrypt($blob, $shortKey));
    }
}
