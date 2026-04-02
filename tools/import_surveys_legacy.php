<?php

/**
 * Import legacy survey data from JSON files into surveys.db.
 *
 * Reads config.json for survey metadata and per-form response JSON files.
 * Re-encrypts CHEFS form secrets from legacy OpenSSL (AES-256-GCM) to
 * lsapp5000's libsodium encryption.
 *
 * Usage:
 *   php tools/import_surveys_legacy.php
 *   php tools/import_surveys_legacy.php --skip-secrets   # Import without re-encrypting secrets
 *
 * Environment:
 *   CHEFS_ENCRYPTION_KEY    - Legacy encryption key (base64, for decrypting old secrets)
 *   LSAPP_ENCRYPTION_KEY    - lsapp5000 encryption key (base64, for re-encrypting)
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/surveys_db.php';
require_once __DIR__ . '/../includes/app_settings.php';

$skipSecrets = in_array('--skip-secrets', $argv ?? []);

echo "=== Legacy Survey Import ===\n\n";

$dataDir = __DIR__ . '/../legacy-data/surveys/';
$configFile = $dataDir . 'config.json';

if (!file_exists($configFile)) {
    echo "ERROR: config.json not found at $configFile\n";
    exit(1);
}

$config = json_decode(file_get_contents($configFile), true);
if (!$config) {
    echo "ERROR: Could not parse config.json\n";
    exit(1);
}

echo "Found " . count($config) . " surveys in config.json\n";

// Legacy decryption (OpenSSL AES-256-GCM)
function legacyDecrypt(string $encryptedData): ?string
{
    $key = getenv('CHEFS_ENCRYPTION_KEY');
    if (!$key) {
        return null;
    }
    $key = base64_decode($key);
    $combined = base64_decode($encryptedData);
    if ($combined === false) {
        return null;
    }
    $ivLength = openssl_cipher_iv_length('aes-256-gcm');
    $tagLength = 16;
    if (strlen($combined) < $ivLength + $tagLength) {
        return null;
    }
    $iv = substr($combined, 0, $ivLength);
    $tag = substr($combined, $ivLength, $tagLength);
    $ciphertext = substr($combined, $ivLength + $tagLength);
    $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $plaintext !== false ? $plaintext : null;
}

$db = getSurveysDb();

// Import surveys
$surveyStmt = $db->prepare("
    INSERT OR IGNORE INTO surveys
    (form_id, name, description, slug, status, course_id, form_secret_encrypted,
     published_version, published_version_id, questions_json,
     last_chefs_updated_at, last_responses_synced_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
");

$imported = 0;
$secretsReEncrypted = 0;
$secretsSkipped = 0;

foreach ($config as $survey) {
    $formId = $survey['formId'] ?? '';
    if (!$formId) {
        continue;
    }

    // Handle secret re-encryption
    $newSecret = null;
    $oldSecret = $survey['formSecret'] ?? '';
    if ($oldSecret && !$skipSecrets) {
        $plaintext = legacyDecrypt($oldSecret);
        if ($plaintext) {
            $newSecret = encryptValue($plaintext);
            // Verify round-trip
            $verify = decryptValue($newSecret);
            if ($verify !== $plaintext) {
                echo "  WARNING: Re-encryption verification failed for $formId\n";
                $newSecret = null;
            } else {
                $secretsReEncrypted++;
            }
        } else {
            echo "  WARNING: Could not decrypt secret for $formId (missing CHEFS_ENCRYPTION_KEY?)\n";
            $secretsSkipped++;
        }
    } elseif ($oldSecret) {
        $secretsSkipped++;
    }

    $questionsJson = !empty($survey['questions']) ? json_encode($survey['questions']) : null;
    $lastSynced = !empty($survey['lastResponsesUpdated'])
        ? date('Y-m-d H:i:s', (int)$survey['lastResponsesUpdated'])
        : null;

    $surveyStmt->execute([
        $formId,
        $survey['name'] ?? '',
        $survey['description'] ?? '',
        $survey['slug'] ?? '',
        $survey['status'] ?? 'pending',
        $survey['courseId'] ?? null,
        $newSecret,
        $survey['publishedVersion'] ?? null,
        $survey['publishedVersionId'] ?? null,
        $questionsJson,
        $survey['lastUpdated'] ?? null,
        $lastSynced,
    ]);

    if ($surveyStmt->rowCount() > 0) {
        $imported++;
    }
}

echo "Surveys imported: $imported\n";
echo "Secrets re-encrypted: $secretsReEncrypted\n";
if ($secretsSkipped > 0) {
    echo "Secrets skipped: $secretsSkipped" . ($skipSecrets ? ' (--skip-secrets)' : ' (missing CHEFS_ENCRYPTION_KEY)') . "\n";
}

// Build form_id to survey.id mapping
$idMap = [];
foreach ($db->query("SELECT id, form_id FROM surveys")->fetchAll() as $row) {
    $idMap[$row['form_id']] = $row['id'];
}

// Import responses
echo "\nImporting responses...\n";
$responseStmt = $db->prepare("
    INSERT OR IGNORE INTO responses
    (survey_id, submission_id, confirmation_id, class_code, course_code, submitted_at, response_json)
    VALUES (?, ?, ?, ?, ?, ?, ?)
");

$totalResponses = 0;
$filesProcessed = 0;
$responseFiles = glob($dataDir . '*.json');

$db->beginTransaction();
try {
    foreach ($responseFiles as $file) {
        $basename = basename($file, '.json');
        // Skip config files
        if ($basename === 'config' || $basename === 'config-backup') {
            continue;
        }
        if (!isset($idMap[$basename])) {
            continue;
        }

        $surveyId = $idMap[$basename];
        $responses = json_decode(file_get_contents($file), true);
        if (!$responses || !is_array($responses)) {
            continue;
        }

        $count = 0;
        foreach ($responses as $response) {
            $submissionId = $response['form']['submissionId'] ?? '';
            if (!$submissionId) {
                continue;
            }

            $responseStmt->execute([
                $surveyId,
                $submissionId,
                $response['form']['confirmationId'] ?? null,
                $response['classCode'] ?? null,
                $response['courseCode'] ?? null,
                $response['form']['submittedAt'] ?? $response['form']['createdAt'] ?? date('Y-m-d'),
                json_encode($response),
            ]);
            $count += $responseStmt->rowCount();
        }

        $totalResponses += $count;
        $filesProcessed++;
        if ($filesProcessed % 10 === 0) {
            echo "  Processed $filesProcessed files...\n";
        }
    }
    $db->commit();
} catch (Exception $e) {
    $db->rollBack();
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}

echo "Response files processed: $filesProcessed\n";
echo "Responses imported: $totalResponses\n";

echo "\nImport complete.\n";
