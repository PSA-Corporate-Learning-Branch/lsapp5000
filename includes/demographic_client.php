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
    return queryDemographicAPIDetailed($idir)['record'];
}

/**
 * Query the demographic API for an employee by IDIR, distinguishing outcomes.
 *
 * Callers that need to know *why* there is no record (the analytics visitor
 * resolver, which retries on transport errors but drops the IDIR on a genuine
 * miss) use this; queryDemographicAPI() is the record-or-null convenience.
 *
 * @return array{status: 'ok'|'not_found'|'error'|'unconfigured', record: array<string, mixed>|null, error: string|null}
 */
function queryDemographicAPIDetailed(string $idir): array
{
    $apiUrl = getAppSetting('demographic_api_url');
    $apiToken = getAppSetting('demographic_api_token_encrypted');

    if (!$apiUrl || !$apiToken) {
        app_log('warning', 'Demographic API not configured (missing URL or token)');
        return ['status' => 'unconfigured', 'record' => null, 'error' => 'Demographic API not configured'];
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
        $err = curl_error($ch);
        app_log('error', 'Demographic API request failed', ['error' => $err]);
        curl_close($ch);
        return ['status' => 'error', 'record' => null, 'error' => 'Request failed: ' . $err];
    }
    curl_close($ch);

    if ($httpCode !== 200) {
        app_log('error', 'Demographic API request failed', ['status' => $httpCode, 'response' => $response]);
        return ['status' => 'error', 'record' => null, 'error' => 'HTTP ' . $httpCode];
    }

    $data = json_decode((string)$response, true);
    if (!is_array($data)) {
        app_log('error', 'Demographic API returned invalid JSON');
        return ['status' => 'error', 'record' => null, 'error' => 'Invalid JSON'];
    }

    // The API returns an array of records; if wrapped in a 'value' key, unwrap
    if (isset($data['value']) && is_array($data['value'])) {
        $data = $data['value'];
    }

    // The first matching record, or a genuine miss
    $record = $data[0] ?? null;
    if (!is_array($record)) {
        return ['status' => 'not_found', 'record' => null, 'error' => null];
    }
    return ['status' => 'ok', 'record' => $record, 'error' => null];
}

/**
 * Query the demographic API for an employee by email address.
 *
 * Uses the same OData endpoint as the IDIR lookup but filters on the email
 * field instead. Only processes @gov.bc.ca addresses.
 *
 * @param string $email The email address to look up
 * @return array|null The first matching employee record, or null on failure/no match
 */
function queryDemographicAPIByEmail(string $email): ?array
{
    $email = strtolower(trim($email));

    if (!str_ends_with($email, '@gov.bc.ca')) {
        return null;
    }

    $apiUrl = getAppSetting('demographic_api_url');
    $apiToken = getAppSetting('demographic_api_token_encrypted');

    if (!$apiUrl || !$apiToken) {
        app_log('warning', 'Demographic API not configured (missing URL or token)');
        return null;
    }

    $url = rtrim($apiUrl, '/') . '?' . http_build_query([
        '$filter' => "email eq '$email'"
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
        app_log('error', 'Demographic API request failed (email lookup $email)', ['error' => curl_error($ch)]);
        curl_close($ch);
        return null;
    }
    curl_close($ch);

    if ($httpCode !== 200) {
        app_log('error', 'Demographic API email lookup failed', ['email' => $email, 'status' => $httpCode]);
        return null;
    }

    $data = json_decode($response, true);
    if (!is_array($data)) {
        app_log('error', 'Demographic API returned invalid JSON', ['email' => $email]);
        return null;
    }

    if (isset($data['value']) && is_array($data['value'])) {
        $data = $data['value'];
    }

    return $data[0] ?? null;
}

/**
 * Query the demographic API by email, with alias fallback.
 *
 * Government employees often use preferred-name email aliases
 * (e.g., claire.lan@gov.bc.ca instead of wan-tzu.lan@gov.bc.ca).
 * When the initial lookup fails, this function checks the people table
 * for a matching record and retries with the canonical email.
 *
 * @param string $email The email address to look up
 * @param PDO|null $db Optional database connection for alias resolution
 * @return array|null The matching employee record, or null
 */
function queryDemographicAPIByEmailWithFallback(string $email, ?PDO $db = null): ?array
{
    // Try direct lookup first
    $record = queryDemographicAPIByEmail($email);
    if ($record !== null) {
        return $record;
    }

    // No result — try to find a canonical email in the people table
    if ($db === null) {
        return null;
    }

    $email = strtolower(trim($email));
    // Extract last name from email: "claire.lan@gov.bc.ca" → "lan"
    $localPart = explode('@', $email)[0];
    $nameParts = preg_split('/[.\-_]/', $localPart);
    if (count($nameParts) < 2) {
        return null;
    }
    $lastName = end($nameParts);

    // Find people whose last name matches and whose email differs from the subscription
    $stmt = $db->prepare("
        SELECT email FROM people
        WHERE lower(email) <> :sub_email
          AND lower(name) LIKE :last_pattern
          AND email LIKE '%@gov.bc.ca'
          AND status = 'Active'
          AND is_external = 0
        LIMIT 1
    ");
    $stmt->execute([
        ':sub_email' => $email,
        ':last_pattern' => '% ' . $lastName,
    ]);
    $canonicalEmail = $stmt->fetchColumn();

    if (!$canonicalEmail) {
        return null;
    }

    // Retry with the canonical email
    app_log('info', 'Email alias fallback', ['from' => $email, 'to' => $canonicalEmail]);
    return queryDemographicAPIByEmail($canonicalEmail);
}

/**
 * Extract a display-friendly name from the API response
 *
 * Uses first_name/last_name fields if available, otherwise falls back
 * to parsing the "Last,First" format in the name field.
 *
 * @param array $record The API record
 * @return string The formatted name
 */
function extractDisplayName(array $record): string
{
    $first = trim($record['first_name'] ?? '');
    $last = trim($record['last_name'] ?? '');

    if ($first && $last) {
        return "$first $last";
    }

    // Fallback: parse "Last,First" format
    $name = $record['name'] ?? '';
    if (str_contains($name, ',')) {
        $parts = explode(',', $name, 2);
        return trim($parts[1]) . ' ' . trim($parts[0]);
    }

    return $name;
}

/**
 * Extract first name from the API response
 *
 * @param array $record The API record
 * @return string The first name
 */
function extractFirstName(array $record): string
{
    $first = trim($record['first_name'] ?? '');
    if ($first) {
        return $first;
    }

    // Fallback from "Last,First"
    $name = $record['name'] ?? '';
    if (str_contains($name, ',')) {
        return trim(explode(',', $name, 2)[1]);
    }
    return '';
}

/**
 * Extract last name from the API response
 *
 * @param array $record The API record
 * @return string The last name
 */
function extractLastName(array $record): string
{
    $last = trim($record['last_name'] ?? '');
    if ($last) {
        return $last;
    }

    // Fallback from "Last,First"
    $name = $record['name'] ?? '';
    if (str_contains($name, ',')) {
        return trim(explode(',', $name, 2)[0]);
    }
    return '';
}

/**
 * Extract an email address from the API response.
 *
 * Uses the email field directly from the API. Falls back to
 * constructing from name fields if the field is missing.
 *
 * @param array $record The API record
 * @return string The email address
 */
function extractEmail(array $record): string
{
    if (!empty($record['email'])) {
        return trim($record['email']);
    }

    // Fallback: construct from name (less reliable)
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
 * Resolve status and audit flag from the API EMPL_STATUS field.
 *
 * A = Active, P = On Hold (paid leave, secondment, etc.).
 * Any other value is flagged for review.
 *
 * @param string $emplStatus The EMPL_STATUS value from the demographic API
 * @return array{status: string, flag: string|null} Resolved status and optional audit flag
 */
function resolveEmplStatus(string $emplStatus): array
{
    return match ($emplStatus) {
        'A' => ['status' => 'Active', 'flag' => null],
        'P' => ['status' => 'On Hold', 'flag' => null],
        default => ['status' => 'Active', 'flag' => 'empl_status_' . $emplStatus],
    };
}

/**
 * Resolve the team assignment for a person based on their level3_branch value.
 *
 * Looks up the teams table for a direct level3_branch match. If the match has
 * child teams (e.g., Coaching/LeadershipDev under Leaders), and the person is
 * already assigned to one of those child teams, their assignment is preserved.
 *
 * @param string $level3Branch The level3_branch value from the API
 * @param string|null $currentRole The person's current Role (team ID), if any
 * @return string|null The team ID to assign, or null if no mapping exists
 */
function resolveTeamFromBranch(string $level3Branch, ?string $currentRole = null, ?PDO $db = null): ?string
{
    $db ??= $GLOBALS['db'] ?? null;
    if (!$db instanceof PDO) {
        return null;
    }

    // Find the team mapped to this branch value
    $stmt = $db->prepare("SELECT id FROM teams WHERE level3_branch = :branch LIMIT 1");
    $stmt->execute([':branch' => $level3Branch]);
    $mappedTeam = $stmt->fetchColumn();

    if (!$mappedTeam) {
        return null;
    }

    // If the person is already in a child team of the mapped team, keep them there
    if ($currentRole) {
        $childStmt = $db->prepare("SELECT COUNT(*) FROM teams WHERE id = :role AND parent_team_id = :parent");
        $childStmt->execute([':role' => $currentRole, ':parent' => $mappedTeam]);
        if ((int)$childStmt->fetchColumn() > 0) {
            return $currentRole; // Preserve sub-team assignment
        }
    }

    return $mappedTeam;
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
