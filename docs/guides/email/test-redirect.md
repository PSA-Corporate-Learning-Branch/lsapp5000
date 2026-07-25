# Test Redirect

The **Test Redirect** tab (`Settings > Email Notifications > Test Redirect`) diverts all outbound emails to a set of test addresses instead of the actual recipients. This is essential for development and staging environments to prevent accidentally emailing real users.

## How Diversion Works

When active, every outbound email — both automatic notifications and newsletter sends — is redirected:

- **Delivery** goes only to the addresses in the redirect list
- **Subject line** is prefixed with `[TEST -> original@recipient.ca]` (an ASCII arrow) so you can see who would have received it
- **Email log** still records the original recipients (not the redirect addresses) so you can verify routing logic
- **Template rendering** is unchanged — placeholders, formatting, and body content are identical to a real send

## Setting Up a Redirect

1. Enter one or more email addresses in the **Redirect addresses** field, separated by commas
2. Click **Enable Diversion** (or **Update Diversion** if already active)

Example: `tester@gov.bc.ca, dev@gov.bc.ca`

When diversion is active, the tab shows a prominent warning banner confirming that all outbound emails are being diverted, with the current redirect addresses displayed.

## Disabling the Redirect

Two ways to disable:

- Clear the field and submit the form
- Click the **Disable Diversion** button (shown when diversion is active)

After disabling, emails resume going to their actual recipients immediately.

## When to Use

- **Development**: Always have a redirect active to avoid sending test emails to real users
- **Staging**: Redirect to a shared staging inbox so the team can verify email output
- **Template editing**: Redirect while editing templates so test sends go to you instead of function groups
- **Digest testing**: Redirect before using the [Daily Digest](daily-digest.md) "Run Now" button

## Storage

The redirect setting is stored as `email_redirect` in the `app_settings` table (unencrypted — it's just email addresses). The `getEmailRedirectList()` function in `includes/email_service.php` reads this value at send time.

## Alternative Configuration

The redirect can also be set via `config.local.php`:

```php
define('CHES_REDIRECT_EMAILS', 'tester@gov.bc.ca, dev@gov.bc.ca');
```

Or via environment variable:

```
CHES_REDIRECT_EMAILS=tester@gov.bc.ca,dev@gov.bc.ca
```

The database setting (`app_settings` `email_redirect`) is read first; the `CHES_REDIRECT_EMAILS` constant and environment variable are fallbacks.
