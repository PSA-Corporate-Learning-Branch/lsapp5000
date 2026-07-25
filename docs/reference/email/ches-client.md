# CHES Client

The CHES client (`includes/ches_client.php`) handles OAuth2 authentication and email delivery through the BC Government's Common Hosted Email Service.

## Configuration

CHES can be configured through the admin UI (`Settings > Email Notifications > CHES Email`) or through code. The admin UI (`app_settings`) is checked **first**, then `config.local.php` constants, then environment variables.

### Via config.local.php

```php
define('CHES_CLIENT_ID', 'your-client-id');
define('CHES_CLIENT_SECRET', 'your-client-secret');
define('CHES_TOKEN_ENDPOINT', 'https://loginproxy.gov.bc.ca/auth/realms/comsvcauth/protocol/openid-connect/token');
define('CHES_API_BASE', 'https://ches.api.gov.bc.ca/api/v1');  // optional, defaults to production
```

### Via environment variables

```
CHES_CLIENT_ID=your-client-id
CHES_CLIENT_SECRET=your-client-secret
CHES_TOKEN_ENDPOINT=https://loginproxy.gov.bc.ca/auth/realms/comsvcauth/protocol/openid-connect/token
```

### Via admin UI

Stored in the `app_settings` table. The client secret is encrypted with libsodium. See the [CHES Configuration guide](../../guides/email/ches-configuration.md).

## Key Functions

### `getCHESClient(): ?CHESClient`

Factory function. Returns a configured `CHESClient` instance, or `null` if credentials are not configured. Checks `app_settings` first, then `config.local.php` constants, then environment variables.

### `CHESClient::sendEmail(array $to, string $subject, string $bodyText, string $bodyHtml = '', string $fromEmail = ''): array`

Sends an email via the CHES `/email` endpoint.

Parameters:
- `to` — array of recipient email addresses
- `subject` — email subject
- `body` — HTML body
- `bodyType` — `html` (default) or `text`
- `from` — sender address

Returns: `['success' => bool, 'txId' => string|null, 'error' => string|null]`

### `testCHESConnection(): array`

Requests an OAuth2 access token to verify credentials work.

Returns: `['success' => bool, 'message' => string]`

## OAuth2 Token Management

The client requests a token from the Keycloak token endpoint using the `client_credentials` grant type. Tokens are cached in memory for the request lifecycle (not persisted across requests). The default API base URL is `https://ches.api.gov.bc.ca/api/v1`.

## Rate Limiting

CHES enforces a rate limit of 30 emails per minute. There is no in-process pause: the queue processor sends at most a batch of 30 per run (`--batch=30`) and the scheduler fires it once per minute, which keeps sends under the limit.
