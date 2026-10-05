# Page Feedback — Reference

Technical reference for the page-feedback subsystem. For the user-facing how-to (drawer UI, review mode, dashboard tabs, GitHub sync setup), see [the page-feedback guide](../guides/page-feedback.md).

## Code map

```
feedback/
  index.php                       Review dashboard (list view, tabs, filters)
  thread.php                      Per-thread page (sidebar layout, comments, attachments)
  attachments.php                 Authenticated download endpoint with optional ?download=1
  api.php                         JSON endpoints used by the in-page drawer

includes/
  page_feedback_service.php             CRUD, listing, status transitions, scope normalization
  page_feedback_github_service.php      Push/pull/repair, label/title/body builders, state mapping
  page_feedback_attachment_service.php  Upload validation, storage, listing, deletion
  auth.php                              canViewPageFeedback / canCreatePageFeedback / canModeratePageFeedback

assets/
  js/page-feedback.js             Drawer + pin overlay + create modal client logic
  css/page-feedback.css           Launcher, banner, pin, popover styles

tools/
  page-feedback-push.php          Push pending local threads/comments to GitHub
  page-feedback-pull.php          Pull GitHub state and new comments back to LSApp
  page-feedback-repair.php        Re-verify orphaned links and retry errored threads
  backfill_page_feedback_doc_paths.php   One-off: rescope doc-hub pins from page_url
  migrate_page_feedback_phaseN.php       Schema phase migrations (idempotent)
```

The footer (`includes/footer.php`) injects the launcher, drawer, banner, and create modal on every page when `canViewPageFeedback()` is true. The current user, page path, page URL, and page title are passed to the JS via `data-*` attributes on `#pageFeedbackRoot`.

## Schema

All tables are defined in `database/schema.sql`. Audit triggers are emitted alongside (see lines 2280+).

### `page_feedback_threads`

The thread is the root of a feedback note. One row per pin.

| Column | Type | Notes |
|---|---|---|
| `id` | INTEGER PK | |
| `site_key` | TEXT | Default `'lsapp'`. Reserved for future multi-site use. |
| `page_url` | TEXT NOT NULL | Full absolute URL captured at create time. Source of truth for re-anchoring on rescope. |
| `page_path` | TEXT NOT NULL | Normalized scope key. See [scope normalization](#scope-normalization). |
| `page_title` | TEXT | Document title at create time. |
| `selector`, `selector_text`, `selector_hash` | TEXT | CSS selector and the anchored element's text — used for pin re-resolution. |
| `anchor_text_before`, `anchor_text_after` | TEXT | First/last 80 chars of the anchored element. Used for the staleness check on render. |
| `x`, `y` | INTEGER | Absolute pageX/pageY at click time. Fallback when the selector resolves to the wrong element. |
| `anchor_offset_x`, `anchor_offset_y` | REAL | 0–1 ratio of the click within the anchored element's bounding rect. |
| `viewport_width`, `viewport_height` | INTEGER | Captured at create time. |
| `scroll_x`, `scroll_y` | INTEGER | Captured at create time. |
| `note_title`, `note_body` | TEXT | `note_body` required. |
| `priority` | TEXT | `low` \| `normal` \| `high` \| `critical` (CHECK). |
| `status` | TEXT | `open` \| `in_progress` \| `in_review` \| `closed` \| `archived` (CHECK). Maps to kanban columns: To Do, In Progress, In Review, Closed; archived has no column. |
| `visibility` | TEXT | `internal` \| `team` (CHECK). Reserved for finer-grained gating. |
| `created_by`, `created_at`, `updated_at` | | Standard. |
| `resolved_at`, `resolved_by` | | Set automatically on transition into `in_review`, `closed`, or `archived`. (Column names predate the rename — `in_review` is the new "ready for review" state, not a true resolution.) |
| `github_*` | | Mirror metadata. See [GitHub sync](#github-sync). |
| `sync_status` | TEXT | `pending` \| `synced` \| `error` \| `orphaned` (CHECK). |
| `sync_error` | TEXT | Last push/pull error message. Cleared on success. |

Indexes: `(page_path, status)`, `(github_owner, github_repo, github_issue_number)`, `(sync_status)`, `(created_by)`.

### `page_feedback_comments`

| Column | Type | Notes |
|---|---|---|
| `id` | INTEGER PK | |
| `thread_id` | INTEGER NOT NULL | FK with `ON DELETE CASCADE`. |
| `body` | TEXT NOT NULL | |
| `created_by`, `created_at`, `updated_at` | | Standard. |
| `source` | TEXT | `local` \| `github` (CHECK). |
| `github_comment_id`, `github_comment_url`, `github_last_synced_at` | | Mirror metadata. |
| `sync_status`, `sync_error` | TEXT | Per-comment sync state. |

Index: `(thread_id)`.

### `page_feedback_attachments`

| Column | Type | Notes |
|---|---|---|
| `id` | INTEGER PK | |
| `thread_id` | INTEGER NOT NULL | FK with `ON DELETE CASCADE`. |
| `comment_id` | INTEGER | FK with `ON DELETE SET NULL`. Nullable; reserved for attaching to a specific comment in a future iteration. |
| `filename` | TEXT NOT NULL | Original (sanitized) display name. |
| `mime_type` | TEXT NOT NULL | Detected via `finfo`, validated against the allow-list. |
| `size_bytes` | INTEGER NOT NULL | |
| `storage_path` | TEXT NOT NULL | Relative to `STORAGE_DIR`. |
| `sha256` | TEXT NOT NULL | Hex-encoded content digest. |
| `created_by`, `created_at` | | Standard. |

Indexes: `(thread_id)`, `(sha256)`.

### `page_feedback_sync_runs`

One row per CLI run (`tools/page-feedback-push.php`, `…-pull.php`, `…-repair.php`). Used by the per-thread "Sync history" panel.

| Column | Type | Notes |
|---|---|---|
| `id` | INTEGER PK | |
| `direction` | TEXT | `push` \| `pull` \| `repair` (CHECK). |
| `status` | TEXT | `running` \| `success` \| `partial` \| `error` (CHECK). |
| `started_at`, `finished_at` | | |
| `items_processed`, `items_failed` | INTEGER | |
| `log_json` | TEXT | Optional structured log. |

There is no per-thread foreign key — `getPageFeedbackSyncRunsForThread()` joins via the thread's GitHub identity inside the run's log.

## App settings

Stored in `app_settings`. Configured via Settings → GitHub. None are pre-seeded.

| Key | Purpose | Default |
|---|---|---|
| `page_feedback_enabled` | `'1'` to enable GitHub sync. Anything else disables it. | unset (disabled) |
| `page_feedback_github_owner` | GitHub org/user. | unset |
| `page_feedback_github_repo` | GitHub repo. | unset |
| `page_feedback_github_labels_default` | Comma-separated extra labels. | unset |
| `page_feedback_public_base_url` | Optional URL prefix used when rebuilding LSApp links inside GitHub issue bodies (e.g., for replays from prod links pointing at staging). | unset |
| `page_feedback_github_project_owner` | Optional. Owner (org or user) of a Projects v2 board to drop newly-created issues into. | unset |
| `page_feedback_github_project_number` | Optional. Project number from `/orgs/<owner>/projects/<n>`. | unset |
| `page_feedback_github_project_node_id` | Auto-populated cache of the resolved project node id. Cleared automatically when owner or number changes. | unset |

GitHub auth piggybacks on the project's existing PAT (configured under **Settings → GitHub**). The PAT needs `issues:write` and `pull-requests:read` is not required. With the project-add settings populated, the PAT additionally needs `project` scope (classic) or *Projects: Read and Write* (fine-grained).

## Relationship sync

`page_feedback_relationships` is bidirectional with GitHub's issue dependency feature.

**Push (LSApp → GitHub)** — `addPageFeedbackRelationship()` / `removePageFeedbackRelationship()` fire the matching GraphQL mutation:

| LSApp `type` | Add mutation | Remove mutation |
|---|---|---|
| `parent` | `addSubIssue(input: {issueId, subIssueId})` | `removeSubIssue(input: {issueId, subIssueId})` |
| `blocks` | `addBlockedBy(input: {issueId, blockingIssueId})` | `removeBlockedBy(input: {blockedIssueId, blockingIssueId})` |

Note the asymmetric input field names on the blocked-by mutations — `addBlockedBy` uses `issueId` for the blocked side, `removeBlockedBy` uses `blockedIssueId` for the same thing. Both shapes are fixed by GitHub's schema.

**Pull (GitHub → LSApp)** — `reconcilePageFeedbackThreadRelationshipsFromGitHub($db, $threadId)` runs as part of every `pullPageFeedbackThreadFromGitHub()` call. It issues one GraphQL query asking for `parent`, `subIssues`, `blockedByIssues`, `blockingIssues` (each capped at `first: 50`) and reconciles against `page_feedback_relationships`.

Disambiguation rule, anchored on `github_synced`:

- GitHub has a relationship that's not in local → **insert** (`created_by='github-sync'`, `github_synced=1`).
- Local row, `github_synced=1`, missing on GitHub → **delete** (GitHub-side removal). Calls `removePageFeedbackRelationship($db, $id, false)` so the delete does NOT round-trip an inverse mutation back to GitHub.
- Local row, `github_synced=0`, missing on GitHub → **keep** (unpushed local addition).
- GitHub references an issue node id with no matching local thread → **skip** silently (counted as `skipped_foreign_issue`).

Returns:

```php
[
  'added' => int,
  'removed' => int,
  'skipped_unsynced_local' => int,
  'skipped_foreign_issue' => int,
  'warnings' => array<int,string>,
]
```

Warnings populate when `pageInfo.hasNextPage` is true on any of the four connections (the v1 `first: 50` cap doesn't quietly truncate) or when the GraphQL response carried per-field errors.

**Pull-driven delete safety.** `removePageFeedbackRelationship()` accepts `bool $pushToGitHub = true`. The reconciler always passes `false` so its deletes don't echo back. UI/API callers omit the parameter and keep the default behavior.

## Scope normalization

`normalizePageFeedbackPath()` in `includes/page_feedback_service.php` produces the canonical `page_path` value. Rules:

1. Parse out only the URL path component.
2. Strip `APP_BASE_PATH` if present (`/lsapp/foo.php` → `/foo.php`).
3. Collapse repeated slashes.
4. **Documentation hub special case**: when the path is `/documentation/github-doc.php`, append `?path=<docpath>` if the URL has a `path` query parameter that matches `^docs/[A-Za-z0-9._/-]{1,200}\.md$`.
5. **Tab allowlist**: otherwise, append `?tab=<value>` if the URL has a `tab` query parameter matching `[A-Za-z0-9_-]{1,40}`.
6. All other query parameters are dropped.

The matching JS lives in `currentPagePath()` in `assets/js/page-feedback.js` — both must agree on the normalization or pin lookups won't find their threads.

To add a new query param to the allowlist (e.g., a different sub-app needs scope isolation), edit both functions in lockstep and add a unit test in `tests/Unit/PageFeedbackServiceTest.php`.

### General (site-wide) feedback

When `createPageFeedbackThread()` receives `scope=general` in its data array, it **bypasses** `normalizePageFeedbackPath()` entirely: it stores the sentinel `page_path = PAGE_FEEDBACK_GENERAL_PATH` (`(general)`) and blanks `page_url`. Real page paths always begin with `/`, so the parenthesized sentinel can never collide with one. A general thread therefore never matches any `currentPagePath()`, so it's absent from every per-page drawer and surfaces only in the review dashboard; the blank `page_url` drives the thread page's "View page" button off. This is the "This isn't about a specific page" toggle on the drawer's **Leave feedback** form. The client still sends the page it was on, but `scope=general` always wins server-side.

### Note body (Markdown)

`note_body` is authored with the EasyMDE Markdown editor (`data-easymde` on `#pageFeedbackNoteBody`, assets included idempotently by `includes/easymde.php`). It renders through safe-mode `Parsedown` on `feedback/thread.php` (same instance as comments; raw HTML escaped). The editor's `required` attribute is intentionally absent — EasyMDE hides the real `<textarea>`, so native constraint validation would report "not focusable"; presence is enforced in the submit handler client-side and in `createPageFeedbackThread()` server-side.

## Permissions

| Function | Returns | Used by |
|---|---|---|
| `canViewPageFeedback()` | `isAuthenticated()` | Drawer injection in footer, dashboard, thread page, all API endpoints |
| `canCreatePageFeedback()` | `isAuthenticated()` | Create-thread API, comment API, attachment upload, drawer's Leave feedback + Pin the exact spot buttons |
| `canModeratePageFeedback()` | `getUserRoleLevel() >= 1` | Status changes, GitHub push/pull/repair, attachment delete, thread delete |

Defined in `includes/auth.php`. Wire any new feedback endpoint to the appropriate gate.

## API endpoints (`feedback/api.php`)

All endpoints return `application/json`. CSRF: GET endpoints don't require a token; POST endpoints require `requireCSRFToken()` via `csrfField()`.

| Method | `?action=...` | Body / params | Returns |
|---|---|---|---|
| GET | `list` | `page_path` | `{threads: [...]}` for the given normalized path. |
| GET | `thread` | `id` | Single thread with `comments` array. |
| GET | `preview` | `id` | Compact preview used by the pin popover. |
| POST | `create` | Form fields matching the create modal (incl. optional `scope=general`) | New thread row. |
| POST | `comment` | `id`, `body` | Adds a local comment. |
| POST | `status` | `id`, `status` | Admin only. Updates status. |
| POST | `sync_thread` | `id` | Admin only. Push to GitHub now. |
| POST | `pull_thread` | `id` | Admin only. Pull from GitHub now. |
| POST | `delete_thread` | `id` | Admin only. Hard delete (cascades comments and attachments). |
| POST | `repair_thread` | `id` | Admin only. Verify the GitHub link, set `orphaned` if missing. |

Auth gate is centralized at the top of `api.php` — every action checks `canViewPageFeedback()` first, then the per-action `canCreate*` or `canModerate*` as appropriate.

## CLI tools

All run via the unified scheduler. Each registers its run in `page_feedback_sync_runs` so the dashboard's per-thread sync history can render it.

### `tools/page-feedback-push.php`

```
php tools/page-feedback-push.php
php tools/page-feedback-push.php --dry-run
php tools/page-feedback-push.php --batch=20
```

Pushes any thread with `sync_status` in (`pending`, `error`) and any comment with `sync_status = 'pending'`. Creates GitHub issues for threads that don't have one yet, otherwise updates the existing issue (title, body, labels, state).

### `tools/page-feedback-pull.php`

```
php tools/page-feedback-pull.php
php tools/page-feedback-pull.php --dry-run
php tools/page-feedback-pull.php --batch=20
```

Walks every thread with a known `github_issue_number` and pulls the latest issue state plus any new comments. Imports new comments as `source = 'github'`. Refreshes `github_state`, `github_labels_json`, `github_assignees_json`, `github_milestone_number`, and `github_last_synced_at`. May flip `status` from `open`/`in_progress`/`in_review` to `closed` when GitHub has the issue closed.

### `tools/page-feedback-repair.php`

```
php tools/page-feedback-repair.php
php tools/page-feedback-repair.php --dry-run
php tools/page-feedback-repair.php --batch=20
```

For each thread in `error` or `orphaned`: verifies the linked issue still exists. Missing issues get downgraded to `orphaned` so the dashboard surfaces them. Also retries the most recent push for `error` rows.

### `tools/backfill_page_feedback_doc_paths.php`

One-off. Re-scopes pre-fix doc-hub threads from `/documentation/github-doc.php` (collapsed scope) to `/documentation/github-doc.php?path=docs/foo.md` by parsing each thread's stored `page_url`. Idempotent. Already run on prod; left in the repo as a reference.

## Scheduled tasks

Registered in `database/schema.sql` (the `scheduled_tasks` seed) and `includes/scheduler.php`:

| Task ID | Cron | Tool |
|---|---|---|
| `page_feedback_push` | `*/5 * * * *` | `tools/page-feedback-push.php` |
| `page_feedback_pull` | `*/15 * * * *` | `tools/page-feedback-pull.php` |
| `page_feedback_repair` | `0 */2 * * *` | `tools/page-feedback-repair.php` |

All three are platform-`any`. They participate in the global scheduler lock; per-task `flock()` files live in `storage/scheduler/locks/`.

## Attachments

`includes/page_feedback_attachment_service.php`:

- **Max size**: `pageFeedbackAttachmentMaxBytes()` returns `10 * 1024 * 1024` (10 MB). Bump in code if needed.
- **Allowed MIMEs**: `image/png`, `image/jpeg`, `image/gif`, `image/webp`, `application/pdf`. Detected via `finfo_file`, not the client-supplied `Content-Type`.
- **Storage**: `STORAGE_DIR/page_feedback/<thread_id>/<sha256>-<safe-name>`. The SHA-256 prefix prevents same-name collisions and lays the groundwork for future content-addressable dedup.
- **Filename safety**: `pageFeedbackAttachmentSafeFilename()` strips path separators, control chars, and reserved Windows names; truncates to 100 chars; preserves the extension.

The download endpoint is `feedback/attachments.php?id=<attachment_id>`. Add `&download=1` for `Content-Disposition: attachment`. Without it, the file inlines in the browser.

Cascade rules: deleting a thread cascades the attachment row and removes the file from disk. Deleting an attachment row removes the file from disk. Detaching a comment (`comment_id`) sets the FK to NULL; the file stays.

## GitHub sync internals

### Issue title

`buildPageFeedbackIssueTitle()` — `[<page-path>] <note-title-or-page-title>`. Truncated to GitHub's title limit.

### Issue body

`buildPageFeedbackIssueBody()` — Markdown including:

- Author attribution line (the LSApp author's display name from `people`, never the bot's GitHub identity)
- A link back to the LSApp page (using `page_feedback_public_base_url` if set, otherwise the captured `page_url`)
- A link to the thread page in LSApp
- The note body
- Anchor metadata (selector + first 80 chars of anchored text) for repro

### Labels

`buildPageFeedbackIssueLabels()`:

1. `page:<normalized-path>` — the `normalizePageFeedbackLabelPath()` value, slug-safe and truncated to 40 chars.
2. The defaults from `page_feedback_github_labels_default`.
3. The thread's priority as `priority:<value>`.
4. The thread's status as `status:<value>` — replaced on every push, so the GitHub label always reflects the kanban column.

Pushes resend the full label list, so when a status changes the old `status:*` label is dropped and the new one takes its place. `setPageFeedbackStatus()` triggers a synchronous push immediately on any status change for threads that have `github_issue_number` set (and sync is enabled), so kanban moves are reflected on GitHub right away rather than waiting for the next 5-minute cron tick. The push is best-effort — failures are recorded in `sync_status`/`sync_error` and the cron retries.

### Comment bodies

`buildPageFeedbackGitHubCommentBody()` prepends an attribution header (`> <author-display-name> via LSApp`) so GitHub readers see who really wrote it.

### State mapping

`mapPageFeedbackStatusToGitHubState()`:

- `closed`, `archived` → GitHub `closed`
- everything else → GitHub `open`

`mapGitHubIssueStateToPageFeedbackStatus()`:

- GitHub `closed` + LSApp `open`/`in_progress`/`in_review` → LSApp `closed`
- otherwise: keep current LSApp status

The asymmetry is intentional: closing on GitHub closes locally, but reopening on GitHub does not auto-reopen LSApp — the local status reflects the reviewer's intent and shouldn't be churned by remote toggles.

### Conflict handling

There's no merge for the body or title — push always wins. Comments are append-only on both sides; pulls dedup by `github_comment_id`. If you edit a comment on GitHub after it's been imported, the LSApp copy is **not** updated (intentional — the import is a one-time materialization).

## Documentation hub interaction

The doc hub uses `?path=docs/foo.md` as its URL for all docs. Without the doc-hub special case in `normalizePageFeedbackPath()`, every doc would share a pin scope. The fix preserves the `path` param but only when it matches the doc-hub URL and the doc-path regex — keeping arbitrary `path` params on other pages from polluting the scope.

## Audit trail

`page_feedback_threads` and `page_feedback_comments` are both audited by triggers in `database/schema.sql`. The audit log captures inserts, updates, and deletes with a `json_object()` snapshot of the row.

Thread updates only create audit entries when an audited field other than
`updated_at` changes. Empty updates and timestamp-only activity are skipped;
real edits, status changes, and sync errors/recovery retain their full diff.
GitHub polling always refreshes `github_last_synced_at`, but only advances
`updated_at` when metadata or sync health changes. Repeated identical errors
leave the thread unchanged. Sync runs remain recorded in `page_feedback_sync_runs`.

For an existing database, run `php tools/migrate_page_feedback_audit_noise.php`
after deploying the code. This replaces only the thread update trigger and
preserves existing audit history.

To remove historical polling noise, back up the database, then preview with
`php tools/cleanup_page_feedback_audit_noise.php --dry-run` and apply with
`php tools/cleanup_page_feedback_audit_noise.php`. The cleanup only removes
`page_feedback_threads.updated` entries from actor `cli` whose sole changed
field is `updated_at`. Human activity, real field changes, and empty or invalid
payloads are preserved. Both tools accept `--db=/path/to/database.db`.

If you add a column to either table, update its audit triggers in:

- `database/schema.sql` (the canonical definitions)
- `tests/setup.sql` (test database mirror)
- A migration script for existing databases

## Testing

`tests/Unit/PageFeedbackServiceTest.php` covers:

- Path normalization (tab allowlist, doc-hub path allowlist, validation rejection)
- Thread create/update with anchor metadata round-trips
- Anchor offset clamping
- Listing filtered by path, by sync status, ordered by recent comments
- Comment add and link
- Thread delete cascades
- Status transitions setting `resolved_at` / `resolved_by`

Run: `./vendor/bin/phpunit tests/Unit/PageFeedbackServiceTest.php`.

## See also

- [Page Feedback (guide)](../guides/page-feedback.md) — user/admin walkthrough
- [Database Schema](schema.md) — full schema, where these tables live
- [Scheduled Tasks](scheduled-tasks.md) — push/pull/repair cadence
- [Subsystem Inventory](subsystem-inventory.md) — high-level system map
