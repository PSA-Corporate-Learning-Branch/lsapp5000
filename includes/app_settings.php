<?php

/**
 * Application Settings Service
 *
 * Provides encrypted storage for sensitive configuration values (API tokens, etc.)
 * using the app_settings table. Encryption uses libsodium (XSalsa20-Poly1305).
 *
 * Requires the LSAPP_ENCRYPTION_KEY environment variable (base64-encoded 32-byte key).
 *
 * Generate a key with:
 *   php -r "echo base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));"
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db_connection.php';

/**
 * Check if the encryption key is configured
 */
function isEncryptionConfigured(): bool
{
    return defined('APP_ENCRYPTION_KEY') && APP_ENCRYPTION_KEY !== '';
}

/**
 * Encrypt a plaintext value using libsodium
 *
 * @param string $plaintext The value to encrypt
 * @return string Base64-encoded nonce + ciphertext
 * @throws RuntimeException if encryption key is not configured
 */
function encryptValue(string $plaintext): string
{
    if (!isEncryptionConfigured()) {
        throw new RuntimeException('LSAPP_ENCRYPTION_KEY environment variable is not set');
    }

    $key = base64_decode(APP_ENCRYPTION_KEY);
    if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('APP_ENCRYPTION_KEY must be exactly ' . SODIUM_CRYPTO_SECRETBOX_KEYBYTES . ' bytes (base64 encoded)');
    }

    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $key);

    // Clear sensitive data from memory
    sodium_memzero($key);

    return base64_encode($nonce . $ciphertext);
}

/**
 * Decrypt an encrypted value
 *
 * @param string $stored Base64-encoded nonce + ciphertext
 * @return string|null The decrypted plaintext, or null on failure
 */
function decryptValue(string $stored): ?string
{
    if (!isEncryptionConfigured()) {
        return null;
    }

    $key = base64_decode(APP_ENCRYPTION_KEY);
    if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        sodium_memzero($key);
        return null;
    }

    $decoded = base64_decode($stored);
    if ($decoded === false || strlen($decoded) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        sodium_memzero($key);
        return null;
    }

    $nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $ciphertext = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

    $plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, $key);
    sodium_memzero($key);

    return $plaintext === false ? null : $plaintext;
}

/**
 * Get an application setting value
 *
 * Keys ending in '_encrypted' are automatically decrypted.
 *
 * @param string $key The setting key
 * @return string|null The setting value, or null if not found
 */
function getAppSetting(string $key): ?string
{
    global $db;

    try {
        $stmt = $db->prepare("SELECT value FROM app_settings WHERE key = :key");
        $stmt->execute([':key' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        // Auto-decrypt encrypted keys
        if (str_ends_with($key, '_encrypted')) {
            return decryptValue($row['value']);
        }

        return $row['value'];
    } catch (PDOException $e) {
        app_log('error', 'Failed to get app setting', ['key' => $key, 'error' => $e->getMessage()]);
        return null;
    }
}

/**
 * Does a setting row exist?
 *
 * getAppSetting() returns null both for "no such key" and for "stored but
 * could not be decrypted", which are very different situations for a secret:
 * the first invites minting a new one, the second means the key is wrong and
 * minting would destroy whatever the old value protected.
 */
function appSettingExists(string $key): bool
{
    global $db;

    try {
        $stmt = $db->prepare("SELECT 1 FROM app_settings WHERE key = :key");
        $stmt->execute([':key' => $key]);
        return $stmt->fetchColumn() !== false;
    } catch (PDOException $e) {
        app_log('error', 'Failed to check app setting', ['key' => $key, 'error' => $e->getMessage()]);
        return false;
    }
}

/**
 * Set an application setting value
 *
 * Keys ending in '_encrypted' are automatically encrypted before storage.
 *
 * @param string $key The setting key
 * @param string $value The setting value
 * @return bool True on success
 */
function setAppSetting(string $key, string $value): bool
{
    global $db;

    try {
        // Auto-encrypt for encrypted keys
        $storedValue = $value;
        if (str_ends_with($key, '_encrypted')) {
            $storedValue = encryptValue($value);
        }

        $stmt = $db->prepare("INSERT OR REPLACE INTO app_settings (key, value) VALUES (:key, :value)");
        $stmt->execute([':key' => $key, ':value' => $storedValue]);
        return true;
    } catch (Exception $e) {
        app_log('error', 'Failed to set app setting', ['key' => $key, 'error' => $e->getMessage()]);
        return false;
    }
}

/**
 * Delete an application setting
 *
 * @param string $key The setting key
 * @return bool True on success
 */
function deleteAppSetting(string $key): bool
{
    global $db;

    try {
        $stmt = $db->prepare("DELETE FROM app_settings WHERE key = :key");
        $stmt->execute([':key' => $key]);
        return true;
    } catch (PDOException $e) {
        app_log('error', 'Failed to delete app setting', ['key' => $key, 'error' => $e->getMessage()]);
        return false;
    }
}
