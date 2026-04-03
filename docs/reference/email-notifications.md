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
| `emails/index.php` | Admin UI — template list grouped by event |
| `emails/template_edit.php` | Admin UI — edit template subject, body, recipients |
| `emails/log.php` | Admin UI — filterable log of all send attempts |
| `tools/migrate_email_tables.php` | Migration script — creates tables and seeds default templates |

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

**`email_log`** — audit trail of every send attempt

| Column | Description |
|--------|-------------|
| `template_id`, `template_slug` | Which template was used |
| `event_trigger` | The event that triggered the send |
| `recipients` | Comma-separated email addresses |
| `subject`, `body_preview` | Rendered subject and first 500 chars of body |
| `status` | `sent`, `failed`, or `skipped` |
| `ches_tx_id` | CHES transaction ID (for sent emails) |
| `error_message` | Error detail (for failed/skipped emails) |
| `context_json` | The placeholder values used for rendering |
| `sent_by` | IDIR of the user whose action triggered the email |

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

The migration seeds four templates for partner lifecycle events:

| Slug | Event | Recipients | Purpose |
|------|-------|------------|---------|
| `partner-request-team-notify` | `partner.requested` | Superusers | Notify admins of a new request |
| `partner-request-confirmation` | `partner.requested` | Submitter | Confirm receipt to the person who submitted |
| `partner-approved-team-notify` | `partner.approved` | Superusers | Notify admins that a partner was approved |
| `partner-approved-welcome` | `partner.approved` | Dynamic (partner contacts) | Welcome email to the approved partner's contacts |

## Admin UI

Accessible from **Admin > Email Templates** in the navigation bar (super users only).

### Template List (`/emails/`)

Sidebar lists all templates grouped by event trigger. Selecting a template shows its details: slug, event, recipient type, function group, active status, send count, and last sent date. The main area includes a rendered preview of the HTML body.

### Template Editor (`/emails/template_edit.php`)

Edit any template's name, subject, HTML body, plain text body, recipient type, function group, from address, and active status. A reference panel on the right lists the available `{{placeholder}}` tokens for each event trigger.

### Email Log (`/emails/log.php`)

Filterable table of all send attempts. Filter by event trigger, status, and date range. Each row is expandable via `<details>` to show the CHES transaction ID, error messages, rendered body preview, and the full context JSON. Paginated at 50 per page.

## Integration Points

### Current Events

**Partner requested** — triggered in `learninghub/partners/new-partner-form.php` after a new partner request is committed:
```php
require_once __DIR__ . '/../../includes/email_service.php';
triggerEmailEvent('partner.requested', [
    'partner_name'   => $name,
    'contact_name'   => $contactName,
    'contact_email'  => $contactEmail,
    'submitter_email' => $contactEmail,
    'admin_url'      => APP_BASE_PATH . '/partners/?view=' . $newPartnerId,
]);
```

**Partner approved** — triggered in `partners/index.php` after an admin approves a partner:
```php
require_once __DIR__ . '/../includes/email_service.php';
triggerEmailEvent('partner.approved', [
    'partner_name'  => $approvedPartner['name'],
    'dashboard_url' => $dashboardUrl,
    'approved_by'   => $userName,
], $contactEmails);  // dynamic recipients: partner contact emails
```

### Adding a New Event

1. **Define the event name** — use dot notation (e.g., `course.change-request-created`)

2. **Add template(s)** — insert rows into `email_templates` via the migration script or directly in the admin UI. Define the subject, body with `{{placeholders}}`, and recipient type.

3. **Trigger the event** — call `triggerEmailEvent()` at the appropriate point in your code:
   ```php
   require_once __DIR__ . '/includes/email_service.php';
   triggerEmailEvent('course.change-request-created', [
       'course_name'     => $courseName,
       'change_type'     => $category,
       'submitter_email'  => $userEmail,
       'request_url'     => APP_BASE_PATH . '/course-changes/view.php?id=' . $changeId,
   ]);
   ```

4. **Update the placeholder reference** — add the new event's placeholders to the reference panel in `emails/template_edit.php`

## Database Migration

For existing databases, run the migration script:

```bash
php tools/migrate_email_tables.php
```

This creates the `email_templates` and `email_log` tables and seeds the four default templates. Safe to run multiple times (uses `CREATE TABLE IF NOT EXISTS` and `INSERT OR IGNORE`).

For new installations, the tables are included in `database/schema.sql` and created automatically during setup.
