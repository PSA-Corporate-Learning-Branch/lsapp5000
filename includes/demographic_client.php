<?php

/**
 * Demographic API Client
 *
 * Queries the PSA Analytics API to look up employee demographic information by IDIR.
 * Used during onboarding to pre-fill new user profile information.
 *
 * API credentials are stored encrypted in app_settings via the Settings page.
 */

require_once __DIR__ . '/app_settings.php';

/**
 * Query the demographic API for an employee by IDIR
 *
 * @param string $idir The IDIR username (without IDIR\ prefix)
 * @return array|null The first matching employee record, or null on failure
 */
function queryDemographicAPI(string $idir): ?array
{
    $apiUrl = getAppSetting('demographic_api_url');
    $apiToken = getAppSetting('demographic_api_token_encrypted');

    if (!$apiUrl || !$apiToken) {
        error_log("Demographic API not configured (missing URL or token)");
        return null;
    }

    // Build the full URL with the IDIR filter
    $encodedIdir = urlencode($idir);
    $url = rtrim($apiUrl, '/') . '?' . http_build_query([
        '$filter' => "IDIR eq '{$encodedIdir}'"
    ]);

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'x-cdata-authtoken: ' . $apiToken,
            'Accept: application/json',
        ],
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if (curl_errno($ch)) {
        error_log("Demographic API request failed: " . curl_error($ch));
        curl_close($ch);
        return null;
    }
    curl_close($ch);

    if ($httpCode !== 200) {
        error_log("Demographic API returned HTTP $httpCode: $response");
        return null;
    }

    $data = json_decode($response, true);
    if (!is_array($data)) {
        error_log("Demographic API returned invalid JSON");
        return null;
    }

    // The API returns an array of records; if wrapped in a 'value' key, unwrap
    if (isset($data['value']) && is_array($data['value'])) {
        $data = $data['value'];
    }

    // Return the first matching record
    return $data[0] ?? null;
}

/**
 * Extract a display-friendly name from the API response
 *
 * The API returns "Last,First" format. Convert to "First Last".
 *
 * @param array $record The API record
 * @return string The formatted name
 */
function extractDisplayName(array $record): string
{
    $name = $record['name'] ?? '';

    if (str_contains($name, ',')) {
        $parts = explode(',', $name, 2);
        return trim($parts[1]) . ' ' . trim($parts[0]);
    }

    return $name;
}

/**
 * Extract an email address from the API response
 *
 * Constructs from name fields if not directly available.
 *
 * @param array $record The API record
 * @return string The email address
 */
function extractEmail(array $record): string
{
    // The API doesn't seem to have a direct email field for the employee,
    // but we can construct it from first/last name
    $name = $record['name'] ?? '';
    if (str_contains($name, ',')) {
        $parts = explode(',', $name, 2);
        $last = trim($parts[0]);
        $first = trim($parts[1]);
        return "$first.$last@gov.bc.ca";
    }

    return '';
}

/**
 * Test the demographic API connection with a known IDIR
 *
 * @param string $testIdir IDIR to look up for testing
 * @return array ['success' => bool, 'message' => string, 'data' => ?array]
 */
function testDemographicAPI(string $testIdir): array
{
    $result = queryDemographicAPI($testIdir);

    if ($result === null) {
        $apiUrl = getAppSetting('demographic_api_url');
        $apiToken = getAppSetting('demographic_api_token_encrypted');

        if (!$apiUrl || !$apiToken) {
            return ['success' => false, 'message' => 'API URL or token is not configured.', 'data' => null];
        }

        return ['success' => false, 'message' => 'API request failed. Check the URL and token, and review error logs for details.', 'data' => null];
    }

    return [
        'success' => true,
        'message' => 'Connection successful. Found record for: ' . extractDisplayName($result),
        'data' => $result,
    ];
}
