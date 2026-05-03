# Email Notifications

The email notification system sends templated emails when key events occur (e.g., partner requests, approvals) using the BC Government's [CHES API](https://digital.gov.bc.ca/common-components/common-hosted-email-service/) for delivery.

## Overview

- **Templates** are stored in the database and editable through an admin UI
- **Recipients** are resolved from function groups, active superusers, the submitter, or a dynamic list provided by code
- **Logging** — every send attempt is recorded in `email_log` with status, recipients, and rendered content
- **Graceful failure** — emails never block the action that triggered them; failures are logged, not propagated

## Architecture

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
  2. Render subject + body with {{placeholder}} tokens
  3. Send via CHES API (or skip if not configured)
  4. Log result to email_log table
```

### Key Files

| File | Purpose |
|------|---------|
| `includes/ches_client.php` | CHES API client — OAuth2 token management, `sendEmail()`, `getCHESClient()` factory |
| `includes/email_service.php` | Template rendering, recipient resolution, event triggering, logging |
| `includes/digest_service.php` | Daily digest routing — `findActivePersonByEmail()`, `resolveDeliveryMode()`, `stageDigestItem()`, `processDailyDigests()` |
| `settings/email-notifications.php` | Admin UI hub — tabbed settings panel for CHES credentials, test redirect, daily digest, templates list, and email log |
| `settings/email-template-edit.php` | Admin UI — edit template subject, body, recipients, and the "Allow in daily digest" flag |
| `tools/process_daily_notification_digests.php` | Scheduler-driven processor that bundles staged digest items into one email_queue row per person when the clock matches the configured send time |
| `tools/migrate_email_tables.php` | Migration — creates tables and seeds partner templates |
| `tools/migrate_onboarding_email_templates.php` | Migration — seeds onboarding templates |
| `tools/migrate_onboarding_emails_v2.php` | Migration — enriches onboarding templates, assigns function group |
| `tools/migrate_partner_course_emails.php` | Migration — seeds partner course submission/approval templates |
| `tools/migrate_course_change_emails.php` | Migration — seeds course request and change request templates |
| `tools/migrate_notification_digest_add_preference.php` | Migration — adds `people.email_notification_mode`, rebuilds people audit triggers |
| `tools/migrate_notification_digest_add_template_flag.php` | Migration — adds `email_templates.allow_daily_digest`, rebuilds its audit triggers, expands `email_log.status` CHECK to include `deferred`, seeds the initial allowlist |
| `tools/migrate_notification_digest_items_table.php` | Migration — creates `notification_digest_items` with indexes |
| `tools/migrate_notification_digest_template.php` | Migration — seeds the `daily-notification-digest` template and registers the scheduled task |

### Database Tables

**`email_templates`** — editable notification templates

| Column | Description |
|--------|-------------|
| `slug` | Unique key (e.g., `partner-request-team-notify`) |
| `event_trigger` | Event name (e.g., `partner.requested`, `partner.approved`) |
| `name`, `description` | Human-readable name and explanation |
| `subject` | Email subject line (supports `{{placeholders}}`) |
| `body_html`, `body_text` | Email body in HTML and plain text (supports `{{placeholders}}`) |
| `recipient_type` | `function` (from function groups), `superusers` (all active superusers), `submitter` (from context), or `dynamic` (from code) |
| `recipient_function_id` | FK to `functions` table — used when `recipient_type = function` |
| `from_email` | Sender address |
| `is_active` | Whether the template is active |
| `allow_daily_digest` | Whether opted-in recipients should receive this event via the end-of-day digest instead of immediately |

**`email_log`** — audit trail of every send attempt

| Column | Description |
|--------|-------------|
| `template_id`, `template_slug` | Which template was used |
| `event_trigger` | The event that triggered the send |
| `recipients` | Comma-separated email addresses |
| `subject`, `body_preview` | Rendered subject and first 500 chars of body |
| `status` | `sent`, `failed`, `skipped`, `queued`, or `deferred` (routed to daily digest) |
| `ches_tx_id` | CHES transaction ID (for sent emails) |
| `error_message` | Error detail (for failed/skipped emails) |
| `context_json` | The placeholder values used for rendering |
| `sent_by` | IDIR of the user whose action triggered the email |

**`notification_digest_items`** — staging table for opted-in daily digest recipients

| Column | Description |
|--------|-------------|
| `person_idir` | FK to `people.IDIR` — the opted-in recipient |
| `recipient_email` | Email as it was originally resolved |
| `template_id`, `template_slug` | The template that would have been sent immediately |
| `event_trigger` | Original event name, used to group the digest |
| `source_subject`, `source_body_text`, `source_body_html` | Pre-rendered content captured at the time of the event |
| `context_json` | Original context (links like `view_url`/`course_url` are pulled from here when rendering the digest body) |
| `digest_date` | `YYYY-MM-DD` — the date this item should be bundled into |
| `status` | `pending` → `batched` (or `skipped`/`failed`). Only `pending` rows are processed |
| `email_queue_id` | FK to the bundled `email_queue` row, set when the digest is built |
| `batched_at`, `last_error`, `created_at` | Audit fields |

The table has no audit triggers (high-volume churn, self-auditing via `status`/`batched_at`).

## CHES Configuration

The CHES client is configured via constants in `config.local.php` or environment variables. If not configured, emails are logged as "skipped" and no API calls are made.

**config.local.php:**
```php
define('CHES_CLIENT_ID', 'your-client-id');
define('CHES_CLIENT_SECRET', 'your-client-secret');
define('CHES_TOKEN_ENDPOINT', 'https://loginproxy.gov.bc.ca/auth/realms/comsvcauth/protocol/openid-connect/token');
define('CHES_API_BASE', 'https://ches.api.gov.bc.ca/api/v1');  // optional, defaults to production
```

**Environment variables** (alternative):
```
CHES_CLIENT_ID=your-client-id
CHES_CLIENT_SECRET=your-client-secret
CHES_TOKEN_ENDPOINT=https://loginproxy.gov.bc.ca/auth/realms/comsvcauth/protocol/openid-connect/token
```

### Email Redirect (Testing)

To divert all outbound emails to a test address list instead of the actual recipients, set `CHES_REDIRECT_EMAILS`:

**config.local.php:**
```php
define('CHES_REDIRECT_EMAILS', 'tester@gov.bc.ca, dev@gov.bc.ca');
```

**Environment variable:**
```
CHES_REDIRECT_EMAILS=tester@gov.bc.ca,dev@gov.bc.ca
```

When active:
- All emails are sent to the redirect list instead of the resolved recipients
- The subject line is prefixed with `[TEST → original@recipient.ca]` so you can see who would have received it
- The email log still records the original recipients (not the redirect addresses)
- Remove the setting to resume normal delivery

## Default Templates

31 templates are seeded in `database/schema.sql` and enriched by migrations in `setup.sh`. All are editable via the admin UI.

### Partner Lifecycle

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `partner-request-team-notify` | `partner.requested` | Superusers | Notify admins of a new partner request |
| `partner-request-confirmation` | `partner.requested` | Submitter | Confirm receipt to the person who submitted |
| `partner-approved-team-notify` | `partner.approved` | Superusers | Notify admins that a partner was approved |
| `partner-approved-welcome` | `partner.approved` | Dynamic (partner contacts) | Welcome email to approved partner's contacts |

### Partner Contact Access Requests

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `partner-contact-request-confirmation` | `partner.contact_requested` | Submitter | Confirm receipt of contact access request |
| `partner-contact-request-team-notify` | `partner.contact_requested` | Function (Partnership Mgmt, id=35) | Notify partnership management of contact request |
| `partner-contact-approved-welcome` | `partner.contact_approved` | Dynamic (requester email) | Welcome newly approved contact to their dashboard |
| `partner-contact-approved-team-notify` | `partner.contact_approved` | Function (Partnership Mgmt, id=35) | Notify partnership management of contact approval |

### Partner Course Submissions

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `partner-course-submitted-confirmation` | `partner.course_submitted` | Submitter | Confirm course submission to the partner contact |
| `partner-course-submitted-team-notify` | `partner.course_submitted` | Function (Partnership Mgmt, id=35) | Notify partnership management of new submission |
| `partner-course-approved` | `partner.course_approved` | Dynamic (partner contacts) | Tell partner their course is approved, live within 24hrs |
| `partner-course-published-team-notify` | `partner.course_approved` | Function (Partnership Mgmt, id=35) | Notify partnership management of published course |

### Onboarding & Access Requests

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `account-created-welcome` | `account.created` | Submitter | Welcome email when account is activated |
| `account-created-admin-notify` | `account.created` | Function (Onboarding) | Notify onboarding team of new account |
| `account-requested-confirmation` | `account.requested` | Submitter | Confirm access request received |
| `account-requested-admin-notify` | `account.requested` | Function (Onboarding) | Notify onboarding team of pending request |

### Course Requests

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `course-requested-confirmation` | `course.requested` | Submitter | Confirm new course request to requester |
| `course-requested-admin-notify` | `course.requested` | Superusers | Notify admins of new course request |
| `course-requested-team-notify` | `course.requested.team` | Dynamic (team members) | Notify team members added to the course |

### Course Change Requests

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `course-change-created-confirmation` | `course.change.created` | Submitter | Confirm change request submitted |
| `course-change-created-pool` | `course.change.created` | Function (Developer Pool, id=27) | Notify developer pool of new request |
| `course-change-created-assignee` | `course.change.created` | Dynamic (assignee) | Notify assignee of new request |
| `course-change-comment` | `course.change.comment` | Dynamic (stakeholders) | Notify stakeholders of new comment |
| `course-change-assigned` | `course.change.assigned` | Dynamic (assignee) | Notify assignee when request is claimed |
| `course-change-progress` | `course.change.progress` | Dynamic (stakeholders) | Notify stakeholders of progress update |
| `course-change-closed` | `course.change.closed` | Dynamic (stakeholders) | Notify stakeholders when request is closed |

### Scheduling

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `scheduling-term-opened` | `scheduling.term_opened` | Dynamic (assigned facilitators) | Ask facilitators to confirm their tentative assignments |

### Leave Calendar

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `leave-weekly-digest` | `leave.weekly_digest` | Dynamic | Weekly team leave summary (sent Monday mornings by the leave digest task) |

### Daily Notification Digest

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `daily-notification-digest` | `notifications.daily_digest` | Dynamic (one opted-in recipient per send) | End-of-day summary email built by the digest processor. Receives `{{digest_body}}` (pre-rendered grouped HTML/text), `{{item_count}}`, `{{digest_date_display}}`, and `{{profile_url}}`. Not itself digest-eligible. |

**Initial digest-eligible template allowlist** (templates with `allow_daily_digest = 1` in the schema seed):

- `course-change-comment`
- `course-change-progress`
- `course-change-closed`
- `course-updated-team-notify`
- `course-requested-team-notify`

Any other template can be added to or removed from the digest path by toggling **Allow in daily digest** on the template editor.

## Admin UI

Accessible from **Admin > Settings > Email Notifications** (super users only). Single page at `/settings/email-notifications.php` with five tabs:

### CHES Email tab (`?tab=ches`)

OAuth2 client credentials (Client ID, encrypted Client Secret, Token Endpoint, optional API Base URL) plus a Test Connection button. Stored in `app_settings`.

### Test Redirect tab (`?tab=redirect`)

Diverts all outbound emails to a comma-separated list of addresses, useful in staging or while testing template changes. Stored in `app_settings.email_redirect`. Read by `getEmailRedirectList()` in `includes/email_service.php`.

### Daily Digest tab (`?tab=digest`)

Configures the app-wide digest send time and includes a **Run Digest Processor Now** button for testing. Shows live counts of opted-in recipients, digest-eligible templates, and pending items.

### Email Templates tab (`?tab=templates`)

Per-event tables of templates with name, recipient resolution, send count, last-sent timestamp, active/digest badges, and an Edit button that links to `/settings/email-template-edit.php?slug=…`. The editor lets you change name, subject, HTML body, plain text body, recipient type, function group, from address, active status, and **Allow in daily digest** flag. A reference panel lists available `{{placeholder}}` tokens for each event trigger.

### Email Log tab (`?tab=log`)

Filterable table of all send attempts. Filter by event trigger, status (including `deferred` for digest-staged items), and date range. Each row is expandable via `<details>` to show the CHES transaction ID, error messages, rendered body preview, and the full context JSON. Paginated at 50 per page.

## Integration Points

### Trigger Locations

| Event | Triggered In |
|-------|-------------|
| `partner.requested` | `learninghub/partners/new-partner-form.php` — after partner request committed |
| `partner.approved` | `partners/index.php` — after admin approves a partner |
| `partner.contact_requested` | `learninghub/partners/contact-request.php` — after contact access request submitted |
| `partner.contact_approved` | `partners/index.php` — after admin approves a contact request |
| `partner.course_submitted` | `learninghub/partners/dashboard.php` — when partner submits course for review |
| `partner.course_approved` | `partners/index.php` — after admin approves a partner course |
| `account.created` | `onboarding.php` — auto-approved CL staff; `people.php` — manual approval |
| `account.requested` | `onboarding.php` — non-CL user submits access request |
| `course.requested` | `course_request.php` — new course service request submitted |
| `course.requested.team` | `course_request.php` — notify team members added to the course |
| `course.change.created` | `course-changes/controller.php` — change request created |
| `course.change.comment` | `course-changes/add-comment.php` — comment added |
| `course.change.assigned` | `course-changes/update-claim.php` — request claimed/assigned |
| `course.change.progress` | `course-changes/update-progress.php` — progress updated |
| `course.change.closed` | `course-changes/update-progress.php` — request closed (progress set to Closed) |
| `course.updated` | `course_edit.php` — course saved by an admin |
| `scheduling.term_opened` | `includes/scheduling_service.php` — coordinator opens term for responses |
| `leave.weekly_digest` | `tools/send_leave_digest.php` — weekly Monday 7am scheduled task |
| `notifications.daily_digest` | `tools/process_daily_notification_digests.php` — scheduler-driven processor bundles per-person pending items into a single email when the clock matches `app_settings.digest_send_time` |

### Placeholder Tokens by Event

**Partner events** (`partner.requested`, `partner.approved`): `partner_name`, `contact_name`, `contact_email`, `submitter_email`, `admin_url`, `dashboard_url`, `approved_by`

**Partner contact events** (`partner.contact_requested`, `partner.contact_approved`): `partner_name`, `requester_name`, `requester_email`, `requester_idir`, `requester_title`, `submitter_email`, `dashboard_url`, `admin_url`, `approved_by`

**Partner course events** (`partner.course_submitted`, `partner.course_approved`): `course_name`, `partner_name`, `submitter_name`, `submitter_email`, `dashboard_url`, `admin_url`, `approved_by`

**Account events** (`account.created`, `account.requested`): `user_name`, `user_idir`, `user_email`, `user_title`, `user_division`, `user_branch`, `creation_method`, `app_url`, `profile_url`, `review_url`, `submitter_email`

**Course request events** (`course.requested`, `course.requested.team`): `course_name`, `course_id`, `requested_by`, `course_url`, `submitter_email`

**Course change events** (`course.change.*`): `changeid`, `course_name`, `category`, `scope`, `description_preview`, `creator_name`, `assignee_name`, `commenter_name`, `comment_preview`, `progress`, `view_url`, `submitter_email`

**Scheduling events** (`scheduling.term_opened`): `term_name`, `term_id`, `schedule_url`

### Adding a New Event

1. **Define the event name** — use dot notation (e.g., `course.change.reopened`)

2. **Add template(s)** — insert rows into `email_templates` via a migration script or directly in the admin UI. Define the subject, body with `{{placeholders}}`, and recipient type.

3. **Trigger the event** — call `triggerEmailEvent()` at the appropriate point in your code:
   ```php
   require_once __DIR__ . '/includes/email_service.php';
   triggerEmailEvent('course.change.reopened', [
       'course_name'     => $courseName,
       'category'        => $category,
       'submitter_email' => $userEmail,
       'view_url'        => APP_BASE_PATH . '/course-changes/view.php?id=' . $changeId,
   ]);
   ```

4. **Add to schema.sql** — so fresh installs get the template seeded automatically.

5. **Update the placeholder reference** — add the new event's placeholders to the reference panel in `emails/template_edit.php`

## Daily Digest Routing

`triggerEmailEvent()` calls `resolveDeliveryMode($db, $template, $recipientEmail)` once per recipient. The decision order is:

1. Template `allow_daily_digest = 0` → `instant` (immediate queue)
2. Email doesn't resolve to exactly one `Status = 'Active'` person in `people` → `instant` (external, ambiguous, or inactive)
3. Person's `email_notification_mode != 'daily_digest'` → `instant`
4. Otherwise → `digest` (staged in `notification_digest_items`)

Mixed recipient sets on a single event split correctly: the digest-opted staff get a single end-of-day summary, while external recipients and "instant" staff get the email immediately.

### Processor behaviour

`tools/process_daily_notification_digests.php` is wired into the scheduler registry as `daily_notification_digest` and runs every minute (`* * * * *`). It silently exits unless the current `H:i` matches `app_settings.digest_send_time` (default `16:30`). Pass `--force` to bypass the gate (this is what the **Run Digest Processor Now** button on the Daily Digest tab of `/settings/email-notifications.php` does).

When it runs it:

1. Finds distinct opted-in people who have `status = 'pending'` items for the target date
2. For each person, groups their pending items by `event_trigger` and renders HTML + plain text bodies with links drawn from each item's `context_json` (`view_url` → `course_url` → `admin_url` → `review_url` → `schedule_url` → `profile_url`)
3. Renders the `daily-notification-digest` template with `{{digest_body}}`, `{{item_count}}`, `{{plural_s}}`, `{{digest_date_display}}`, `{{profile_url}}` and queues one `email_queue` row
4. Updates the staged items to `status = 'batched'`, sets `email_queue_id`, stamps `batched_at`

Failures mark the person's items as `failed` with `last_error`; the next run re-attempts them.

### Adding a template to the digest path

Toggle **Allow in daily digest** on the template editor (or set `allow_daily_digest = 1` in a migration). Recipients still must have their profile preference set to `daily_digest` to be routed there. Prefer internal FYI-style templates; leave confirmations, action-required emails, and external-recipient templates immediate.

## Database Migration

For existing databases, run the migration scripts:

```bash
php tools/migrate_email_tables.php                # creates tables, seeds partner templates
php tools/migrate_onboarding_email_templates.php   # seeds onboarding templates
php tools/migrate_onboarding_emails_v2.php         # enriches onboarding templates, sets function group
php tools/migrate_partner_course_emails.php        # seeds partner course submission/approval templates
php tools/migrate_course_change_emails.php         # seeds course request and change request templates
```

All use `INSERT OR IGNORE` and are safe to run multiple times.

For new installations, all 31 templates are seeded by `database/schema.sql` and the migrations in `scripts/setup.sh` enrich them with full content and function group assignments. The schema also runs an `UPDATE` to set `recipient_function_id` on `function`-type templates, and sets `allow_daily_digest = 1` on the initial digest allowlist.
