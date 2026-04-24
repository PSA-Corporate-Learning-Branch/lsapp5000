# Build Spec — Daily Email Digest

**Source assessment:** [daily-email-digest-assessment-2026-04-11.md](daily-email-digest-assessment-2026-04-11.md)
**Spec date:** 2026-04-23
**Scope:** Main application notifications only. Does **not** touch `newsletters.db`.

## 1. Schema changes

### 1a. `people` — new column

```sql
ALTER TABLE people ADD COLUMN email_notification_mode TEXT NOT NULL DEFAULT 'instant';
-- values: 'instant' | 'daily_digest'
```

No CHECK constraint (keeps room for future modes); enforced in the PHP layer via an allowlist.

### 1b. `email_templates` — new column

```sql
ALTER TABLE email_templates ADD COLUMN allow_daily_digest INTEGER NOT NULL DEFAULT 0;
```

### 1c. `email_log.status` — expand CHECK

Add `'deferred'` as an allowed status so digest-staging events are visible in the Emails log UI. Migration drops + recreates the column via temp-table swap (SQLite doesn't support altering CHECK constraints in place).

### 1d. New table `notification_digest_items`

```sql
CREATE TABLE IF NOT EXISTS notification_digest_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    person_idir TEXT NOT NULL,
    recipient_email TEXT NOT NULL,
    template_id INTEGER,
    template_slug TEXT NOT NULL,
    event_trigger TEXT NOT NULL,
    source_subject TEXT NOT NULL,
    source_body_text TEXT,
    source_body_html TEXT,
    context_json TEXT,
    digest_date TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending'
        CHECK(status IN ('pending', 'batched', 'skipped', 'failed')),
    email_queue_id INTEGER,
    batched_at TEXT,
    last_error TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (person_idir) REFERENCES people(IDIR),
    FOREIGN KEY (template_id) REFERENCES email_templates(id)
);

CREATE INDEX idx_notification_digest_items_pending
    ON notification_digest_items(status, digest_date, person_idir);
CREATE INDEX idx_notification_digest_items_person
    ON notification_digest_items(person_idir, digest_date);
```

### 1e. Audit triggers — mandatory per CLAUDE.md

- `audit_people_ins|upd|del`: add `'email_notification_mode', NEW/OLD.email_notification_mode` to every `json_object()` call in `schema.sql` **and** `tests/setup.sql`.
- `audit_email_templates_ins|upd|del`: add `'allow_daily_digest'` similarly.
- Migration scripts drop + recreate the affected triggers on existing databases.
- `notification_digest_items` intentionally has no audit triggers — high-volume churn, already self-auditing via `status`/`batched_at`.

## 2. Migration scripts

All under `tools/`, CLI-only via `runtime_guard.php`, idempotent:

| Name | Purpose |
|------|---------|
| `migrate_notification_digest_add_preference.php` | Add `people.email_notification_mode`; recreate 3 `people` audit triggers. |
| `migrate_notification_digest_add_template_flag.php` | Add `email_templates.allow_daily_digest`; recreate 3 `email_templates` audit triggers; expand `email_log.status` CHECK; seed the initial allowlist. |
| `migrate_notification_digest_items_table.php` | Create `notification_digest_items` + indexes. |
| `migrate_notification_digest_template.php` | Seed the `daily-notification-digest` email template. |

## 3. Service layer

### 3a. New file `includes/digest_service.php`

```php
function findActivePersonByEmail(PDO $db, string $email): ?array
function resolveDeliveryMode(PDO $db, array $template, string $recipientEmail): string
function stageDigestItem(PDO $db, array $person, array $template, string $subject,
                        string $bodyText, string $bodyHtml, array $context): int
function processDailyDigests(PDO $db, string $digestDate, bool $dryRun = false): array
```

### 3b. `includes/email_service.php` — patch `triggerEmailEvent()`

Per recipient, route via `resolveDeliveryMode()`:

- `instant` → existing `queueEmail()` path
- `digest` → `stageDigestItem()`, log `email_log` row with status `'deferred'`

Decision order inside `resolveDeliveryMode()`:

1. Template `allow_daily_digest = 0` → `instant`
2. Email doesn't match exactly one active person → `instant`
3. Person `email_notification_mode != 'daily_digest'` → `instant`
4. Otherwise → `digest`

## 4. Daily processor

### 4a. CLI tool `tools/process_daily_notification_digests.php`

- `require_once __DIR__ . '/../includes/runtime_guard.php'; enforceCliOnly();`
- `--date=YYYY-MM-DD` (default: today local), `--dry-run`.
- Per person with pending items for `digest_date`:
  1. `BEGIN IMMEDIATE` transaction.
  2. Render one digest via the `daily-notification-digest` template.
  3. `queueEmail(...)` → one `email_queue` row.
  4. `UPDATE notification_digest_items SET status='batched', email_queue_id=?, batched_at=...`.
  5. Commit.
- Zero pending items for a person: skipped silently (no empty digest).
- Per-item render/queue failure: item `status='failed'`, `last_error` set; next run re-attempts.

### 4b. `scheduled_tasks` registration

Added to `scheduledTaskRegistry()` and the schema seed + `tests/setup.sql`:

```php
'daily_notification_digest' => [
    'label'      => 'Daily Notification Digest',
    'command'    => [PHP_BINARY, $projectRoot . 'tools/process_daily_notification_digests.php'],
    'schedule'   => '30 16 * * *',
    'platform'   => 'any',
    'sort_order' => 14,
],
```

Send time: 16:30 local Pacific, every day. (`isDue()` in the scheduler supports `*`, exact values, and `*/N` only — no ranges — so the original `1-5` DOW range would not fire. Weekend runs are harmless because the processor skips people with zero pending items.)

## 5. Digest email template

- slug: `daily-notification-digest`
- event_trigger: `notifications.daily_digest`
- recipient_type: `dynamic`
- `allow_daily_digest`: `0`
- `is_active`: `1`

Subject: `Your LSApp daily digest — {{item_count}} update{{plural_s}}`

Body token `{{digest_body}}` is pre-built by the processor (not a raw placeholder), assembled as repeating `<h3>Group label (N)</h3><ul>...</ul>` blocks per event_trigger group with links drawn from each item's `context_json`.

Group labels (map in processor):

| event_trigger | Label |
|---|---|
| `course.change.comment` | Course change comments |
| `course.change.progress` | Course change progress |
| `course.change.closed` | Course changes closed |
| `course.updated` | Course updates |
| `course.requested.team` | Course requests |

Fallback: `ucfirst(str_replace('.',' ',event))`.

## 6. Initial template allowlist

`allow_daily_digest = 1` on:

- `course-change-comment`
- `course-change-progress`
- `course-change-closed`
- `course-updated-team-notify`
- `course-requested-team-notify`

All other templates remain `0`.

## 7. Profile UI

### 7a. `person_edit.php`

Radio group for `email_notification_mode` (`instant` | `daily_digest`) with help text noting the 4:30pm weekday send and that confirmations/action-required emails always go immediately. Visible to the person on their own profile and to admins on any profile.

### 7b. `includes/person_edit_helpers.php`

Accept `email_notification_mode` in `resolveEditablePersonFields()` via allowlist; editable by the person themselves.

### 7c. `emails/` sub-app

Add an "Allow in daily digest" checkbox bound to `email_templates.allow_daily_digest` in the template edit form.

## 8. Test plan (TDD)

`tests/Integration/NotificationDigestTest.php` covers:

1. Opted-in internal recipient → digest item only, no queue row.
2. `instant` recipient → queue row as today, no digest item.
3. External (no match) → immediate queue.
4. Ambiguous (>1 active match) → immediate queue.
5. Template `allow_daily_digest=0` → immediate queue regardless of preference.
6. Mixed recipient set → splits correctly.
7. Processor groups multiple items for one person into one queued digest email.
8. Processor never re-batches items with `status != 'pending'`.
9. Zero pending items → no digest email.
10. Audit triggers carry new columns on `people` and `email_templates`.

DB tests hit real SQLite (project convention: no mocks for DB logic).

## 9. Implementation order

1. Write failing tests (§8).
2. Schema updates (`schema.sql` + `tests/setup.sql`) + migrations.
3. `digest_service.php` + `triggerEmailEvent()` patch.
4. Profile UI + `emails/` admin checkbox.
5. Daily processor CLI + scheduler registration.
6. Seed digest template + initial allowlist.
7. Run full suite; manual smoke on dev.
