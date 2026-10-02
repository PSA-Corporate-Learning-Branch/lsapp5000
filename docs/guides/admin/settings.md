# Application Settings

Navigate to **Admin > Settings** to configure system integrations. This area is restricted to super users (level 2).

![Settings hub with configuration options](../../screenshots/admin/settings.png)

The settings hub links to each configuration area:

- Demographic API
- Email Notifications (CHES credentials, test redirect, daily digest, templates, and the send log — all tabs here)
- GitHub
- Page Feedback
- Class Scheduling
- Scheduled Tasks
- Live Legacy Import
- Backup Status
- Site Map & Access

## Site Map & Access Audit

**Settings → Site Map** (`settings/sitemap.php`, super-only) lists every routable page with the access level the code actually enforces — derived live from each page's guard, not from a hand-maintained list. Use it to answer "who can reach this page?" and to spot anything unguarded after adding pages.

## Scheduled Tasks

The settings area also includes **Scheduled Tasks**, which is the admin UI for the unified background job scheduler. Super users can review task status, enable or disable jobs, adjust schedules, and run tasks manually without editing server cron entries directly.

This covers recurring operational jobs such as:

- email queue delivery
- scheduled newsletter campaigns
- people and subscriber audits
- GitHub documentation sync
- content inventory maintenance tasks

For task definitions, scheduler behavior, cron setup, and the full task catalog, see [Scheduled Tasks Reference](../../reference/scheduled-tasks.md).

## Course Survey Sync

**Settings → Course Survey Sync** (`settings/survey-course-sync.php`, super-only) previews which Active courses' CHEFS form IDs have no survey yet, runs the sync on demand, and lists pending surveys still waiting for a form secret. The same sync runs hourly as the `survey_course_sync` scheduled task. See [Surveys](../surveys.md#course-survey-sync).

## Backup Status

The settings area also includes **Backup Status**, which is the superuser-only monitoring panel for the SQLite backup system.

The page provides:

- overall backup health
- last successful verified backup time
- alert state and last delivery result
- per-database backup status for the main, newsletters, content inventory, and surveys databases
- recent backup artifacts and manifests
- live-vs-backup storage diagnostics such as WAL size, page count, and freelist count

The page is intentionally read-mostly. It does **not** expose browser-based restore, download, delete, or filesystem-browsing operations.

It does include a **Run Backup Now** action, which triggers the trusted `sqlite_backup` scheduled task through the same scheduler control path used by the Scheduled Tasks admin UI.

For backup retention, verification, and alert behavior, see the [Scheduled Tasks Reference](../../reference/scheduled-tasks.md).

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

**Test Connection** requests an OAuth2 token to confirm the credentials work ("Connection successful. OAuth2 token obtained."). It does not send an email — it verifies authentication only.

For details on email templates and notifications, see [Auto Email System](../auto-email-system.md). For newsletters and campaigns, see [Newsletter Emailer](../newsletter-emailer.md).

## Daily Digest

The settings area also includes **Daily Digest**, which configures the app-wide send time for the opt-in daily notification digest.

The page shows:

- counts of opted-in recipients, digest-eligible templates, and currently-pending digest items
- a time picker that writes `digest_send_time` to `app_settings` (24-hour `HH:MM`, defaults to `16:30` local Pacific)
- a **Run Digest Processor Now** button that runs `tools/process_daily_notification_digests.php --force` immediately, useful for testing without waiting for the configured time

The scheduler runs the processor every minute; the processor silently short-circuits unless the current clock minute matches the configured send time (or `--force` is passed). Per-recipient opt-in lives on the person's profile (`people.email_notification_mode`), and per-template eligibility lives on the email template (`allow_daily_digest` checkbox on the template editor).

For how routing and bundling work, see [Auto Email System](../auto-email-system.md) and [Email Notifications reference](../../reference/email-notifications.md).

## GitHub

The GitHub settings page stores the organization name and encrypted GitHub API token used for:

- repository statistics on course and people pages
- GitHub documentation synchronization
- GitHub API connectivity checks from the admin UI

The token is stored encrypted in the database using the same libsodium-based mechanism as other app secrets.

**Test Connection** verifies the token by querying the configured organization through the GitHub API.
