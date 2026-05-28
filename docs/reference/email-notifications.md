# Email Notifications Reference

The email notification system sends templated emails when key events occur (e.g., partner requests, approvals, course changes) using the BC Government's CHES API for delivery.

This reference is split into individual pages by topic:

| Reference | Description |
|-----------|-------------|
| [Architecture](email/architecture.md) | Trigger flow, key files, recipient resolution, delivery modes, email queue |
| [CHES Client](email/ches-client.md) | OAuth2 client details, configuration options (config.local.php, env vars, admin UI), key functions |
| [Template Catalog](email/template-catalog.md) | All 31 templates — slugs, events, recipients, placeholder tokens by event, trigger locations in code |
| [Daily Digest Internals](email/daily-digest-internals.md) | Routing logic (`resolveDeliveryMode`), processor behavior, `notification_digest_items` schema, migrations |
| [Email Schema](email/schema.md) | All email-related database tables — `email_templates`, `email_log`, `email_queue`, `notification_digest_items`, related `app_settings` keys |
| [Adding New Events](email/adding-events.md) | Step-by-step checklist for wiring up new email event triggers |

## User Guides

For admin-oriented documentation on using the settings panel:

| Guide | Description |
|-------|-------------|
| [Overview](../guides/email/overview.md) | How the email system works and the settings panel layout |
| [CHES Configuration](../guides/email/ches-configuration.md) | Setting up CHES credentials and testing the connection |
| [Test Redirect](../guides/email/test-redirect.md) | Diverting outbound emails to test addresses |
| [Daily Digest](../guides/email/daily-digest.md) | Configuring the daily notification summary |
| [Email Templates](../guides/email/templates.md) | Managing and editing notification templates |
| [Email Log](../guides/email/email-log.md) | Filtering and troubleshooting the send history |
