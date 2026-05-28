# Automatic Email Notifications

The automatic email system sends emails when specific events occur in LSApp — partner requests, approvals, course changes, scheduling updates, and more. These emails are triggered by code, not by users pressing "send."

This is completely separate from the [Newsletter and Campaign Emailer](../newsletter-emailer.md), which is a dedicated sub-app for composing and sending email campaigns to subscriber lists.

Both systems deliver email through the BC Government's Common Hosted Email Service (CHES).

## How It Works

1. An event occurs (e.g., a new partner request)
2. The code calls `triggerEmailEvent()` with the event name and context data
3. The system finds all active templates for that event
4. For each template, it resolves recipients, renders the subject and body with placeholder values, and sends via CHES
5. The result (sent, failed, or skipped) is logged to `email_log`

Emails never block the action that triggered them. If CHES is down or not configured, the email is logged as "skipped" and the original action completes normally.

## The Settings Panel

All email configuration lives in **Settings > Email Notifications** (super users only), organized into five tabs:

| Tab | What It Does | Guide |
|-----|-------------|-------|
| CHES Email | OAuth2 credentials and connection testing | [CHES Configuration](ches-configuration.md) |
| Test Redirect | Divert all outbound emails to test addresses | [Test Redirect](test-redirect.md) |
| Daily Digest | Configure the daily notification digest | [Daily Digest](daily-digest.md) |
| Email Templates | Browse and edit notification templates | [Email Templates](templates.md) |
| Email Log | Filterable history of every send attempt | [Email Log](email-log.md) |

## Related

- [Newsletter and Campaign Emailer](../newsletter-emailer.md) — the separate bulk/campaign email system
- [People and Teams](../people-and-teams.md) — organizational functions used for email routing
- [Application Settings](../admin/settings.md) — the settings hub where email configuration lives
