<?php

/**
 * CHES (Common Hosted Email Service) API Client
 * BC Government email service API implementation
 *
 * Adapted from ../lsapp/inc/ches_client.php for the new app.
 * Configuration via config.local.php constants or environment variables.
 */

require_once __DIR__ . '/app_settings.php';

class CHESClient
{
    private string $clientId;
    private string $clientSecret;
    private string $tokenEndpoint;
    private string $apiBase = 'https://ches.api.gov.bc.ca/api/v1';
    private ?string $accessToken = null;
    private ?int $tokenExpires = null;

    public function __construct(string $clientId, string $clientSecret, string $tokenEndpoint, string $apiBase = '')
    {
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->tokenEndpoint = $tokenEndpoint;
        if ($apiBase) {
            $this->apiBase = rtrim($apiBase, '/');
        }
    }

    /**
     * Get or refresh OAuth2 access token
     */
    public function getAccessToken(): string
    {
        if ($this->accessToken && $this->tokenExpires && time() < $this->tokenExpires) {
            return $this->accessToken;
        }

        $headers = [
            'Content-Type: application/x-www-form-urlencoded',
            'Authorization: Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret),
        ];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->tokenEndpoint);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(['grant_type' => 'client_credentials']));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (curl_errno($ch)) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new \Exception("CHES token request failed: $error");
        }
        curl_close($ch);

        if ($httpCode !== 200) {
            throw new \Exception("CHES token request failed (HTTP $httpCode): $response");
        }

        $tokenData = json_decode($response, true);
        if (!$tokenData || !isset($tokenData['access_token'])) {
            throw new \Exception("Invalid CHES token response");
        }

        $this->accessToken = $tokenData['access_token'];
        $this->tokenExpires = time() + ($tokenData['expires_in'] ?? 3600) - 60;

        return $this->accessToken;
    }

    /**
     * Send an email via the CHES API
     *
     * @param array  $to        Recipient email addresses
     * @param string $subject   Email subject
     * @param string $bodyText  Plain text body
     * @param string $bodyHtml  HTML body (optional)
     * @param string $fromEmail Sender address
     * @return array API response including txId
     */
    /**
     * @param array  $to          Recipient email addresses
     * @param string $subject     Email subject
     * @param string $bodyText    Plain text body
     * @param string $bodyHtml    HTML body (optional)
     * @param string $fromEmail   Sender address
     * @param array  $attachments CHES attachments [{content, contentType, encoding, filename}]
     * @return array API response including txId
     */
    public function sendEmail(
        array $to,
        string $subject,
        string $bodyText,
        string $bodyHtml = '',
        string $fromEmail = 'Corporate.Learning.NoReply@gov.bc.ca',
        array $attachments = []
    ): array {
        $accessToken = $this->getAccessToken();

        $payload = [
            'bodyType' => $bodyHtml ? 'html' : 'text',
            'body'     => $bodyHtml ?: $bodyText,
            'from'     => $fromEmail,
            'subject'  => $subject,
            'to'       => $to,
            'priority' => 'normal',
        ];

        if (!empty($attachments)) {
            $payload['attachments'] = $attachments;
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->apiBase . '/email');
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json',
        ]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (curl_errno($ch)) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new \Exception("CHES send failed: $error");
        }
        curl_close($ch);

        if ($httpCode !== 201 && $httpCode !== 200) {
            throw new \Exception("CHES send failed (HTTP $httpCode): $response");
        }

        return json_decode($response, true) ?: [];
    }
}

/**
 * Get a configured CHESClient instance, or null if not configured.
 *
 * Configuration priority:
 *   1. Database app_settings (managed via Settings page)
 *   2. Constants defined in config.local.php (CHES_CLIENT_ID, etc.)
 *   3. Environment variables
 *
 * @return CHESClient|null
 */
function getCHESClient(): ?CHESClient
{
    // Try app_settings first (requires app_settings.php to be loaded)
    $clientId = '';
    $clientSecret = '';
    $tokenEndpoint = '';
    $apiBase = '';

    if (function_exists('getAppSetting')) {
        $clientId = getAppSetting('ches_client_id') ?? '';
        $clientSecret = getAppSetting('ches_client_secret_encrypted') ?? '';
        $tokenEndpoint = getAppSetting('ches_token_endpoint') ?? '';
        $apiBase = getAppSetting('ches_api_base') ?? '';
    }

    // Fall back to constants / env vars
    if (!$clientId) {
        $clientId = defined('CHES_CLIENT_ID')
            ? CHES_CLIENT_ID
            : ($_ENV['CHES_CLIENT_ID'] ?? getenv('CHES_CLIENT_ID') ?: '');
    }
    if (!$clientSecret) {
        $clientSecret = defined('CHES_CLIENT_SECRET')
            ? CHES_CLIENT_SECRET
            : ($_ENV['CHES_CLIENT_SECRET'] ?? getenv('CHES_CLIENT_SECRET') ?: '');
    }
    if (!$tokenEndpoint) {
        $tokenEndpoint = defined('CHES_TOKEN_ENDPOINT')
            ? CHES_TOKEN_ENDPOINT
            : ($_ENV['CHES_TOKEN_ENDPOINT'] ?? getenv('CHES_TOKEN_ENDPOINT') ?: '');
    }
    if (!$apiBase) {
        $apiBase = defined('CHES_API_BASE')
            ? CHES_API_BASE
            : ($_ENV['CHES_API_BASE'] ?? getenv('CHES_API_BASE') ?: '');
    }

    if (!$clientId || !$clientSecret || !$tokenEndpoint) {
        return null;
    }

    return new CHESClient($clientId, $clientSecret, $tokenEndpoint, $apiBase);
}

/**
 * Test the CHES API connection by requesting an access token.
 *
 * @return array ['success' => bool, 'message' => string]
 */
function testCHESConnection(): array
{
    $client = getCHESClient();
    if (!$client) {
        return ['success' => false, 'message' => 'CHES is not configured. Provide Client ID, Client Secret, and Token Endpoint.'];
    }

    try {
        $client->getAccessToken();
        return ['success' => true, 'message' => 'Connection successful. OAuth2 token obtained.'];
    } catch (\Exception $e) {
        return ['success' => false, 'message' => 'Connection failed: ' . $e->getMessage()];
    }
}
