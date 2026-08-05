# CHES Configuration

The **CHES Email** tab (`Settings > Email Notifications > CHES Email`) manages the connection to the BC Government's Common Hosted Email Service. Both automatic notifications and newsletters require CHES for delivery.

## Prerequisites

Before configuring CHES, the `LSAPP_ENCRYPTION_KEY` environment variable must be set. The client secret is stored encrypted in the database using libsodium. If the key is not configured, the form is disabled and a warning is shown with the generation command:

```bash
php -r "echo base64_encode(random_bytes(32));"
```

In development, `dev_router.php` sets a default key automatically.

## Configuration Fields

| Field | Required | Description |
|-------|----------|-------------|
| Client ID | Yes | The CHES OAuth2 client ID |
| Client Secret | Yes | The OAuth2 client secret (stored encrypted) |
| Token Endpoint | Yes | The Keycloak OAuth2 token endpoint URL |
| API Base URL | No | Defaults to `https://ches.api.gov.bc.ca/api/v1` if left blank |

All values are stored in the `app_settings` table. The client secret is encrypted with libsodium before storage.

## Saving and Replacing Credentials

- Enter values and click **Save Settings**
- When a secret is already saved, the form shows `********` with an option to enter a new secret to replace it
- The **Clear Saved Secret** button removes the stored secret entirely
- Fields are only updated if you provide a value — leaving a field blank preserves the existing setting

## Testing the Connection

The **Test Connection** button sends a test request to CHES to verify the OAuth2 credentials work. It requests an access token from the token endpoint using the stored client credentials.

- **Success**: "CHES connection successful" with the token expiry time
- **Failure**: The specific error from the CHES API or network is displayed

The button is disabled until all three required fields (Client ID, Client Secret, Token Endpoint) are saved.

## What Happens When CHES Is Not Configured

- Automatic notification emails are queued as `pending` in `email_queue` and send once CHES is configured — they are not skipped or lost
- Newsletter sends fail with an error message
- No outbound API calls are made
- The [Email Templates](templates.md) tab shows a warning banner linking back to this tab

## Alternative Configuration

CHES can also be configured via `config.local.php` or environment variables instead of the admin UI. See the [CHES Client reference](../../reference/email/ches-client.md) for details.
