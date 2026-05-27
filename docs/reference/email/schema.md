# Email Schema

Database tables supporting the email notification system. All tables live in the main `course_management.db`.

## `email_templates`

Editable notification templates, 31 seeded by `database/schema.sql`.

| Column | Type | Description |
|--------|------|-------------|
| `id` | INTEGER PK | Auto-increment |
| `slug` | TEXT UNIQUE | Unique key (e.g., `partner-request-team-notify`) |
| `event_trigger` | TEXT | Event name (e.g., `partner.requested`) |
| `name` | TEXT | Human-readable name |
| `description` | TEXT | Brief explanation of the template's purpose |
| `subject` | TEXT | Email subject line — supports `{{placeholders}}` |
| `body_html` | TEXT | HTML email body — supports `{{placeholders}}` |
| `body_text` | TEXT | Plain text fallback body |
| `recipient_type` | TEXT | `function`, `superusers`, `submitter`, or `dynamic` |
| `recipient_function_id` | INTEGER | FK to `functions.id` — used when `recipient_type = 'function'` |
| `from_email` | TEXT | Sender address (default: `Corporate.Learning.NoReply@gov.bc.ca`) |
| `is_active` | INTEGER | 1 = active, 0 = disabled (skipped during event processing) |
| `allow_daily_digest` | INTEGER | 1 = eligible for daily digest routing |
| `created_at` | TEXT | Creation timestamp |
| `updated_at` | TEXT | Last update timestamp |

Has audit triggers logging INSERT, UPDATE, DELETE to `audit_log`.

## `email_log`

Audit trail of every send attempt.

| Column | Type | Description |
|--------|------|-------------|
| `id` | INTEGER PK | Auto-increment |
| `template_id` | INTEGER | FK to `email_templates.id` |
| `template_slug` | TEXT | Template slug for readability |
| `event_trigger` | TEXT | The event that triggered the send |
| `recipients` | TEXT | Comma-separated recipient email addresses |
| `subject` | TEXT | Rendered subject line |
| `body_preview` | TEXT | First 500 characters of rendered body |
| `status` | TEXT | `sent`, `failed`, `skipped`, `queued`, or `deferred` |
| `ches_tx_id` | TEXT | CHES transaction ID (for sent emails) |
| `error_message` | TEXT | Error detail (for failed/skipped) |
| `context_json` | TEXT | Full placeholder context used for rendering |
| `sent_by` | TEXT | IDIR of the user whose action triggered the email |
| `sent_at` | TEXT | Timestamp of the send attempt |

Indexed on `event_trigger`, `status`, `sent_at` for log filtering.

## `email_queue`

Async email delivery queue, processed by `tools/process_email_queue.php`.

| Column | Type | Description |
|--------|------|-------------|
| `id` | INTEGER PK | Auto-increment |
| `to_addresses` | TEXT | JSON array of recipient email addresses |
| `subject` | TEXT | Rendered subject |
| `body_html` | TEXT | Rendered HTML body |
| `body_text` | TEXT | Rendered plain text body |
| `from_email` | TEXT | Sender address |
| `template_slug` | TEXT | Template slug for tracking |
| `event_trigger` | TEXT | Originating event |
| `context_json` | TEXT | Placeholder context |
| `status` | TEXT | `pending`, `sent`, `failed` |
| `attempts` | INTEGER | Number of send attempts (max 3) |
| `error_message` | TEXT | Last error |
| `ches_tx_id` | TEXT | CHES transaction ID |
| `sent_by` | TEXT | Triggering user's IDIR |
| `created_at` | TEXT | Queue timestamp |
| `processed_at` | TEXT | Last processing timestamp |

## `notification_digest_items`

Staging table for daily digest. See [Daily Digest Internals](daily-digest-internals.md) for the full schema and processor behavior.

## Related Tables

- `people.email_notification_mode` — `'instant'` (default) or `'daily_digest'` — per-person delivery preference
- `email_templates.allow_daily_digest` — per-template digest eligibility flag
- `app_settings` keys: `ches_client_id`, `ches_client_secret_encrypted`, `ches_token_endpoint`, `ches_api_base`, `email_redirect`, `digest_send_time`

## Migrations

| Migration | Tables Affected |
|-----------|----------------|
| `tools/migrate_email_tables.php` | Creates `email_templates`, `email_log`, seeds partner templates |
| `tools/migrate_notification_digest_items_table.php` | Creates `notification_digest_items` |
| `tools/migrate_notification_digest_add_preference.php` | Adds `people.email_notification_mode` |
| `tools/migrate_notification_digest_add_template_flag.php` | Adds `email_templates.allow_daily_digest`, expands `email_log.status` CHECK |
