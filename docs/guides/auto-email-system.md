# Automatic Email Notifications

The automatic email system tracks and manages the emails that the application generates when specific events occur. These emails are triggered by code — not by users pressing "send" — and fire automatically when actions happen within the system (e.g., a partner request is submitted, a partner is approved, an access request is processed).

This is completely separate from the [Newsletter and Campaign Emailer](newsletter-emailer.md), which is a dedicated sub-app for composing and sending email campaigns to subscriber lists.

Both systems deliver email through the BC Government's Common Hosted Email Service (CHES).

## How It Works

The flow is:

1. An event occurs (e.g., a new partner request)
2. The code calls `triggerEmailEvent()` with the event name and context data
3. The system finds all active templates for that event
4. For each template, it resolves recipients and renders the subject and body with placeholder values
5. Each recipient is queued into `email_queue` (logged `queued`) or staged into the daily digest (logged `deferred`); if no recipients resolve, it is logged `skipped`. The queue is sent asynchronously by the `email_queue` scheduled task

Emails never block the action that triggered them. Sending is asynchronous, so if CHES is down or not configured the queued mail simply stays `pending` and is retried on the next run — it is not lost. (`skipped` at trigger time means no recipients resolved, not that CHES was down.)

## Detailed Guides

The email system is documented in detail across individual pages, one per functional area:

### Settings Panel (Settings > Email Notifications)

| Guide | Description |
|-------|-------------|
| [Overview](email/overview.md) | How the email system works and the settings panel layout |
| [CHES Configuration](email/ches-configuration.md) | OAuth2 credentials, encrypted secret storage, and connection testing |
| [Test Redirect](email/test-redirect.md) | Diverting all outbound emails to test addresses for dev/staging |
| [Daily Digest](email/daily-digest.md) | Per-person opt-in daily notification summary — send time, stats, and manual run |
| [Email Templates](email/templates.md) | Browsing, editing, and configuring notification templates |
| [Email Log](email/email-log.md) | Filterable send history, statuses, and troubleshooting |

### Developer Reference

| Reference | Description |
|-----------|-------------|
| [Architecture](../reference/email/architecture.md) | Trigger flow, key files, recipient resolution, delivery modes |
| [CHES Client](../reference/email/ches-client.md) | OAuth2 client details, configuration options, key functions |
| [Template Catalog](../reference/email/template-catalog.md) | All notification templates (45 seeded in `database/schema.sql`) — slugs, events, recipients, placeholder tokens |
| [Daily Digest Internals](../reference/email/daily-digest-internals.md) | Routing logic, processor behavior, staging table schema |
| [Email Schema](../reference/email/schema.md) | All email-related database tables — templates, log, queue, digest items |
| [Adding New Events](../reference/email/adding-events.md) | Step-by-step guide to wiring up new email event triggers |

## Cross-References

- CHES and demographic API credentials are configured in [Application Settings](admin/settings.md)
- Organizational functions used for email routing are managed in [People and Teams](people-and-teams.md)
- The newsletter and campaign emailer is a separate system — see [Newsletter and Campaign Emailer](newsletter-emailer.md)
