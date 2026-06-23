<?php

/**
 * Import / repair legacy survey data in surveys.db.
 *
 * Reads the live legacy survey data (config.json + per-form response JSON) from
 * the sibling legacy app at ../lsapp/data/surveys/ and:
 *   - re-encrypts each CHEFS form secret from the legacy OpenSSL (AES-256-GCM)
 *     scheme into lsapp5000's libsodium scheme,
 *   - upserts surveys by form_id (inserts new ones; on existing rows fills the
 *     secret only where empty, syncs status, and backfills empty metadata only),
 *   - imports any responses not already present (dedup by submission_id).
 *
 * Idempotent: safe to run repeatedly. Used both by scripts/setup.sh (fresh
 * import) and as the one-off repair when secrets are missing.
 *
 * Usage:
 *   php tools/import_surveys_legacy.php                 # apply
 *   php tools/import_surveys_legacy.php --dry-run       # preview, write nothing
 *   php tools/import_surveys_legacy.php --skip-secrets  # import without secrets
 *   php tools/import_surveys_legacy.php --data-dir=/path/to/surveys/
 *
 * Environment:
 *   CHEFS_ENCRYPTION_KEY  legacy key (base64) to DECRYPT old secrets
 *   LSAPP_ENCRYPTION_KEY  lsapp5000 key (base64) to RE-ENCRYPT (already used by the app)
 *
 * The legacy secrets were encrypted on the legacy server with that server's
 * CHEFS_ENCRYPTION_KEY, so only that exact key can decrypt them. A wrong/missing
 * key is reported loudly and the secret is left untouched — never silently nulled.
 */

require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/surveys_db.php';
require_once __DIR__ . '/../includes/app_settings.php';
require_once __DIR__ . '/../includes/legacy_survey_crypto.php';

$argvList = $argv ?? [];
$skipSecrets = in_array('--skip-secrets', $argvList, true);
$dryRun = in_array('--dry-run', $argvList, true);

// Default to the sibling legacy app. Both folders live in the same parent
// directory locally and on the server, so this resolves in both places.
$dataDir = __DIR__ . '/../../lsapp/data/surveys/';
foreach ($argvList as $arg) {
    if (str_starts_with($arg, '--data-dir=')) {
        $dataDir = substr($arg, strlen('--data-dir='));
    }
}
$dataDir = rtrim($dataDir, "/\\") . '/';

$mode = $dryRun ? 'DRY-RUN' : 'APPLY';
echo "=== Legacy Survey Import ($mode) ===\n\n";
echo "Data dir: $dataDir\n";

$configFile = $dataDir . 'config.json';
if (!file_exists($configFile)) {
    echo "\nNOTE: config.json not found at $configFile\n";
    echo "Skipping survey import (legacy data not present on this machine).\n";
    exit(0);
}

$config = json_decode((string) file_get_contents($configFile), true);
if (!is_array($config)) {
    echo "\nERROR: Could not parse config.json\n";
    exit(1);
}

echo "Found " . count($config) . " surveys in config.json\n\n";

// --- Secret key preflight -------------------------------------------------
$chefsKey = trim((string) getenv('CHEFS_ENCRYPTION_KEY'));
$secretsPossible = !$skipSecrets && $chefsKey !== '' && isEncryptionConfigured();

if ($skipSecrets) {
    echo "Secrets: skipped (--skip-secrets)\n\n";
} elseif ($chefsKey === '') {
    echo "Secrets: WARNING — CHEFS_ENCRYPTION_KEY not set; secrets will be left empty.\n\n";
} elseif (!isEncryptionConfigured()) {
    echo "Secrets: WARNING — LSAPP_ENCRYPTION_KEY not configured; cannot re-encrypt.\n\n";
} else {
    // Verify the key actually decrypts a sample secret before trusting it, so a
    // wrong key fails loudly instead of silently leaving every secret empty.
    $sampleOk = null;
    foreach ($config as $s) {
        if (is_array($s) && !empty($s['formSecret'])) {
            $sampleOk = legacyChefsDecrypt((string) $s['formSecret'], $chefsKey) !== null;
            break;
        }
    }
    if ($sampleOk === false) {
        echo "Secrets: ERROR — CHEFS_ENCRYPTION_KEY did not decrypt a sample secret.\n";
        echo "         The key is wrong or the data format is unexpected. Aborting so\n";
        echo "         secrets are not silently left empty.\n";
        exit(1);
    }
    echo "Secrets: key check OK — secrets will be re-encrypted.\n\n";
}

$db = getSurveysDb();

// --- Backup before modifying a populated DB (the repair case) --------------
$existingCount = (int) $db->query("SELECT COUNT(*) FROM surveys")->fetchColumn();
if (!$dryRun && $existingCount > 0) {
    $backup = SURVEYS_DB_PATH . '.bak-' . date('Ymd-His');
    if (!copy(SURVEYS_DB_PATH, $backup)) {
        echo "ERROR: could not create backup at $backup\n";
        exit(1);
    }
    echo "Backup: $backup\n\n";
}

// Existing rows keyed by form_id.
$existing = [];
foreach ($db->query("SELECT * FROM surveys")->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $existing[$row['form_id']] = $row;
}

$insertStmt = $db->prepare("
    INSERT INTO surveys
    (form_id, name, description, slug, status, course_id, form_secret_encrypted,
     published_version, published_version_id, questions_json,
     last_chefs_updated_at, last_responses_synced_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
");

$inserted = 0;
$updated = 0;
$unchanged = 0;
$secretsSet = 0;
$secretsFailed = [];
$statusFlips = [];

if (!$dryRun) {
    $db->beginTransaction();
}

foreach ($config as $survey) {
    if (!is_array($survey)) {
        continue;
    }
    $formId = (string) ($survey['formId'] ?? '');
    if ($formId === '') {
        continue;
    }

    // Re-key the secret if we can.
    $newSecret = null;
    $oldSecret = (string) ($survey['formSecret'] ?? '');
    if ($oldSecret !== '' && $secretsPossible) {
        $plaintext = legacyChefsDecrypt($oldSecret, $chefsKey);
        if ($plaintext === null) {
            $secretsFailed[] = $formId;
        } else {
            $candidate = encryptValue($plaintext);
            if (decryptValue($candidate) !== $plaintext) {
                $secretsFailed[] = $formId; // round-trip verification failed
            } else {
                $newSecret = $candidate;
            }
        }
    }

    $questionsJson = !empty($survey['questions']) ? (json_encode($survey['questions']) ?: null) : null;
    $lastSynced = !empty($survey['lastResponsesUpdated'])
        ? date('Y-m-d H:i:s', (int) $survey['lastResponsesUpdated'])
        : null;
    $legacyStatus = (string) ($survey['status'] ?? 'pending');

    if (!isset($existing[$formId])) {
        // New survey → full insert.
        if (!$dryRun) {
            $insertStmt->execute([
                $formId,
                $survey['name'] ?? '',
                $survey['description'] ?? '',
                $survey['slug'] ?? '',
                $legacyStatus,
                $survey['courseId'] ?? null,
                $newSecret,
                $survey['publishedVersion'] ?? null,
                $survey['publishedVersionId'] ?? null,
                $questionsJson,
                $survey['lastUpdated'] ?? null,
                $lastSynced,
            ]);
        }
        $inserted++;
        if ($newSecret !== null) {
            $secretsSet++;
        }
        echo "  + INSERT $formId  " . ($survey['name'] ?? '') . "\n";
        continue;
    }

    // Existing survey → targeted upsert.
    $row = $existing[$formId];
    $changes = [];

    // Fill the secret only where currently empty (keeps the run idempotent).
    $hasSecret = !empty($row['form_secret_encrypted']);
    if ($newSecret !== null && !$hasSecret) {
        $changes['form_secret_encrypted'] = $newSecret;
        $secretsSet++;
    }

    // Sync status to legacy.
    if ($legacyStatus !== (string) $row['status']) {
        $changes['status'] = $legacyStatus;
        $statusFlips[] = "$formId: {$row['status']} -> $legacyStatus";
    }

    // Backfill metadata only where the existing value is empty (never clobber
    // anything the app has synced from CHEFS since the original import).
    $backfill = [
        'name' => $survey['name'] ?? '',
        'slug' => $survey['slug'] ?? '',
        'course_id' => $survey['courseId'] ?? '',
        'published_version' => $survey['publishedVersion'] ?? null,
        'published_version_id' => $survey['publishedVersionId'] ?? '',
        'questions_json' => $questionsJson,
    ];
    foreach ($backfill as $col => $val) {
        $current = $row[$col] ?? null;
        $currentEmpty = ($current === null || $current === '');
        $valEmpty = ($val === null || $val === '');
        if ($currentEmpty && !$valEmpty) {
            $changes[$col] = $val;
        }
    }

    if (!$changes) {
        $unchanged++;
        continue;
    }

    if (!$dryRun) {
        $setClauses = [];
        $params = [];
        foreach ($changes as $col => $val) {
            $setClauses[] = "$col = ?";
            $params[] = $val;
        }
        $setClauses[] = "updated_at = datetime('now', 'localtime')";
        $params[] = $row['id'];
        $db->prepare("UPDATE surveys SET " . implode(', ', $setClauses) . " WHERE id = ?")->execute($params);
    }
    $updated++;
    echo "  ~ UPDATE $formId  (" . implode(', ', array_keys($changes)) . ")\n";
}

if (!$dryRun) {
    $db->commit();
}

echo "\nSurveys inserted:  $inserted\n";
echo "Surveys updated:   $updated\n";
echo "Surveys unchanged: $unchanged\n";
echo "Secrets set:       $secretsSet\n";
if ($statusFlips) {
    echo "Status changes (" . count($statusFlips) . "):\n";
    foreach ($statusFlips as $flip) {
        echo "  $flip\n";
    }
}
if ($secretsFailed) {
    echo "SECRETS FAILED to decrypt (" . count($secretsFailed) . "): " . implode(', ', $secretsFailed) . "\n";
}

// --- Responses ------------------------------------------------------------
echo "\nImporting responses...\n";

// Fresh id map (includes any rows just inserted on apply).
$idMap = [];
foreach ($db->query("SELECT id, form_id FROM surveys")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $idMap[$r['form_id']] = (int) $r['id'];
}

$responseStmt = $db->prepare("
    INSERT OR IGNORE INTO responses
    (survey_id, submission_id, confirmation_id, class_code, course_code, submitted_at, response_json)
    VALUES (?, ?, ?, ?, ?, ?, ?)
");

$responsesAdded = 0;
$filesProcessed = 0;

if (!$dryRun) {
    $db->beginTransaction();
}
try {
    foreach ($config as $survey) {
        if (!is_array($survey)) {
            continue;
        }
        $formId = (string) ($survey['formId'] ?? '');
        if ($formId === '') {
            continue;
        }
        $file = $dataDir . $formId . '.json';
        if (!is_file($file)) {
            continue;
        }
        $responses = json_decode((string) file_get_contents($file), true);
        if (!is_array($responses)) {
            continue;
        }
        $filesProcessed++;

        // Parse each response into a row tuple once (reused for count or insert).
        $rows = [];
        foreach ($responses as $resp) {
            if (!is_array($resp)) {
                continue;
            }
            $form = is_array($resp['form'] ?? null) ? $resp['form'] : [];
            $submissionId = (string) ($form['submissionId'] ?? '');
            if ($submissionId === '') {
                continue;
            }
            $rows[] = [
                $submissionId,
                $form['confirmationId'] ?? null,
                $resp['classCode'] ?? null,
                $resp['courseCode'] ?? null,
                $form['submittedAt'] ?? $form['createdAt'] ?? date('Y-m-d'),
                json_encode($resp),
            ];
        }

        // surveyId is null only for a brand-new survey during a dry-run (not yet
        // inserted) — in that case every response would be added.
        $surveyId = $idMap[$formId] ?? null;

        if ($dryRun) {
            $have = [];
            if ($surveyId !== null) {
                $q = $db->prepare("SELECT submission_id FROM responses WHERE survey_id = ?");
                $q->execute([$surveyId]);
                $have = array_flip($q->fetchAll(PDO::FETCH_COLUMN));
            }
            foreach ($rows as $r) {
                if (!isset($have[$r[0]])) {
                    $responsesAdded++;
                }
            }
            continue;
        }

        if ($surveyId === null) {
            continue;
        }
        foreach ($rows as $r) {
            $responseStmt->execute([$surveyId, $r[0], $r[1], $r[2], $r[3], $r[4], $r[5]]);
            $responsesAdded += $responseStmt->rowCount();
        }
    }
    if (!$dryRun) {
        $db->commit();
    }
} catch (Exception $e) {
    if (!$dryRun && $db->inTransaction()) {
        $db->rollBack();
    }
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}

echo "Response files processed: $filesProcessed\n";
echo "Responses " . ($dryRun ? 'to add' : 'imported') . ": $responsesAdded\n";

echo "\n" . ($dryRun
    ? "Dry run complete — no changes written. Re-run without --dry-run to apply.\n"
    : "Import complete.\n");
