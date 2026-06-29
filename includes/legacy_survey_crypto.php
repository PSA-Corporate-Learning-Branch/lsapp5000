<?php

/**
 * Legacy CHEFS survey-secret decryption.
 *
 * The legacy survey app (../lsapp) stored CHEFS form secrets encrypted with
 * OpenSSL AES-256-GCM (see lsapp/inc/encryption_helper.php). The stored blob is
 *   base64( IV[12] . tag[16] . ciphertext )
 * This helper decrypts that blob so the importer can re-encrypt the plaintext
 * with lsapp5000's libsodium scheme (encryptValue() in includes/app_settings.php).
 *
 * Pure function: the key is passed in (no getenv) so it stays unit-testable.
 */

if (!function_exists('legacyChefsDecrypt')) {
    /**
     * Decrypt a legacy AES-256-GCM secret blob.
     *
     * @param string $encryptedData Base64-encoded IV+tag+ciphertext.
     * @param string $base64Key     Base64-encoded 32-byte key.
     * @return string|null          Plaintext, or null on any failure (bad key,
     *                              wrong key, malformed/short data).
     */
    function legacyChefsDecrypt(string $encryptedData, string $base64Key): ?string
    {
        if ($encryptedData === '' || $base64Key === '') {
            return null;
        }

        $key = base64_decode($base64Key, true);
        if ($key === false || strlen($key) !== 32) {
            return null;
        }

        $combined = base64_decode($encryptedData, true);
        if ($combined === false) {
            return null;
        }

        $ivLength = (int) openssl_cipher_iv_length('aes-256-gcm'); // 12 for aes-256-gcm
        $tagLength = 16;
        if (strlen($combined) < $ivLength + $tagLength + 1) {
            return null;
        }

        $iv = substr($combined, 0, $ivLength);
        $tag = substr($combined, $ivLength, $tagLength);
        $ciphertext = substr($combined, $ivLength + $tagLength);

        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

        return $plaintext === false ? null : $plaintext;
    }
}
