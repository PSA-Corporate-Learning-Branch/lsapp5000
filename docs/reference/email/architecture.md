# Email Architecture

The email notification system sends templated emails when events occur in LSApp. It uses a pipeline of template lookup, recipient resolution, placeholder rendering, and CHES delivery, with every step logged.

## Trigger Flow

```
Event trigger (e.g., partner approved)
    |
    v
triggerEmailEvent('partner.approved', $context, $dynamicRecipients)
    |
    v
Find active templates for event  -->  email_templates table
    |
    v
For each template:
  1. Resolve recipients (function group / superusers / submitter / dynamic)
  2. Per recipient: check digest routing (see daily-digest-internals.md)
  3. Render subject + body with {{placeholder}} tokens
  4. Route: immediate → email_queue / CHES, or digest → notification_digest_items
  5. Log result to email_log table
```

## Key Files

| File | Purpose |
|------|---------|
| `includes/email_service.php` | Core service — `triggerEmailEvent()`, template rendering, recipient resolution, `queueEmail()`, `processEmailQueue()`, `getEmailRedirectList()`, `repairDefaultEmailTemplates()` |
| `includes/ches_client.php` | CHES API client — OAuth2 token management, `sendEmail()`, `getCHESClient()` factory, `testCHESConnection()` |
| `includes/digest_service.php` | Daily digest routing — `findActivePersonByEmail()`, `resolveDeliveryMode()`, `stageDigestItem()`, `processDailyDigests()` |
| `settings/email-notifications.php` | Admin UI — tabbed settings panel (CHES, redirect, digest, templates, log) |
| `settings/email-template-edit.php` | Admin UI — individual template editor |
| `tools/process_email_queue.php` | Scheduler task — processes pending emails in `email_queue`, retries up to 3 times, respects CHES rate limits (30/min) |
| `tools/process_daily_notification_digests.php` | Scheduler task — bundles staged digest items into per-person emails when the clock matches the send time |

## Recipient Resolution

`triggerEmailEvent()` resolves recipients per template based on `recipient_type`:

| Type | Resolution |
|------|-----------|
| `function` | Every `functions_people` member of `recipient_function_id` with a non-empty email (no active/status filter, unlike the superusers path) |
| `superusers` | All active people with `role_level >= 2` who have an email address |
| `submitter` | Single address from `$context['submitter_email']` |
| `dynamic` | Array of addresses passed as the `$dynamicRecipients` argument |

## Change Request Bundles

For course change events carrying a request ID, active templates resolve recipients
as usual, then [ten-minute request bundles](change-request-bundles.md) consolidate
activity across templates and roles. The bundle processor routes one semantic
summary to the normal queue or daily digest according to the person's preference.
Other events follow the delivery rules below.

## Delivery Modes

Each resolved recipient is independently routed:

- **Immediate**: Rendered and queued for CHES delivery (or sent inline if the queue is bypassed)
- **Deferred (digest)**: Staged in `notification_digest_items` for end-of-day bundling — only when the template is digest-eligible AND the recipient has opted in. See [Daily Digest Internals](daily-digest-internals.md).
- **Skipped**: CHES not configured, template inactive, or no recipients resolved

## Email Queue

`queueEmail()` places emails in the `email_queue` table for async processing. The scheduled task `email_queue` (registered as `tools/process_email_queue.php`) runs every minute and:

1. Picks up `status = 'pending'` rows
2. Sends each via CHES
3. Updates status to `sent` or `failed`
4. Retries failed emails up to 3 times
5. Respects CHES rate limits (30 emails/minute)

## Test Redirect

When `getEmailRedirectList()` returns a non-empty list (from `app_settings.email_redirect`, `config.local.php`, or environment variable), all outbound emails are diverted:

- Delivery goes to the redirect addresses
- Subject is prefixed with `[TEST → original@recipient.ca]`
- The email log records the original recipients

## Related

- [CHES Client](ches-client.md) — OAuth2 client details and configuration
- [Template Catalog](template-catalog.md) — the notification templates (45 seeded) with events and placeholders
- [Daily Digest Internals](daily-digest-internals.md) — routing logic and processor behavior
- [Schema](schema.md) — all email-related database tables
- [Adding Events](adding-events.md) — how to create new email events
