# Application Settings

Navigate to **Admin > Settings** to configure system integrations. This area is restricted to super users (level 2).

![Settings hub with configuration options](../../screenshots/admin/settings.png)

The settings hub links to each configuration area.

## Scheduled Tasks

The settings area also includes **Scheduled Tasks**, which is the admin UI for the unified background job scheduler. Super users can review task status, enable or disable jobs, adjust schedules, and run tasks manually without editing server cron entries directly.

This covers recurring operational jobs such as:

- email queue delivery
- scheduled newsletter campaigns
- people and subscriber audits
- GitHub documentation sync
- content inventory maintenance tasks

For task definitions, scheduler behavior, cron setup, and the full task catalog, see [Scheduled Tasks Reference](../../reference/scheduled-tasks.md).

## Demographic API

The demographic API connection is used for:

- **Onboarding** -- looking up new users when they first access the application
- **People audit** -- keeping staff profiles current (see [People and Teams](../people-and-teams.md))
- **Newsletter subscriber audit** -- verifying subscriber email addresses (see [Newsletter Emailer](../newsletter-emailer.md))

Configuration requires:

1. **API URL** -- the base URL of the PSA Analytics employee demographic OData endpoint
2. **API Token** -- the `x-cdata-authtoken` value for authentication

The token is stored encrypted in the database using libsodium. Encryption requires the `LSAPP_ENCRYPTION_KEY` environment variable to be set. If it is not configured, the settings page displays a warning with instructions for generating a key:

```bash
php -r "echo base64_encode(random_bytes(32));"
```

**Test Connection** allows you to verify the API is working by looking up a known IDIR. Enter an IDIR and click Test to see whether the API returns employee data.

## CHES Email

The CHES (Common Hosted Email Service) connection is used for all outbound email -- both event-driven notifications and newsletter campaigns.

Configuration requires:

1. **Token Endpoint** -- the OAuth2 token URL for authentication
2. **API Base URL** -- the CHES API endpoint
3. **Client ID** -- the OAuth2 client identifier
4. **Client Secret** -- stored encrypted using the same libsodium mechanism as the demographic API token

**Test Connection** sends a test email to your address to verify the integration is working end-to-end. This confirms that OAuth2 authentication succeeds and the CHES API accepts email submissions.

For details on email templates and notifications, see [Auto Email System](../auto-email-system.md). For newsletters and campaigns, see [Newsletter Emailer](../newsletter-emailer.md).
