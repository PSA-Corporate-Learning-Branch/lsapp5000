<?php

/**
 * Survey Sync — Fetches form metadata and responses from CHEFS API.
 *
 * POST only, admin only, CSRF protected.
 * If the survey has a published version, syncs questions first.
 * Then fetches all responses and inserts new ones (dedup by submission_id).
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/surveys_db.php';
require_once __DIR__ . '/../includes/app_settings.php';

requireAuth(1);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . APP_BASE_PATH . '/surveys/');
    exit;
}

requireCSRFToken();

$base = APP_BASE_PATH;
$sDb = getSurveysDb();

$id = (int)($_POST['id'] ?? 0);
if (!$id) {
    header("Location: $base/surveys/");
    exit;
}

$survey = $sDb->prepare("SELECT * FROM surveys WHERE id = ?");
$survey->execute([$id]);
$survey = $survey->fetch();

if (!$survey || !$survey['form_secret_encrypted']) {
    $_SESSION['survey_flash'] = ['type' => 'danger', 'message' => 'Survey not found or secret not configured.'];
    header("Location: $base/surveys/");
    exit;
}

// Rate limit: 60 seconds between syncs
if ($survey['last_responses_synced_at'] && strtotime($survey['last_responses_synced_at']) > time() - 60) {
    $_SESSION['survey_flash'] = ['type' => 'warning', 'message' => 'Please wait at least 60 seconds between syncs.'];
    header("Location: $base/surveys/edit.php?id=$id");
    exit;
}

// Decrypt the CHEFS form secret
$formSecret = decryptValue($survey['form_secret_encrypted']);
if (!$formSecret) {
    $_SESSION['survey_flash'] = ['type' => 'danger', 'message' => 'Could not decrypt form secret.'];
    header("Location: $base/surveys/edit.php?id=$id");
    exit;
}

$formId = $survey['form_id'];
$authHeader = 'Basic ' . base64_encode($formId . ':' . $formSecret);

// Log sync start
$runStmt = $sDb->prepare("INSERT INTO sync_runs (survey_id, sync_type, triggered_by) VALUES (?, 'manual', ?)");
$runStmt->execute([$id, getAuthenticatedUser()]);
$runId = $sDb->lastInsertId();

$error = null;
$added = 0;
$total = 0;

try {
    // --- Sync form metadata ---
    $formUrl = "https://submit.digital.gov.bc.ca/app/api/v1/forms/$formId";
    $formData = chefsApiGet($formUrl, $authHeader);
    if ($formData) {
        $updates = [
            'name' => $formData['name'] ?? $survey['name'],
            'description' => $formData['description'] ?? $survey['description'],
            'slug' => $formData['snake'] ?? $survey['slug'],
        ];

        // Check for new published version
        $versions = $formData['versions'] ?? [];
        $publishedVersion = null;
        foreach ($versions as $v) {
            if ($v['published'] ?? false) {
                $publishedVersion = $v;
                break;
            }
        }

        if ($publishedVersion && ($publishedVersion['version'] ?? 0) !== ($survey['published_version'] ?? 0)) {
            // Fetch version schema for questions
            $versionUrl = "https://submit.digital.gov.bc.ca/app/api/v1/forms/$formId/versions/" . $publishedVersion['id'];
            $versionData = chefsApiGet($versionUrl, $authHeader);
            if ($versionData && isset($versionData['schema']['components'])) {
                $questionsMap = [];
                extractQuestions($versionData['schema']['components'], $questionsMap);
                $updates['questions_json'] = json_encode($questionsMap);
            }
            $updates['published_version'] = $publishedVersion['version'];
            $updates['published_version_id'] = $publishedVersion['id'];
        }

        $updates['last_chefs_updated_at'] = $formData['updatedAt'] ?? null;

        $setClauses = [];
        $setParams = [];
        foreach ($updates as $col => $val) {
            $setClauses[] = "$col = ?";
            $setParams[] = $val;
        }
        $setClauses[] = "updated_at = datetime('now', 'localtime')";
        $setParams[] = $id;
        $sDb->prepare("UPDATE surveys SET " . implode(', ', $setClauses) . " WHERE id = ?")->execute($setParams);
    }

    // --- Fetch responses ---
    $exportUrl = "https://submit.digital.gov.bc.ca/app/api/v1/forms/$formId/export?format=json&type=submissions";
    $responseData = chefsApiGet($exportUrl, $authHeader);

    if ($responseData && is_array($responseData)) {
        $total = count($responseData);
        $insertStmt = $sDb->prepare("
            INSERT OR IGNORE INTO responses
            (survey_id, submission_id, confirmation_id, class_code, course_code, submitted_at, response_json)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");

        $sDb->beginTransaction();
        foreach ($responseData as $resp) {
            $submissionId = $resp['form']['submissionId'] ?? '';
            if (!$submissionId) {
                continue;
            }
            $insertStmt->execute([
                $id,
                $submissionId,
                $resp['form']['confirmationId'] ?? null,
                $resp['classCode'] ?? null,
                $resp['courseCode'] ?? null,
                $resp['form']['submittedAt'] ?? $resp['form']['createdAt'] ?? date('Y-m-d'),
                json_encode($resp),
            ]);
            $added += $insertStmt->rowCount();
        }
        $sDb->commit();

        // Update last synced
        $sDb->prepare("UPDATE surveys SET last_responses_synced_at = datetime('now', 'localtime'), updated_at = datetime('now', 'localtime') WHERE id = ?")
            ->execute([$id]);
    }
} catch (Exception $e) {
    if ($sDb->inTransaction()) {
        $sDb->rollBack();
    }
    $error = $e->getMessage();
}

// Log sync completion
$sDb->prepare("UPDATE sync_runs SET completed_at = datetime('now', 'localtime'), responses_added = ?, responses_total = ?, status = ?, error_message = ? WHERE id = ?")
    ->execute([$added, $total, $error ? 'failed' : 'completed', $error, $runId]);

if ($error) {
    $_SESSION['survey_flash'] = ['type' => 'danger', 'message' => "Sync failed: $error"];
} else {
    $_SESSION['survey_flash'] = ['type' => 'success', 'message' => "Synced. $added new responses ($total total from CHEFS)."];
}

$returnUrl = trim($_POST['return_url'] ?? '');
if ($returnUrl && str_starts_with($returnUrl, $base)) {
    header("Location: $returnUrl");
} else {
    header("Location: $base/surveys/edit.php?id=$id");
}
exit;

// --- Helper functions ---

/**
 * Make an authenticated GET request to the CHEFS API.
 */
function chefsApiGet(string $url, string $authHeader): ?array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: ' . $authHeader,
            'Accept: application/json',
        ],
        CURLOPT_TIMEOUT => 30,
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200 || !$response) {
        app_log('error', 'CHEFS API request failed', ['url' => $url, 'status' => $httpCode]);
        return null;
    }

    return json_decode($response, true);
}

/**
 * Recursively extract questions from a CHEFS form schema.
 * Preserves the logic from the legacy evaluation-sync.php processVersionQuestions().
 */
function extractQuestions(array $components, array &$map): void
{
    foreach ($components as $component) {
        $type = $component['type'] ?? '';
        $key = $component['key'] ?? '';

        if (in_array($type, ['radio', 'simpletextfield', 'textarea', 'textfield'])) {
            $entry = [
                'label' => $component['label'] ?? $key,
                'inputType' => $type === 'radio' ? 'radio' : 'text',
                'values' => [],
            ];
            if ($type === 'radio' && !empty($component['values'])) {
                foreach ($component['values'] as $v) {
                    $entry['values'][$v['value']] = $v['label'];
                }
            }
            $map[$key] = $entry;
        } elseif ($type === 'simpleselectadvanced' || $type === 'select') {
            $entry = [
                'label' => $component['label'] ?? $key,
                'inputType' => 'select',
                'values' => [],
            ];
            $items = $component['data']['values'] ?? $component['values'] ?? [];
            foreach ($items as $v) {
                $entry['values'][$v['value']] = $v['label'];
            }
            $map[$key] = $entry;
        }

        // Recurse into nested components
        if (!empty($component['components'])) {
            extractQuestions($component['components'], $map);
        }
        if (!empty($component['columns'])) {
            foreach ($component['columns'] as $col) {
                if (!empty($col['components'])) {
                    extractQuestions($col['components'], $map);
                }
            }
        }
        if (!empty($component['rows'])) {
            foreach ($component['rows'] as $row) {
                foreach ($row as $cell) {
                    if (!empty($cell['components'])) {
                        extractQuestions($cell['components'], $map);
                    }
                }
            }
        }
    }
}
