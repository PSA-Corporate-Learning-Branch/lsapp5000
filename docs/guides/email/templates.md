# Email Templates

The **Email Templates** tab (`Settings > Email Notifications > Email Templates`) manages the notification templates that the system uses when events occur. There are 31 seeded templates covering partner workflows, onboarding, course changes, scheduling, and leave notifications.

## Template List

Templates are grouped by event trigger (e.g., `partner.requested`, `course.change.comment`). Each group shows a collapsible card with a table of templates.

For each template, the list shows:

| Column | Description |
|--------|-------------|
| Name | Template name with description underneath |
| Recipient | How recipients are resolved (function group name, Superusers, Submitter, Dynamic) |
| Sent | Total number of times this template has been used |
| Last Sent | Timestamp of the most recent send |
| Flags | `active`/`inactive` badge, plus `digest` badge if digest-eligible |
| Actions | **Edit** button linking to the template editor |

If CHES is not configured, a warning banner appears at the top with a link to the [CHES Email](ches-configuration.md) tab.

## Editing a Template

Click **Edit** on any template to open the template editor (`/settings/email-template-edit.php`). The editor has a form on the left and a placeholder reference panel on the right.

### Editable Fields

| Field | Description |
|-------|-------------|
| Template Name | Human-readable name shown in the template list |
| Description | Brief explanation of what the template does |
| Subject | Email subject line — supports `{{placeholder}}` tokens |
| HTML Body | The HTML email body — supports `{{placeholder}}` tokens |
| Plain Text Body | Fallback plain text version for email clients that don't render HTML |
| From Email | Sender address (defaults to `Corporate.Learning.NoReply@gov.bc.ca`) |

### Read-Only Fields

| Field | Description |
|-------|-------------|
| Slug | Unique identifier (e.g., `partner-request-team-notify`) — set at creation, not editable |
| Event Trigger | The event name that fires this template (e.g., `partner.requested`) — not editable |

### Recipient Type

Controls how the system determines who receives the email:

| Type | Description |
|------|-------------|
| **Function group** | Sends to everyone assigned to a specific organizational function. Select the function from the dropdown below. |
| **Superusers** | Sends to all active superadmins with an email address |
| **Submitter** | Sends to the person who triggered the event (resolved from `submitter_email` in context) |
| **Dynamic** | Recipients are provided programmatically by the calling code |

When "Function group" is selected, the **Function Group** dropdown becomes required. Functions are loaded from the `functions` table and shown as "Category — Name".

### Flags

| Flag | Description |
|------|-------------|
| **Active** | When unchecked, the template is skipped during event processing — useful to disable notifications without deleting the template |
| **Allow in daily digest** | When checked, recipients who have opted into the [daily digest](daily-digest.md) receive this template in their end-of-day summary instead of immediately. See the [Daily Digest guide](daily-digest.md) for details. |

## Placeholder Tokens

Templates use `{{placeholder}}` syntax in the subject and body fields. Available placeholders depend on the event trigger. The reference panel on the right side of the editor lists common placeholders.

See the [Template Catalog](../../reference/email/template-catalog.md) for the complete list of all 31 templates, their events, recipient types, and available placeholder tokens.

## Template Repair

When the templates tab loads, it runs `repairDefaultEmailTemplates()` which ensures all seeded templates exist in the database. If any are missing (e.g., after a partial migration), they are re-inserted with default values.

## Related

- [Template Catalog](../../reference/email/template-catalog.md) — full reference of all 31 templates with slugs, events, recipients, and placeholders
- [Adding New Events](../../reference/email/adding-events.md) — how to create new email events and templates
- [Daily Digest](daily-digest.md) — the digest-eligible flag and opt-in behavior
