# Build Checklist — LSApp Page Feedback

**Source concept:** LSApp-native page review/annotation system with GitHub Issues sync
**Checklist date:** 2026-04-28
**Scope:** Main LSApp application, local SQLite storage, GitHub Issues as workflow backend

This is the execution checklist version of the earlier assessment/spec work. It is organized by phase, and each phase is broken down by file with concrete responsibilities, functions, and test coverage.

## Current handoff state

Phase 1 is implemented in the working tree and verified locally.

Implemented files:

- [database/schema.sql](../../../database/schema.sql)
- [tests/setup.sql](../../../tests/setup.sql)
- [tools/migrate_page_feedback_phase1.php](../../../tools/migrate_page_feedback_phase1.php)
- [includes/auth.php](../../../includes/auth.php)
- [includes/footer.php](../../../includes/footer.php)
- [includes/page_feedback_service.php](../../../includes/page_feedback_service.php)
- [feedback/api.php](../../../feedback/api.php)
- [feedback/index.php](../../../feedback/index.php)
- [feedback/thread.php](../../../feedback/thread.php)
- [assets/css/page-feedback.css](../../../assets/css/page-feedback.css)
- [assets/js/page-feedback.js](../../../assets/js/page-feedback.js)
- [tests/Unit/PageFeedbackServiceTest.php](../../../tests/Unit/PageFeedbackServiceTest.php)
- [tests/Integration/PageFeedbackApiTest.php](../../../tests/Integration/PageFeedbackApiTest.php)
- [tests/Integration/PageFeedbackRenderingTest.php](../../../tests/Integration/PageFeedbackRenderingTest.php)

Verified locally:

- `php tools/migrate_page_feedback_phase1.php`
- `vendor/bin/phpunit tests/Unit/PageFeedbackServiceTest.php tests/Integration/PageFeedbackApiTest.php tests/Integration/PageFeedbackRenderingTest.php`
- `vendor/bin/phpcs includes/auth.php includes/footer.php includes/page_feedback_service.php feedback/api.php feedback/index.php feedback/thread.php tools/migrate_page_feedback_phase1.php tests/Unit/PageFeedbackServiceTest.php tests/Integration/PageFeedbackApiTest.php tests/Integration/PageFeedbackRenderingTest.php`

Important note:

- the first live error after implementation was caused by an unmigrated local DB, not by the feature code
- the migration was then run successfully against `storage/course_management.db`
- [feedback/api.php](../../../feedback/api.php) now returns a specific initialization error if `page_feedback_*` tables are missing

Recommended pickup point:

- proceed with Phase 2 only
- do not refactor Phase 1 unless a concrete bug appears
- keep sync one-way first: local thread/comment -> GitHub issue/comment
- defer pull sync until outbound sync is stable

## 1. Phase 1 — Local annotation MVP

Ship a working local-only feedback system before adding GitHub sync.

**Status:** Implemented and locally verified.

### 1a. Schema and migrations

#### [database/schema.sql](../../../database/schema.sql)

Add:

- `page_feedback_threads`
- `page_feedback_comments`
- `page_feedback_sync_runs`

Required columns:

- `page_feedback_threads`
  - `id`
  - `site_key`
  - `page_url`
  - `page_path`
  - `page_title`
  - `selector`
  - `selector_text`
  - `selector_hash`
  - `anchor_text_before`
  - `anchor_text_after`
  - `x`
  - `y`
  - `viewport_width`
  - `viewport_height`
  - `scroll_x`
  - `scroll_y`
  - `note_title`
  - `note_body`
  - `priority`
  - `status`
  - `visibility`
  - `created_by`
  - `created_at`
  - `updated_at`
  - `resolved_at`
  - `resolved_by`
  - GitHub linkage columns reserved for later phases
- `page_feedback_comments`
  - `id`
  - `thread_id`
  - `body`
  - `created_by`
  - `created_at`
  - `updated_at`
  - GitHub linkage columns reserved for later phases
- `page_feedback_sync_runs`
  - `id`
  - `direction`
  - `status`
  - `started_at`
  - `finished_at`
  - `items_processed`
  - `items_failed`
  - `log_json`

Add indexes:

- `idx_page_feedback_threads_path_status`
- `idx_page_feedback_threads_issue`
- `idx_page_feedback_threads_sync_status`
- `idx_page_feedback_threads_created_by`
- `idx_page_feedback_comments_thread`

#### [tests/setup.sql](../../../tests/setup.sql)

Mirror the schema changes from `database/schema.sql`.

Add audit triggers for:

- `page_feedback_threads`
- `page_feedback_comments`

Do not add audit triggers for `page_feedback_sync_runs`.

#### `tools/migrate_page_feedback_phase1.php`

Create a new CLI migration that:

- creates the three tables if missing
- creates the indexes
- creates or refreshes audit triggers
- is safe to run repeatedly

Functions:

- `migratePageFeedbackPhase1(PDO $db): void`

Tests:

- migration succeeds on empty DB
- migration succeeds when rerun
- audit triggers exist after migration

### 1b. Core service layer

#### `includes/page_feedback_service.php`

Create a new service file.

Functions:

- `createPageFeedbackThread(PDO $db, array $data, string $userId): array`
- `updatePageFeedbackThread(PDO $db, int $threadId, array $data, string $userId): array`
- `getPageFeedbackThread(PDO $db, int $threadId): ?array`
- `listPageFeedbackThreads(PDO $db, array $filters = []): array`
- `addPageFeedbackComment(PDO $db, int $threadId, string $body, string $userId): array`
- `setPageFeedbackStatus(PDO $db, int $threadId, string $status, string $userId): array`
- `validatePageFeedbackPriority(string $priority): string`
- `validatePageFeedbackStatus(string $status): string`
- `normalizePageFeedbackPath(string $path): string`

Behavior:

- enforce allowlists for `priority` and `status`
- trim note/comment content
- reject empty note bodies
- write `updated_at` on every thread mutation
- preload comment lists in `getPageFeedbackThread()`

Tests:

- creates thread with all anchor metadata
- rejects invalid priority
- rejects empty note body
- lists threads filtered by `page_path`
- adds comment linked to thread
- status transitions write `resolved_at` and `resolved_by` when appropriate

#### [includes/auth.php](../../../includes/auth.php)

Add permission helpers only.

Functions:

- `canViewPageFeedback(): bool`
- `canCreatePageFeedback(): bool`
- `canModeratePageFeedback(): bool`
- `canAdminPageFeedback(): bool`

Initial policy:

- authenticated users can view
- existing super/admin-capable users can create, moderate, and administer

Tests:

- existing auth tests if convenient
- otherwise cover through integration rendering tests

### 1c. API endpoints

#### [feedback/api.php](../../../feedback/api.php)

Create JSON endpoints.

Actions:

- `list`
- `thread`
- `create`
- `comment`
- `status`

Expected request payloads:

- `list`
  - `page_path`
  - optional `status`
  - optional `priority`
- `thread`
  - `id`
- `create`
  - `page_url`
  - `page_path`
  - `page_title`
  - `selector`
  - `selector_text`
  - `selector_hash`
  - `anchor_text_before`
  - `anchor_text_after`
  - `x`
  - `y`
  - `viewport_width`
  - `viewport_height`
  - `scroll_x`
  - `scroll_y`
  - `note_title`
  - `note_body`
  - `priority`
- `comment`
  - `thread_id`
  - `body`
- `status`
  - `thread_id`
  - `status`

Functions:

- `handlePageFeedbackList(PDO $db): void`
- `handlePageFeedbackThread(PDO $db): void`
- `handlePageFeedbackCreate(PDO $db, string $userId): void`
- `handlePageFeedbackComment(PDO $db, string $userId): void`
- `handlePageFeedbackStatus(PDO $db, string $userId): void`
- `readJsonInput(): array`
- `respondJson(array $payload, int $status = 200): void`

Tests:

- unauthorized requests are denied
- `create` persists a thread
- `comment` persists a comment
- `status` updates the thread
- `list` returns only current page items

### 1d. Review UI pages

#### `feedback/index.php`

Create the review dashboard.

Features:

- table of threads
- filters for `status`, `priority`, `page_path`, `created_by`, `sync_status`
- link to thread detail page

Functions:

- `loadPageFeedbackDashboardData(PDO $db, array $query): array`

Tests:

- page requires feedback permission
- dashboard renders thread rows and filters

#### `feedback/thread.php`

Create the thread detail page.

Features:

- thread metadata
- comment list
- add comment form
- status change controls
- GitHub metadata placeholder block for later phases

Functions:

- `loadPageFeedbackThreadOr404(PDO $db, int $threadId): array`

Tests:

- detail view renders thread body and comments
- missing thread returns 404

### 1e. Global page overlay

#### [includes/footer.php](../../../includes/footer.php)

Conditionally load the feedback assets for authorized users only.

Add:

- page feedback launcher button container
- conditional asset includes

Do not hardcode the overlay on anonymous or unauthorized pages.

#### [assets/js/page-feedback.js](../../../assets/js/page-feedback.js)

Implement:

- detect current page path
- fetch existing pins from `feedback/api.php?action=list`
- render pins
- enter/exit review mode
- capture click coordinates and selector data
- open create modal
- post new thread
- open existing thread details

Functions:

- `initPageFeedback()`
- `loadPageFeedbackPins()`
- `renderPageFeedbackPins(threads)`
- `enterPageFeedbackMode()`
- `exitPageFeedbackMode()`
- `capturePageFeedbackAnchor(event)`
- `buildDomSelector(element)`
- `openPageFeedbackCreateModal(anchor)`
- `submitPageFeedbackThread(payload)`

#### [assets/css/page-feedback.css](../../../assets/css/page-feedback.css)

Implement styles for:

- floating feedback button
- pin markers
- sidebar or modal layout
- status/priority colors

Tests:

- integration test that authorized page output includes the feedback launcher
- integration test that unauthorized page output does not

### 1f. Phase 1 test files

#### [tests/Unit/PageFeedbackServiceTest.php](../../../tests/Unit/PageFeedbackServiceTest.php)

Cover:

- thread create
- thread update
- comment create
- filtering
- status transitions
- invalid payload rejection

#### `tests/Integration/PageFeedbackApiTest.php`

Cover:

- `create`
- `list`
- `thread`
- `comment`
- `status`
- auth gating

#### `tests/Integration/PageFeedbackRenderingTest.php`

Cover:

- footer/launcher inclusion for authorized users
- dashboard rendering
- thread detail rendering

## 2. Phase 2 — GitHub issue push

Add outbound sync from local threads/comments to GitHub Issues.

**Status:** Implemented and locally verified.

Implemented files:

- [includes/github_client.php](../../../includes/github_client.php) — added `getGitHubIssue`, `updateGitHubIssue`, `createGitHubIssueComment`, `listGitHubIssueComments`, `reopenGitHubIssue`
- [includes/page_feedback_github_service.php](../../../includes/page_feedback_github_service.php) — new sync service
- [feedback/api.php](../../../feedback/api.php) — `sync_thread` action
- [feedback/thread.php](../../../feedback/thread.php) — GitHub link + sync badge + Push now button
- [tools/page-feedback-push.php](../../../tools/page-feedback-push.php) — scheduled push job
- [includes/scheduler.php](../../../includes/scheduler.php) — registered `page_feedback_push`
- [database/schema.sql](../../../database/schema.sql) and [tests/setup.sql](../../../tests/setup.sql) — task seed + settings doc block
- [tests/Unit/PageFeedbackGitHubSyncTest.php](../../../tests/Unit/PageFeedbackGitHubSyncTest.php) — 18 tests

Decisions during implementation:

- Per-path repo routing was deferred (Phase 4 originally) and is no longer planned. `resolvePageFeedbackGitHubRepo()` always reads the global `page_feedback_github_owner` / `page_feedback_github_repo` settings.
- Sync is gated by `page_feedback_enabled = '1'`. Disabled is the default. Both the API action and the scheduled job no-op cleanly when disabled or unconfigured.
- Manual `sync_thread` requires `canModeratePageFeedback()` (admin+).
- The push job records each pass to `page_feedback_sync_runs` with status `success` / `partial` / `error` so the scheduler dashboard can surface failures.

### 2a. App settings

#### [database/schema.sql](../../../database/schema.sql)

Seed or document required settings:

- `page_feedback_enabled`
- `page_feedback_github_owner`
- `page_feedback_github_repo`
- `page_feedback_github_labels_default`
- `page_feedback_public_base_url`

#### [tests/setup.sql](../../../tests/setup.sql)

Seed the same settings for tests that exercise GitHub sync.

### 2b. GitHub client extensions

#### [includes/github_client.php](../../../includes/github_client.php)

Add:

- `getGitHubIssue(string $owner, string $repo, int $issueNumber): ?array`
- `updateGitHubIssue(string $owner, string $repo, int $issueNumber, array $fields): ?array`
- `createGitHubIssueComment(string $owner, string $repo, int $issueNumber, string $body): ?array`
- `listGitHubIssueComments(string $owner, string $repo, int $issueNumber): array`
- `reopenGitHubIssue(string $owner, string $repo, int $issueNumber): bool`

Keep the existing request/auth helpers and follow the same error-handling pattern as the current write tests.

Tests:

- create issue comment request formatting
- update issue request formatting
- reopen issue request formatting

### 2c. Page feedback GitHub sync service

#### `includes/page_feedback_github_service.php`

Create:

- `pushPageFeedbackThreadToGitHub(PDO $db, int $threadId): array`
- `pushPendingPageFeedbackComments(PDO $db, int $threadId): array`
- `buildPageFeedbackIssueTitle(array $thread): string`
- `buildPageFeedbackIssueBody(array $thread): string`
- `buildPageFeedbackIssueLabels(array $thread): array`
- `resolvePageFeedbackGitHubRepo(PDO $db, string $pagePath): array`

Issue title template:

- `[Page Feedback] {page_title}: {note_title}`

Issue body template:

```md
## LSApp Page Feedback

**Page:** `{page_path}`  
**Full URL:** `{page_url}`  
**Page Title:** `{page_title}`  
**Created By:** `{created_by}`  
**Priority:** `{priority}`  
**Status:** `{status}`

**Anchor Selector:** `{selector}`  
**Anchor Text:** `{selector_text}`  
**Coordinates:** `{x},{y}`  
**Viewport:** `{viewport_width}x{viewport_height}`  
**Scroll Offset:** `{scroll_x},{scroll_y}`

## Feedback

{note_body}

---
LSApp Thread ID: `{id}`  
LSApp Site Key: `{site_key}`
```

Label template:

- `page-feedback`
- `lsapp`
- `page:{page_path}`
- `priority:{priority}`

Behavior:

- create issue if thread has no linked GitHub issue
- update issue if thread already linked
- create issue comments for unsynced local comments
- persist `github_issue_number`, `github_issue_url`, `github_comment_id`, sync timestamps, and sync status

Tests:

- issue title generation is stable
- issue body generation includes all anchor metadata
- label generation normalizes page path safely
- new thread push stores issue metadata
- local comment push stores GitHub comment metadata

### 2d. API and UI additions

#### `feedback/api.php`

Add action:

- `sync_thread`

Payload:

- `thread_id`

Behavior:

- push one thread and its pending comments to GitHub

Tests:

- manual sync succeeds for a linked config
- sync errors return JSON error payload

#### `feedback/thread.php`

Add:

- GitHub issue link
- sync status badge
- manual `Push now` action

Tests:

- thread detail renders GitHub link when present

### 2e. Scheduled push job

#### `tools/page-feedback-push.php`

Create CLI job.

Functions:

- `runPageFeedbackPush(PDO $db, bool $dryRun = false): array`

Behavior:

- load pending/error threads
- push in batches
- push pending/error comments
- write to `page_feedback_sync_runs`

#### [includes/scheduled_tasks.php](../../../includes/scheduled_tasks.php)

Register:

- `page_feedback_push`

#### [schema.sql](../../../schema.sql)

Seed the scheduled task if task seeds live there.

#### [tests/setup.sql](../../../tests/setup.sql)

Mirror the scheduled task seed.

Tests:

- scheduled task is registered
- push run records success/failure counts

### 2f. Phase 2 test files

#### `tests/Unit/PageFeedbackGitHubSyncTest.php`

Cover:

- issue title/body/labels
- create issue
- update issue
- create GitHub comment
- sync status transitions

Reuse the GitHub hook style from:

- [tests/Unit/GithubClientWriteTest.php](../../../tests/Unit/GithubClientWriteTest.php)

## 3. Phase 3 — GitHub pull and two-way sync

Add inbound sync from GitHub back to LSApp.

**Status:** Implemented and locally verified.

Implemented files:

- [database/schema.sql](../../../database/schema.sql) and [tests/setup.sql](../../../tests/setup.sql) — added `source` column ('local' | 'github') on `page_feedback_comments`; refreshed audit triggers
- [tools/migrate_page_feedback_phase3.php](../../../tools/migrate_page_feedback_phase3.php) — idempotent migration that adds the column and refreshes the comment audit triggers
- [includes/page_feedback_github_service.php](../../../includes/page_feedback_github_service.php) — `pullPageFeedbackThreadFromGitHub`, `repairPageFeedbackThreadSync`, `mapGitHubIssueStateToPageFeedbackStatus`, `importPageFeedbackGitHubComments`
- [feedback/api.php](../../../feedback/api.php) — `pull_thread` and `repair_thread` actions
- [feedback/thread.php](../../../feedback/thread.php) — `Pull now`, `Repair link`, "from GitHub" comment marker
- [tools/page-feedback-pull.php](../../../tools/page-feedback-pull.php) — scheduled pull job (every 15 min)
- [tools/page-feedback-repair.php](../../../tools/page-feedback-repair.php) — scheduled repair job (every 2 hours)
- [includes/scheduler.php](../../../includes/scheduler.php) — registered `page_feedback_pull` and `page_feedback_repair`

Decisions during implementation:

- Pulled comments are inserted with `source = 'github'`, `created_by = github:<login>`, and `sync_status = 'synced'`. Re-pulling is idempotent — existing rows are matched by `(thread_id, github_comment_id)`.
- `mapGitHubIssueStateToPageFeedbackStatus()` only flips local status when GitHub disagrees with the local closed/open polarity. Triaged/in-progress/archived are preserved across pulls.
- A 404 from GitHub during pull or repair downgrades the thread to `sync_status = 'orphaned'` rather than dropping the link, so admins can still see what happened. Orphaned threads are skipped by the pull job and surfaced to the repair job.
- The repair job picks up both `error` and `orphaned` threads so a re-created remote issue can recover automatically.

### 3a. Schema refinement

#### [database/schema.sql](../../../database/schema.sql)

Add to `page_feedback_comments` if not already present:

- `source TEXT NOT NULL DEFAULT 'local'`

Allowed values:

- `local`
- `github`

#### [tests/setup.sql](../../../tests/setup.sql)

Mirror the column and constraints.

#### `tools/migrate_page_feedback_phase3.php`

Add migration for the new column if Phase 1 shipped first.

### 3b. Pull service

#### `includes/page_feedback_github_service.php`

Add:

- `pullPageFeedbackThreadFromGitHub(PDO $db, int $threadId): array`
- `repairPageFeedbackThreadSync(PDO $db, int $threadId): array`
- `mapGitHubIssueStateToPageFeedbackStatus(string $githubState, string $currentStatus): string`

Behavior:

- fetch issue by number
- update local GitHub metadata
- import GitHub comments by `github_comment_id`
- close/reopen local status based on GitHub state
- mark missing issues as `orphaned`

Tests:

- closed GitHub issue maps local thread to `resolved`
- reopened issue preserves an open local state
- remote comments are imported once
- missing remote issue marks thread orphaned

### 3c. API and UI additions

#### `feedback/api.php`

Add actions:

- `pull_thread`
- `repair_thread`

Payload:

- `thread_id`

Tests:

- pull updates thread status
- repair flags orphaned issue state correctly

#### `feedback/thread.php`

Add:

- imported GitHub comments marker
- manual `Pull now`
- manual `Repair link`

### 3d. Scheduled pull and repair jobs

#### `tools/page-feedback-pull.php`

Create:

- `runPageFeedbackPull(PDO $db, bool $dryRun = false): array`

Behavior:

- iterate linked non-archived threads
- fetch remote issue + comments
- store sync run summary

#### `tools/page-feedback-repair.php`

Create:

- `runPageFeedbackRepair(PDO $db, bool $dryRun = false): array`

Behavior:

- retry errored sync rows
- verify linked issue existence
- downgrade broken links to `orphaned`

#### [includes/scheduled_tasks.php](../../../includes/scheduled_tasks.php)

Register:

- `page_feedback_pull`
- `page_feedback_repair`

#### [tests/setup.sql](../../../tests/setup.sql)

Mirror the scheduled task seed changes.

Tests:

- pull job processes linked threads
- repair job catches missing issues

## 4. Phase 4 — Attachments, dashboard polish, sync history

Finish the feature set for day-to-day use.

**Status:** Implemented and locally verified, with two pieces explicitly dropped during planning:

- **Per-path repo routing (`page_feedback_repo_map`)** — out of scope. Every thread routes to the global `page_feedback_github_owner` / `page_feedback_github_repo` settings.
- **Strict status-transition state machine** — out of scope. Moderators retain free-form transitions on the status dropdown.
- **Dedicated `feedback/settings.php`** — skipped. The Page Feedback Sync card on `settings/github.php` already covers the configurable surface.

Implemented files:

- [database/schema.sql](../../../database/schema.sql) and [tests/setup.sql](../../../tests/setup.sql) — added `page_feedback_attachments` table with audit triggers
- [tools/migrate_page_feedback_phase4.php](../../../tools/migrate_page_feedback_phase4.php) — idempotent migration for the attachments table and its audit triggers
- [includes/page_feedback_attachment_service.php](../../../includes/page_feedback_attachment_service.php) — `attachPageFeedbackFile`, `listPageFeedbackAttachments`, `getPageFeedbackAttachment`, `deletePageFeedbackAttachment` with MIME allowlist (PNG/JPEG/GIF/WebP/PDF), 10 MB cap, sha256-prefixed filenames under `STORAGE_DIR/page_feedback/<thread_id>/`
- [feedback/attachments.php](../../../feedback/attachments.php) — secure download endpoint that re-checks thread access and serves files inline by default, attachment via `?download=1`
- [feedback/thread.php](../../../feedback/thread.php) — attachment upload form and list, sync history block, danger-zone delete now also clears attachment files from disk
- [feedback/index.php](../../../feedback/index.php) — All / Mine / Needs sync / Recently commented tabs with preserved filter state
- [includes/page_feedback_service.php](../../../includes/page_feedback_service.php) — `listPageFeedbackThreads()` extended with `sync_status` filter and `order=recent_comments` mode
- [includes/page_feedback_github_service.php](../../../includes/page_feedback_github_service.php) — `getPageFeedbackSyncRunsForThread()` for the per-thread sync history block

The existing **Push now** button already PATCHes the GitHub issue with the freshly-rebuilt title, body, and labels, so a separate "Rebuild issue body" verb was redundant and not added.

### 4a. Attachments

#### [database/schema.sql](../../../database/schema.sql)

Add:

- `page_feedback_attachments`

Columns:

- `id`
- `thread_id`
- `comment_id`
- `filename`
- `mime_type`
- `size_bytes`
- `storage_path`
- `sha256`
- `created_by`
- `created_at`

#### [tests/setup.sql](../../../tests/setup.sql)

Mirror the table and any indexes.

#### `includes/page_feedback_service.php`

Add:

- `attachPageFeedbackFile(PDO $db, int $threadId, array $file, string $userId): array`
- `listPageFeedbackAttachments(PDO $db, int $threadId): array`

Behavior:

- store files under a dedicated app storage folder
- hash each file
- validate file size and MIME allowlist

#### `feedback/attachments.php`

Create secure download/serve endpoint.

Tests:

- upload persists metadata
- unauthorized access denied
- thread page renders attachment links

### 4b. Repo routing

#### [database/schema.sql](../../../database/schema.sql)

Add:

- `page_feedback_repo_map`

Columns:

- `id`
- `path_prefix`
- `github_owner`
- `github_repo`
- `is_active`

#### [tests/setup.sql](../../../tests/setup.sql)

Mirror the table and indexes.

#### `includes/page_feedback_github_service.php`

Enhance:

- `resolvePageFeedbackGitHubRepo(PDO $db, string $pagePath): array`

Behavior:

- longest matching active `path_prefix` wins
- fallback to global page feedback repo settings

Tests:

- exact prefix wins over shorter prefix
- global fallback used when no match exists

### 4c. Admin settings UI

#### `feedback/settings.php`

Create admin-only page for:

- enable/disable feature
- default GitHub owner/repo
- default labels
- repo map management

Functions:

- `loadPageFeedbackSettings(PDO $db): array`
- `savePageFeedbackSettings(PDO $db, array $input): void`

Tests:

- admin-only access
- repo map save/update flow

### 4d. Workflow polish

#### `includes/page_feedback_service.php`

Add stricter status transition helper:

- `assertValidPageFeedbackStatusTransition(string $from, string $to): void`

Initial transitions:

- `open -> triaged`
- `triaged -> in_progress`
- `in_progress -> resolved`
- `resolved -> closed`
- any open state -> `archived`
- `closed -> triaged`

Tests:

- valid transitions pass
- invalid transitions are rejected

#### `feedback/index.php`

Enhance dashboard with:

- `My assigned issues`
- `Needs sync`
- `Recently commented`
- GitHub status badges

#### `feedback/thread.php`

Enhance with:

- attachment list
- sync history block
- `Open in GitHub`
- `Rebuild issue body`

## 5. Cross-phase conventions

Use these conventions in every phase.

### 5a. Files and paths

New files expected by the end of the feature:

- `includes/page_feedback_service.php`
- `includes/page_feedback_github_service.php`
- `feedback/index.php`
- `feedback/thread.php`
- `feedback/api.php`
- `feedback/attachments.php`
- `feedback/settings.php`
- `assets/js/page-feedback.js`
- `assets/css/page-feedback.css`
- `tools/migrate_page_feedback_phase1.php`
- `tools/migrate_page_feedback_phase3.php`
- `tools/page-feedback-push.php`
- `tools/page-feedback-pull.php`
- `tools/page-feedback-repair.php`
- `tests/Unit/PageFeedbackServiceTest.php`
- `tests/Unit/PageFeedbackGitHubSyncTest.php`
- `tests/Integration/PageFeedbackApiTest.php`
- `tests/Integration/PageFeedbackRenderingTest.php`

### 5b. Security rules

- all API writes require authenticated users with feedback permission
- all admin pages require admin feedback permission
- local attachment serving must re-check thread access
- GitHub API failures must never break page rendering
- sync jobs log failures to `page_feedback_sync_runs` instead of failing silently

### 5c. Verification commands

At the end of each phase run:

- `php -l` on touched PHP files
- `vendor/bin/phpunit` for the new unit/integration tests
- `vendor/bin/phpcs` on all touched files
- `vendor/bin/phpstan analyse --memory-limit=512M` before Phase 2 or later merges

### 5d. Recommended implementation order

1. Phase 1 schema + local services + API
2. Phase 1 overlay + dashboard + tests
3. Phase 2 GitHub client extensions + push sync
4. Phase 3 pull sync + repair jobs
5. Phase 4 attachments + repo routing + settings + workflow polish

### 5e. Completion criteria

Phase 1 is done when:

- reviewers can pin local notes on pages
- notes render back on reload
- dashboard and thread detail pages work

Phase 2 is done when:

- a local thread can create or update a GitHub issue
- local comments can create GitHub issue comments

Phase 3 is done when:

- GitHub issue close/reopen state syncs back locally
- GitHub comments import cleanly without duplication

Phase 4 is done when:

- attachments work
- repo routing works
- settings and workflow controls are usable without code edits
