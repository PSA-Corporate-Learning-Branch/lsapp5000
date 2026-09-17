# Daily Digest Internals

The daily digest routes eligible notifications into a per-person end-of-day summary email instead of sending them immediately. This page covers the routing logic, processor behavior, and schema.

Change requests with a request ID are first consolidated into [ten-minute
summaries](change-request-bundles.md). Their summary follows the person's delivery
preference, including submission and assignment events. The template flag rules
below continue to apply to other notification types.

## Routing Logic

`triggerEmailEvent()` calls `resolveDeliveryMode($db, $template, $recipientEmail)` once per recipient. The decision order:

1. Template `allow_daily_digest = 0` → `instant` (immediate queue)
2. Email doesn't resolve to exactly one `Status = 'Active'` person in `people` → `instant` (external, ambiguous, or inactive)
3. Person's `email_notification_mode != 'daily_digest'` → `instant`
4. Otherwise → `digest` (staged in `notification_digest_items`)

Mixed recipient sets on a single event split correctly: digest-opted staff get a single end-of-day summary, while external recipients and "instant" staff get the email immediately.

### Key Functions in `includes/digest_service.php`

| Function | Purpose |
|----------|---------|
| `findActivePersonByEmail($db, $email)` | Looks up exactly one active person by email. Returns the person row or `null` if zero or multiple matches. |
| `resolveDeliveryMode($db, $template, $recipientEmail)` | Applies the 4-step decision above. Returns `'instant'` or `'digest'`. |
| `stageDigestItem($db, $person, $template, $subject, $bodyText, $bodyHtml, $context)` | Inserts a row into `notification_digest_items` with `status = 'pending'` and `digest_date` set to today. |
| `processDailyDigests(PDO $db, string $digestDate, bool $dryRun = false)` | The main processor — bundles pending items per person and queues one email each. The clock/`--force` gate lives in the CLI tool `tools/process_daily_notification_digests.php`, not this function. |

## Processor Behavior

`tools/process_daily_notification_digests.php` is registered in the scheduler as `daily_notification_digest` and runs every minute (`* * * * *`).

### Normal mode

Silently exits unless the current `H:i` matches `app_settings.digest_send_time` (default `16:30`).

### Force mode

Pass `--force` to bypass the time gate. This is what the **Run Digest Processor Now** button on the Daily Digest settings tab does.

### Processing steps

When the processor runs:

1. Finds distinct opted-in people who have `status = 'pending'` items with `digest_date <= ` the target date (so items missed on earlier days are swept up)
2. For each person, groups their pending items by `event_trigger`
3. For each event group, renders HTML and plain text digest entries with links drawn from each item's `context_json` (checks these keys in order: `view_url`, `course_url`, `admin_url`, `review_url`, `schedule_url`, `profile_url`)
4. Renders the `daily-notification-digest` template with:
   - `{{digest_body}}` — the pre-rendered grouped HTML/text
   - `{{item_count}}` — total number of items
   - `{{plural_s}}` — "s" if count > 1, empty otherwise
   - `{{digest_date_display}}` — human-readable date
   - `{{profile_url}}` — link to the person's profile settings
5. Queues one `email_queue` row per person
6. Updates all staged items to `status = 'batched'`, sets `email_queue_id`, stamps `batched_at`

### Failure handling

If processing fails for a person, their items are marked `status = 'failed'` with `last_error` set. The processor only selects `status = 'pending'`, so failed items are **not** retried automatically — re-sending requires resetting their status to `pending`.

## Schema

### `notification_digest_items`

Staging table for opted-in daily digest recipients.

| Column | Type | Description |
|--------|------|-------------|
| `id` | INTEGER PK | Auto-increment |
| `person_id` | INTEGER NOT NULL | FK to `people(id)` — the opted-in recipient |
| `recipient_email` | TEXT | Email as originally resolved |
| `template_id` | INTEGER | FK to `email_templates.id` |
| `template_slug` | TEXT | Template slug for readability |
| `event_trigger` | TEXT | Original event name, used for grouping |
| `source_subject` | TEXT | Pre-rendered subject captured at event time |
| `source_body_text` | TEXT | Pre-rendered plain text body |
| `source_body_html` | TEXT | Pre-rendered HTML body |
| `context_json` | TEXT | Original context JSON (links pulled from here) |
| `digest_date` | TEXT | `YYYY-MM-DD` — the date this item should be bundled into |
| `status` | TEXT | `pending` → `batched` (or `skipped` / `failed`) |
| `email_queue_id` | INTEGER | FK to the bundled `email_queue` row, set when digest is built |
| `batched_at` | TEXT | Timestamp when the item was bundled |
| `last_error` | TEXT | Error message if processing failed |
| `created_at` | TEXT | Timestamp when the item was staged |

This table has no audit triggers (high-volume churn, self-auditing via `status`/`batched_at`).

## Migrations

| Migration | Purpose |
|-----------|---------|
| `tools/migrate_notification_digest_add_preference.php` | Adds `people.email_notification_mode`, rebuilds people audit triggers |
| `tools/migrate_notification_digest_add_template_flag.php` | Adds `email_templates.allow_daily_digest`, expands `email_log.status` CHECK to include `deferred`, seeds the initial allowlist |
| `tools/migrate_notification_digest_items_table.php` | Creates `notification_digest_items` with indexes |
| `tools/migrate_notification_digest_items_person_id.php` | Re-keys the staging table from `person_idir` to `person_id` |
| `tools/migrate_notification_digest_template.php` | Seeds the `daily-notification-digest` template and registers the scheduled task |
