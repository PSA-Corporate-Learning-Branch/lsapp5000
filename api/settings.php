<?php

/**
 * Settings API Endpoint
 *
 * Superadmin only. Manage app_settings key-value store.
 * Encrypted values (keys ending in _encrypted) are masked in GET responses.
 *
 * GET            — List all settings (encrypted values masked)
 * GET ?id=key    — Single setting value
 * PUT/PATCH ?id= — Set a setting value
 * DELETE ?id=    — Delete a setting
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../includes/app_settings.php';

apiRequireMethod('GET', 'PUT', 'PATCH', 'DELETE');
apiRequireAuth(true); // superadmin only

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            getSetting($id);
        } else {
            listSettings();
        }
        break;
    case 'PUT':
        setSetting($id);
        break;
    case 'PATCH':
        setSetting($id);
        break;
    case 'DELETE':
        removeSetting($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listSettings(): void
{
    global $db;

    $rows = $db->query("SELECT key, value FROM app_settings ORDER BY key")->fetchAll(PDO::FETCH_ASSOC);

    // Mask encrypted values
    foreach ($rows as &$row) {
        if (str_ends_with($row['key'], '_encrypted')) {
            $row['value'] = '********';
            $row['encrypted'] = true;
        } else {
            $row['encrypted'] = false;
        }
    }
    unset($row);

    apiSuccess($rows);
}

function getSetting(string $key): void
{
    $value = getAppSetting($key);

    if ($value === null) {
        apiError('Setting not found', 404);
    }

    $isEncrypted = str_ends_with($key, '_encrypted');

    apiSuccess([
        'key' => $key,
        'value' => $isEncrypted ? '********' : $value,
        'encrypted' => $isEncrypted,
        'decrypted_length' => $isEncrypted ? strlen($value) : null,
    ]);
}

function setSetting(?string $key): void
{
    if (!$key) {
        apiError('Setting key is required (?id=key)', 422);
    }

    $body = apiJsonBody();
    $value = $body['value'] ?? null;

    if ($value === null) {
        apiError('value is required in request body', 422);
    }

    $success = setAppSetting($key, (string) $value);

    if (!$success) {
        apiError('Failed to save setting', 500);
    }

    apiSuccess([
        'key' => $key,
        'message' => 'Setting saved',
        'encrypted' => str_ends_with($key, '_encrypted'),
    ]);
}

function removeSetting(?string $key): void
{
    if (!$key) {
        apiError('Setting key is required (?id=key)', 422);
    }

    $success = deleteAppSetting($key);

    if (!$success) {
        apiError('Failed to delete setting', 500);
    }

    apiSuccess(['key' => $key, 'message' => 'Setting deleted']);
}
