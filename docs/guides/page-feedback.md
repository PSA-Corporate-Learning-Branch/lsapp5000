# Page Feedback

Pinned, page-anchored feedback notes that any signed-in user can drop on any page. Reviewers can triage them in a dashboard, comment back-and-forth, attach screenshots, and (optionally) sync each note to a GitHub issue so it shows up in the team's normal issue tracker.

## At a glance

- **Floating launcher** — every page has a "Feedback" button bottom-right. Click to open the side drawer.
- **Leave feedback** — in the drawer, click "Leave feedback" to open the note form directly, no pin required. It's tied to the current page by default, with a toggle to file it as general (site-wide) feedback instead.
- **Drop a pin** — in the drawer, click "Pin the exact spot", then click anywhere on the page to anchor a new note. A modal collects the title, body, and priority.
- **Rich notes** — the note field is a Markdown editor (bold, lists, links, preview); notes render as formatted Markdown on the thread page.
- **Built-in guidance** — the drawer and the note form each carry a short, expandable "how to write good feedback" disclosure (bug vs. idea; what a good bug report includes).
- **Per-page scope** — pins are scoped to the page they were dropped on, including htmx tabs (`?tab=...`) and the documentation hub (`?path=docs/...`). General feedback is not tied to any page and appears only in the dashboard.
- **Kanban dashboard** — `/feedback/` is a 4-column board (New / Backlog / In Progress / Closed). Drag cards to move them, or use each card's menu. Archived threads are hidden by default.
- **Thread page** — `/feedback/thread.php?id=N` is the per-thread workspace: comments, attachments, status, and GitHub controls.
- **GitHub mirror** — when enabled in settings, threads and comments push to a GitHub issue and pull replies back.

## Permissions

| Action | Required role |
|---|---|
| See the launcher and drawer | Any authenticated user |
| Drop a new pin / add a comment / upload an attachment | Any authenticated user |
| Open the review dashboard / view any thread | Any authenticated user |
| Change a thread's status, push/pull/repair GitHub sync, delete attachments, delete a thread | Admin (`role_level >= 1`) |

These are checked by `canViewPageFeedback()`, `canCreatePageFeedback()`, and `canModeratePageFeedback()` in `includes/auth.php`. The launcher is hidden entirely for unauthenticated requests.

## The drawer

Opens from the floating launcher. Shows:

- **Leave feedback** — opens the note form directly (no pin, no text selection). The note is scoped to the current page by default; a "This isn't about a specific page" checkbox files it as **general** feedback instead (stored under the `(general)` scope, with no page URL, so it surfaces only in the dashboard). The note field is the Markdown editor.
- **Pin the exact spot** (review mode) — toggles a crosshair cursor and a top-of-page banner. While active, clicking on the page (anywhere except the drawer or an existing pin) opens the "New page feedback" modal pre-filled with the click anchor. Press the banner's Cancel button or click the toggle again to leave review mode.
- **How to write helpful feedback** — an expandable disclosure with guidance on distinguishing a bug from an idea and what a good bug report contains. The same guidance (plus a title-prefix tip) appears at the top of the note form.
- **Hide pins on page** — when on, the on-page pin overlay is cleared. The drawer list still shows every thread; this is for reading the list without visual distraction.
- **Show only my feedback** — filters both the on-page pins and the drawer list to threads you authored.
- **Notes On This Page** — list of every thread anchored to the current URL scope. Click a row to jump to its thread page.
- **Open Review Dashboard** — link to `/feedback/`.

The two filter switches persist across pages and reloads via `localStorage` (`lsapp.pageFeedback.prefs.v1`). They're per-browser, not per-account.

## Pin anchoring

When you drop a pin, the system records the click coordinates plus a CSS selector and the leading 80 chars of the anchored element's text. On render, it finds the element via the selector and offsets within its current bounding rect, so the pin stays glued to the right paragraph even if the page reflows. If the selector resolves to a different element than the one you anchored against (text doesn't match), the pin falls back to the absolute click coordinates so it doesn't drift to the wrong place.

## Per-page scoping

Pins are scoped by `page_path`. A few special cases:

- **Tab-bearing pages** (e.g. `classes.php?tab=calendar`) keep `?tab=...` in the scope, so each tab gets its own pin set.
- **Documentation hub** (`/documentation/github-doc.php?path=docs/...`) preserves `?path=docs/...` in the scope, so each doc page is independent.
- All other query parameters are stripped — pins on `index.php?foo=bar` and `index.php?foo=baz` share a scope.

If you need pin-scope isolation for another tabbed page, see the implementation note in `reference/page-feedback.md`.

## Kanban dashboard (`/feedback/`)

Four-column board: **New**, **Backlog**, **In Progress**, **Closed**. Each card shows the thread title, priority, page path, comment count, and sync-status badge (when out of sync).

**Moving cards** (admin only):

- **Drag and drop** — drag a card to another column. The status updates server-side and the board refreshes.
- **Per-card menu** — the three-dot menu on each card lets you pick the destination column. Works without JavaScript (the form submits and the page reloads).

**Filters** (sidebar):

- Search (title or body)
- Priority
- Page path
- "Show only my feedback" toggle
- "Show archived" toggle — archived threads are hidden by default; toggle this on to see an archived section below the board.

The kanban does not have a "needs sync" or "recent comments" tab. Sync issues surface as badges on individual cards. To find threads that need sync, filter by `sync_status` via the JSON API or open `/feedback/api.php?action=list`.

## Thread page (`/feedback/thread.php?id=N`)

Two-column layout matching `course.php` / `class.php`:

- **Sidebar (left)**: status + priority panel, action links (View page, GitHub Issue link), GitHub sync card with Push / Pull / Repair buttons (admin only), moderation status form, sync history, metadata, danger-zone delete.
- **Main column**: the feedback body, attachments list with upload form, and a comment thread.

Comments from GitHub render with a "from GitHub" badge and a `view` link to the original comment.

### Status workflow

Five statuses map to four kanban columns plus an archived bucket:

| Status | Column | Meaning |
|---|---|---|
| `new` | New | Just submitted; awaiting triage. |
| `backlog` | Backlog | Triaged and ready to work on. |
| `in_progress` | In Progress | Actively being worked on. |
| `closed` | Closed | Resolved; no further action. |
| `archived` | (no column — hidden by default) | Parked, no longer actionable. |

Admins move threads between statuses by dragging cards or using the card menu on the kanban. Status maps to GitHub issue state:

| LSApp status | GitHub state |
|---|---|
| `closed`, `archived` | `closed` |
| `new`, `backlog`, `in_progress` | `open` |

A pull from GitHub flips the LSApp status to `closed` only if the local thread is currently active (`new`/`backlog`/`in_progress`); it won't blow away an explicit `archived`. A GitHub reopen drops the local thread back into `backlog` (the "ready to work on" lane, safer than re-marking it untriaged).

### Attachments

Per-thread file uploads. Limits enforced server-side:

- **Max size**: 10 MB per file
- **Allowed MIME types**: `image/png`, `image/jpeg`, `image/gif`, `image/webp`, `application/pdf`

Files land under `STORAGE_DIR/page_feedback/<thread_id>/<sha256>-<safe-name>`. SHA-256 is computed and stored, so a future content-addressable dedup is possible. The download link rewrites filenames safely; raw filenames from the upload aren't trusted on disk.

Anyone who can comment can attach. Only admins can delete attachments.

## GitHub sync

Each thread can mirror to a GitHub issue. The mirror is bidirectional:

- **Push** — sends the thread (and any pending local comments) to GitHub. Creates an issue if there isn't one yet, otherwise updates the existing one.
- **Pull** — re-reads the GitHub issue and imports any new comments back into LSApp. Updates `sync_status` to `synced` and refreshes labels/state.
- **Repair** — re-verifies the link to the existing issue. If the remote issue is gone, the local thread is downgraded to `orphaned` so it shows up in the "Needs sync" tab without retrying forever.

These run automatically on a cron schedule (push every 5 min, pull every 15 min, repair every 2 h) and on-demand from the thread sidebar.

### Configuration

Set under `app_settings` (Settings → GitHub):

| Key | Purpose |
|---|---|
| `page_feedback_enabled` | `'1'` to enable sync. Anything else (or unset) keeps everything LSApp-local. |
| `page_feedback_github_owner` | GitHub org/user that owns the issue tracker repo. |
| `page_feedback_github_repo` | Repo name that receives the issues. |
| `page_feedback_github_labels_default` | Comma-separated default labels added to every issue. The system also adds a `page:<normalized-path>` label automatically. |
| `page_feedback_public_base_url` | Optional. URL prefix used when the GitHub issue body links back to the page. |
| `page_feedback_github_project_owner` | Optional. Org/user that owns a Projects v2 board. When set together with `_project_number`, every newly-created issue is dropped into that project's backlog. |
| `page_feedback_github_project_number` | Optional. The integer in the project URL (`/orgs/<owner>/projects/<number>`). |
| `page_feedback_github_project_node_id` | Auto-populated cache of the resolved project node id. Cleared automatically when owner or number changes. Don't set by hand. |

GitHub authentication uses the same PAT configured for the documentation-hub and other GitHub features (set up under **Settings → GitHub** — see the [Application Settings guide](admin/settings.md)). When the project-add settings are populated, the PAT additionally needs `project` scope (classic) or *Projects: Read and Write* (fine-grained).

### Labels on the issue

Every push sends the full label list, so the labels on a GitHub issue mirror the LSApp thread state:

- `page:<path>` — which page the feedback was anchored to
- `priority:<value>` — `low`/`normal`/`high`/`critical`
- `status:<value>` — `new`/`backlog`/`in_progress`/`closed`/`archived` — replaced on every push, so when you drag a card between kanban columns the old `status:*` label disappears and the new one takes its place
- whatever's configured in `page_feedback_github_labels_default`

Status changes trigger an immediate push when the thread is linked to an issue and sync is enabled — the GitHub issue updates as soon as a kanban move completes, not on the next cron tick.

### What ends up on GitHub

The issue title is built from the thread's note title (or the page title if blank), prefixed with the page path. The body includes:

- Author attribution (the LSApp author's name, never the bot's identity)
- A link back to the page and to the thread page in LSApp
- The note body
- Anchor metadata (selector, captured text) to help reproduce

Each LSApp comment posts as a GitHub comment, prefixed with an attribution header so GitHub readers see who actually wrote it (since the bot/PAT owner is the GitHub author).

### Sync state machine

`page_feedback_threads.sync_status`:

- `pending` — created locally, hasn't been pushed yet
- `synced` — last push/pull succeeded
- `error` — last push or pull failed; `sync_error` has the message
- `orphaned` — the linked GitHub issue can't be found (deleted on GitHub side)

Comments have their own `sync_status` (`pending`/`synced`/`error`).

### Relationship sync

Threads can be linked as **parent/sub-issue** or **blocks/blocked-by**. These relationships are kept in sync with their GitHub counterparts (the new GA issue dependency feature) bidirectionally:

- **Push** — adding or removing a relationship in LSApp fires the matching GraphQL mutation (`addSubIssue`/`removeSubIssue`, `addBlockedBy`/`removeBlockedBy`).
- **Pull** — every `pullPageFeedbackThreadFromGitHub()` call reconciles the four relationship connections on the GitHub issue (`parent`, `subIssues`, `blockedByIssues`, `blockingIssues`) against `page_feedback_relationships`.

The reconcile rule is anchored on `github_synced`:

| GitHub | Local row | Action |
|---|---|---|
| Has it | Doesn't have it | **Insert** locally, `created_by='github-sync'`, `github_synced=1` |
| Doesn't have it | Has it, `github_synced=1` | **Delete** locally (GitHub-side deletion). The remove does NOT echo back to GitHub. |
| Doesn't have it | Has it, `github_synced=0` | **Keep** — unpushed local addition |

**Caveat — foreign issues.** Both endpoints of a relationship must be LSApp feedback threads linked to GitHub issues. If GitHub has a parent or blocked-by pointing at a hand-written non-feedback issue in the same repo, the reconcile silently skips it (counted as `skipped_foreign_issue` in the result). LSApp can't materialize a thread out of a foreign issue because it has no page anchor, viewport, or selector metadata.

**Pagination.** Each connection is queried at `first: 50`. If `pageInfo.hasNextPage` comes back true the reconcile surfaces a warning rather than silently truncating, so a thread with very large fan-in/fan-out fails loud.

**Cross-repo.** Out of scope for v1 — only relationships within the configured `page_feedback_github_repo` participate.

## Feedback window settings

Supers control the intake window at **Settings → Page Feedback** (`settings/page-feedback.php`):

- **Accepting new feedback** — the on/off switch for the drawer.
- **Auto-close date/time** — set a deadline and the `page_feedback_auto_close` task (runs every minute) flips intake off when it passes.
- **Closed message** — what visitors see instead of the feedback form while intake is off.

Existing threads stay visible and workable either way; the window only controls new submissions.

## Disabling without uninstalling

To temporarily turn off the launcher and drawer system-wide, the simplest path is gating `canViewPageFeedback()` in `includes/auth.php` to return `false`. The drawer markup, JS, and routes go away cleanly. The data and the dashboard remain accessible to whoever you re-grant.

To turn off only GitHub sync without affecting the local UI, set `page_feedback_enabled = '0'`. Pushes/pulls/repairs become no-ops; the manual buttons surface a "GitHub sync is disabled" hint instead.

## Troubleshooting

**Pin shows up at the top of the page, not where I clicked.** Older pins (created before the unique-selector fix) may have non-unique selectors. The fallback should put them at their captured pixel position. If a pin is wildly off, delete it and re-pin — new pins use `:nth-of-type()` selectors that survive reflows.

**Pin moved to the wrong page.** Before the doc-page-scoping fix, all `/documentation/github-doc.php?path=docs/...` pins collapsed onto a single page. The `tools/backfill_page_feedback_doc_paths.php` backfill rescopes them from each thread's `page_url`.

**"Open Review Dashboard" button has bad contrast.** That whole class of issue is now solved by the comprehensive button table in `assets/css/basic.css`. If you spot a button hover where the text disappears or contrast is low, run `php tools/check_button_contrast.php` and check whether some other inline `<style>` block is shadowing the table.

**GitHub push fails.** Open the thread, look at the sidebar's GitHub card — `sync_error` shows the last error. The most common cause is a missing/invalid `page_feedback_github_owner`/`_repo` setting, or the PAT not having `issues:write`.

**A thread is `orphaned`.** The remote issue was deleted. Either re-push (creates a new issue and clears the orphan flag) or delete the local thread.

## See also

- [Reference: Page Feedback](../reference/page-feedback.md) — schema, API endpoints, CLI tools, code map
- [Documentation Hub](documentation-hub.md) — the doc-page scoping integrates with this
- [Scheduled Tasks](../reference/scheduled-tasks.md) — push/pull/repair cadence
