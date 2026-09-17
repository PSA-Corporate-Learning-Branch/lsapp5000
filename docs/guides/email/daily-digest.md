# Daily Digest

The **Daily Digest** tab (`Settings > Email Notifications > Daily Digest`) manages the daily notification digest — a feature that lets staff opt into receiving one bundled email per day instead of individual notifications as they happen.

## Change request summaries

Change requests are consolidated into one summary per person and request over a
fixed ten-minute window. With the default preference, that summary is emailed
after about ten minutes. With Daily Digest selected, it joins the daily email.
This includes submission and assignment notifications, regardless of the individual
templates' digest flags. Other email types follow the rules below.

See [Change request bundles](../../reference/email/change-request-bundles.md) for
timing, recipient overlap, and processing details.

## Overview

Two switches control whether a notification lands in the digest:

- **Per person**: Each person can set their preference on their profile edit page — "Batched — about 10 minutes for change requests" (default) or "Send me one daily digest"
- **Per template**: Each email template has an **Allow in daily digest** checkbox. Only templates flagged as digest-eligible can be deferred

When both conditions are true and the recipient resolves to an active person, the notification is staged for the daily digest instead of being sent immediately. One event can split across recipients — some get it right away, others get it in their digest.

## Dashboard Cards

The tab shows three live stat cards:

| Card | Description |
|------|-------------|
| Opted-in recipients | Active people with `email_notification_mode = 'daily_digest'` |
| Digest-eligible templates | Templates with `allow_daily_digest` enabled |
| Pending items | Staged notifications waiting to be bundled (all dates) |

## Send Time

The **Send Time** setting controls when the daily digest is assembled and queued for delivery. The format is 24-hour (`HH:MM`), local Pacific time.

- Default: `16:30` (4:30 PM)
- The scheduler task runs every minute but silently exits unless the clock matches this time
- Change the time and click **Save Time** to update

## Run Now

The **Run Digest Processor Now** button bypasses the send-time gate and immediately:

1. Finds all opted-in people with pending staged items dated on or before the target date (so items staged late on an earlier day are never stranded — not just today's)
2. Groups each person's items by event type
3. Renders one bundled email per person with links back into LSApp
4. Queues the bundled emails for CHES delivery
5. Marks the staged items as `batched`

This is useful for testing without waiting for the scheduled time. The button's output is shown in a flash message.

## Which Templates Are Digest-Eligible

Out of the box, nine internal FYI-style templates are digest-eligible:

- `course-change-comment`
- `course-change-progress`
- `course-change-closed`
- `course-updated-team-notify`
- `course-requested-team-notify`

Toggle any template's eligibility on the [template editor](templates.md). As a rule of thumb, internal FYI notifications are good candidates; confirmations, action-required emails, and external-facing templates should stay immediate.

## How Staff Opt In

On their profile edit page, each person sees two radio options:

- **Batched — about 10 minutes for change requests** (default, `instant`)
- **Send me one daily digest** (`daily_digest`)

When someone opts into the digest, their profile shows a "Daily digest at HH:MM" badge next to their contact details, visible to themselves and admins.

## Visibility Across the System

- **[Email Log](email-log.md)**: Items routed to the digest appear with a `deferred` status
- **[Email Templates](templates.md)**: Digest-eligible templates show a `digest` badge
- **Person profile**: Opted-in people show the digest badge

## Related

- [Email Templates](templates.md) — toggle the digest flag per template
- [Daily Digest Internals](../../reference/email/daily-digest-internals.md) — routing logic, processor behavior, and schema details
