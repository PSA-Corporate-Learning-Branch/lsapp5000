# Automatic Email Notifications

The automatic email system tracks and manages the emails that the application generates when specific events occur. These emails are triggered by code — not by users pressing "send" — and fire automatically when actions happen within the system (e.g., a partner request is submitted, a partner is approved, an access request is processed).

This is completely separate from the [Newsletter and Campaign Emailer](newsletter-emailer.md), which is a dedicated sub-app for composing and sending email campaigns to subscriber lists.

Both systems deliver email through the BC Government's Common Hosted Email Service (CHES).

## How It Works

The flow is:

1. An event occurs (e.g., a new partner request)
2. The code calls `triggerEmailEvent()` with the event name and context data
3. The system finds all active templates for that event
4. For each template, it resolves recipients, renders the subject and body with placeholder values, and sends via CHES
5. The result (sent, failed, or skipped) is logged to `email_log`

Emails never block the action that triggered them. If CHES is down or not configured, the email is logged as "skipped" and the original action completes normally.

## Managing Templates

Navigate to **Emailer > Email Templates** (superadmin only) to manage notification templates.

![Email templates list grouped by event trigger](../screenshots/email/email-templates.png)

The template list shows:

- Templates grouped by event trigger (e.g., `partner.requested`, `partner.approved`)
- Each template's name, recipient type, active status, send count, and last sent date
- A rendered preview of the HTML body

## Editing a Template

Click a template to open the editor.

![Email template editor with subject, body, and placeholder reference](../screenshots/email/email-template-edit.png)

Editable fields:

- **Name** — human-readable template name
- **Subject** — email subject line, supports `{{placeholder}}` tokens
- **HTML Body** — the HTML email body with `{{placeholder}}` tokens
- **Plain Text Body** — fallback text version
- **Recipient Type** — how recipients are resolved:
  - **Function** — sends to everyone assigned to a specific organizational function
  - **Superusers** — sends to all active superadmins
  - **Submitter** — sends to the person who triggered the event (from context)
  - **Dynamic** — recipients are provided by the triggering code
- **Function Group** — when recipient type is "Function", selects which function's members receive the email
- **From Email** — sender address
- **Active** — toggle to enable/disable without deleting
- **Allow in daily digest** — when checked, recipients who opt into daily digests on their profile get this template rolled into their end-of-day summary instead of receiving it immediately. Recipients with the default "instant" preference, or recipients whose email doesn't match exactly one active person, still receive the email immediately. See the Daily Notification Digest section below.

A reference panel on the right lists the available `{{placeholder}}` tokens for each event trigger, so you know what values you can use in the subject and body.

## Daily Notification Digest

Staff can opt into a daily summary email instead of receiving one email per triggering event. Opted-in recipients get a single bundled email per day; everyone else continues to receive emails immediately.

### How it works

Two switches control whether an event lands in a digest:

- **Per person** — the user picks their preference on their profile edit page ("Send notifications as they happen" vs "Send me one daily digest"). Stored on `people.email_notification_mode`.
- **Per template** — each template in the editor has an **Allow in daily digest** checkbox. Only templates flagged as digest-eligible can be deferred; confirmations, action-required emails, and external-facing templates stay immediate regardless of profile preference.

When `triggerEmailEvent()` fires, it routes each recipient independently. If all three conditions are true — the template is digest-eligible, the recipient's email resolves to exactly one active person, and that person's preference is `daily_digest` — the item is staged in `notification_digest_items` instead of the email queue. Every other recipient gets their email immediately as before. One event can send immediately to some recipients and defer to others.

### When the digest is sent

`tools/process_daily_notification_digests.php` is registered in the scheduler and runs every minute. It exits silently unless the current clock minute matches the configured send time, at which point it bundles each opted-in person's pending items into one email queue row (grouped by event type with links back into LSApp).

**Admins configure the send time** in **Settings > Daily Digest** (super only). The default is 4:30 PM local Pacific. The same page has a **Run Digest Processor Now** button that bypasses the time gate — useful for testing without waiting for the scheduled moment.

### Initial digest-eligible templates

Out of the box, these five internal notification templates are marked digest-eligible:

- `course-change-comment`
- `course-change-progress`
- `course-change-closed`
- `course-updated-team-notify`
- `course-requested-team-notify`

All other templates stay immediate. Toggle the **Allow in daily digest** checkbox on a template to add or remove it from the eligible set.

### Visibility

- **Email Log** shows `deferred` as a status for items routed to the digest, alongside the existing `sent`, `failed`, `skipped`, and `queued` statuses.
- **Email Templates list** marks digest-eligible templates with a `digest` badge in the sidebar and a **Digest-eligible** badge on the detail Status row.
- **Person profile** shows a "Daily digest at {{time}}" badge next to the contact details when the person has opted in (visible to the person themselves and to admins only).

## Email Log

Navigate to **Emailer > Email Templates > Log** to see a history of all send attempts.

![Email log with filterable send history](../screenshots/email/email-log.png)

The log shows:

- **Event trigger** that caused the send
- **Recipients** (email addresses)
- **Subject** (rendered, with placeholders replaced)
- **Status** — sent, failed, skipped, queued, or deferred (for items staged into the daily digest)
- **CHES transaction ID** (for sent emails)
- **Timestamp**

Each row is expandable to show the full rendered body preview, error messages (for failures), and the complete context JSON that was used for rendering.

Filter by event trigger, status, and date range. The log is paginated at 50 entries per page.

## Email Redirect for Testing

To divert all outbound emails (both notifications and newsletters) to a test address instead of actual recipients, set the `CHES_REDIRECT_EMAILS` configuration:

In `config.local.php`:

```php
define('CHES_REDIRECT_EMAILS', 'tester@gov.bc.ca, dev@gov.bc.ca');
```

When active:

- All emails go to the redirect list instead of the resolved recipients
- The subject line is prefixed with `[TEST -> original@recipient.ca]` so you can see who would have received it
- The email log still records the original recipients (not the redirect addresses)
- Remove the setting to resume normal delivery

This is essential for development and staging environments to prevent accidentally emailing real users.

## CHES Configuration

Both the notification system and the newsletter system require CHES to be configured for email delivery. If CHES is not configured:

- Notification emails are logged as "skipped"
- Newsletter sends will fail with an error

CHES credentials are configured in [Application Settings](admin/settings.md) under Settings > CHES Email. The configuration requires:

- Token Endpoint (OAuth2 URL)
- API Base URL
- Client ID
- Client Secret (stored encrypted)

A **Test Connection** button sends a test email to verify the integration.

## Cross-References

- CHES and demographic API credentials are configured in [Application Settings](admin/settings.md)
- Organizational functions used for email routing are managed in [People and Teams](people-and-teams.md)
- The newsletter and campaign emailer is a separate system — see [Newsletter and Campaign Emailer](newsletter-emailer.md)
