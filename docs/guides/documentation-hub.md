# Documentation Hub

This guide covers the internal documentation browser and editor at `/documentation/`. Testing 123.

## What It Is For

The Documentation Hub is a searchable, GitHub-synced viewer for the repository's `docs/` directory. Admins can also edit documentation pages in-app, with each save committed straight back to the repository.

It is useful when you want to:

- search documentation from inside the app
- browse docs by folder
- open rendered markdown pages without leaving LSApp
- **edit documentation pages in-app and have the changes commit to the repository (admins)**
- review the change history of any page
- confirm whether documentation sync is current

## Access

| Capability | Required role |
|------------|---------------|
| Browse, search, view rendered pages | Any authenticated user |
| View change history (per page) | Any authenticated user |
| Edit a page | Admin (`role_level >= 1`) **and** documentation writes enabled in settings |

## Main Features

### Root View

The root view loads the rendered `docs/README.md` content when synced docs are available.

### Search

Search uses the `github_docs` mirror and FTS-backed search results, not a live filesystem scan of local markdown files.

### Directory Browsing

You can browse synced documentation folders and open individual markdown files through the rendered viewer.

### Editing Pages (Admins)

Admins can edit any page under `docs/` directly from the viewer.

**To enable editing**, a super user must visit `/settings/github.php` and set:

- **Documentation write mode** to `Direct-to-main`
- **Repository** to `lsapp5000` (the default — only change for testing)
- **Rate limit (writes per hour, per user)** to a sensible ceiling (default: 30)

A GitHub Personal Access Token must already be saved on that page; the write toggle won't activate without one.

**To edit a page:**

1. Open the page in the viewer.
2. Click the **Edit** button in the page header.
3. Make your changes in the EasyMDE editor.
4. Click **Save changes**.

The change commits to GitHub `main` immediately, the local view updates inline, and you're returned to the viewer with a "Page saved." flash. Every commit message is suffixed with `[skip ci]` so doc edits don't trigger a full CI run.

**Commit format**

```
docs: update docs/guides/leave-calendar.md [skip ci]

Edited by Allan Haggett (ahaggett) via LSApp Documentation
```

**Stale upstream banner**

If the page was edited on GitHub (or by another admin in another tab) since the local mirror was last synced, the editor shows a banner:

> **Upstream is ahead of our cache.** This page was updated on GitHub after we last synced. You're editing the latest upstream version — your changes will overwrite whatever is currently on `main`.

The textarea is always populated with the latest upstream content, never the stale cache, so there's no risk of unknowingly overwriting something with a stale version.

**Conflict handling (mid-edit collision)**

If someone else commits to the same file *while you're editing*, the save will fail with a 409 conflict. You'll see a side-by-side view comparing the latest GitHub version to your attempted save. The only forward path is **Reload upstream and re-edit** — there's no force-overwrite button. This is intentional: you have to look at the new upstream content and decide how to merge your changes back in.

**Rate limit**

Writes are capped per user, per hour (default 30). If you hit the ceiling you'll see "Hourly documentation write limit reached." Wait an hour, or have a super user raise the limit in settings.

### Page Change History

Every change to a documentation page (whether from the in-app editor or the hourly sync from GitHub) writes a row to the audit log.

**To see the history of a page:**

1. Open the page in the viewer.
2. Click **History** in the page header.

You'll land on the audit log filtered to `entity_type = github_docs` and `entity_id = <path>`. You can see every change in chronological order, with the actor's IDIR (or `cli` for sync-driven updates) and the SHA-to-SHA diff in each row.

The History link is visible to all authenticated users — read-only audit, even when editing isn't enabled for the user.

## Operational Dependency

This subsystem depends on the `github_docs_sync` scheduled task. If the sync has not run, the documentation browser will have limited or no mirrored content.

## What It Is Not

It is not:

- a custom microsite for Snowplow
- a separate video embedding application
- a general file browser

Those topics may still be documented in markdown guides, but they are not standalone pages under `documentation/` unless the synced docs contain them.

## Troubleshooting

### Search returns nothing

Check whether:

- docs have been synced
- the `github_docs` table exists and has content
- your search term is broad enough

### A markdown link looks wrong

The viewer rewrites relative markdown links into internal doc-viewer links. If a link fails, check whether the target file actually exists in the repo's `docs/` directory.

### Edit button is missing

The Edit button only appears when *all* of these are true:

- You are signed in as an admin (`role_level >= 1`).
- A super user has set **Documentation write mode** to `Direct-to-main` in `/settings/github.php`.
- A GitHub PAT is saved on the same settings page.

If any one is missing, the button is hidden. The History link is unaffected — it stays visible regardless.

### "GitHub API is not configured" on save

The PAT was deleted, expired, or was never saved. A super user needs to re-save the token on `/settings/github.php`.

### "GitHub rejected the request: ..." on save

GitHub returned a 422 with a specific reason in the message. Common causes:

- The repository name in settings is wrong.
- The PAT doesn't have write permission on the configured repo.
- The path or filename has characters GitHub doesn't accept (the in-app validator allows letters, numbers, `.`, `_`, `-` only).

## Related

- [Scheduled Tasks](../reference/scheduled-tasks.md)
- [Analytics and Reports](analytics-and-reports.md)
- [Documentation Index](../README.md)
