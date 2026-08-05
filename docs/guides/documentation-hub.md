# Documentation Hub

This guide covers the internal documentation browser and editor at `/documentation/`.

## What It Is For

The Documentation Hub is a searchable, GitHub-synced viewer for the repository's `docs/` directory. Admins can also edit documentation pages in-app, with each save committed straight back to the repository.

It is useful when you want to:

- search documentation from inside the app
- browse docs by function, team, or type
- open rendered markdown pages without leaving LSApp
- **edit documentation pages in-app and have the changes commit to the repository (admins)**
- **import `.docx` Word documents as new Markdown pages, including embedded images (admins)**
- **export any page as a `.docx` Word document for offline editing (any user)**
- review the change history of any page
- confirm whether documentation sync is current

## Access

| Capability | Required role |
|------------|---------------|
| Browse, search, view rendered pages | Any authenticated user |
| View change history (per page) | Any authenticated user |
| Edit a page | Admin (`role_level >= 1`) **and** documentation writes enabled in settings |
| Import a Word document | Admin (`role_level >= 1`), documentation writes enabled, and a healthy Pandoc binary |
| Export a page to Word | Any authenticated user, with a healthy Pandoc binary |
| Update a page from Word | Admin (`role_level >= 1`), documentation writes enabled, and a healthy Pandoc binary |
| Manage documentation sections | Admin (`role_level >= 1`) |

## Main Features

### Layout and Sidebar

The documentation hub uses the same left **sidebar** across the app — the landing,
every rendered page, the **Sections** admin, the **Dashboard**, and the **Import
Word** and **New page** forms. It holds the **search** box, the hub menu
(**Documentation home**, **Dashboard**, and — for admins — **Sections**, **Import
Word**, and **New page**, with the current page's item highlighted), and a
collapsible **Your bookmarks** card under the menu (archived pages excluded). The
**page editor** shows a different sidebar: a **Page settings** panel with the **Move
or rename** and **Delete** controls, plus a **Back to viewer** link. The sidebar
collapses on narrow screens via the toggle button beside the page heading; with no
JavaScript it simply stays open.

### Root View

The root view is **generated**, not a rendered README. At the top, the **For
[Team]** area is a two-column layout: the viewer's curated team sections (expanded)
on the left, and a **Your functions** panel on the right listing the functions the
viewer is assigned to (via the org function map), each with its linked docs. Below
that come the global **Everyone** sections and the **label-driven browse**: a
**By function** group, an **Unfiled** bucket (pages not yet linked to a function,
team, or section — a nudge to organise them, grouped by type), and a collapsed **Browse by type**
facet (Guide / Reference / Development / …) that replaces the old raw-folder
outline. `docs/README.md` is no longer dumped on the landing — it still lives in
the repo and opens like any other page via its direct link.

### Search

Search uses the `github_docs` mirror and FTS-backed search results, not a live
filesystem scan of local markdown files. The search box lives in the sidebar.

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
2. Click the **Edit** button in the page's sidebar.
3. Make your changes in the EasyMDE editor.
4. Click **Save changes**.

**Paste from the web as Markdown.** In the editor, pasting content copied from a
web page is converted to Markdown automatically (headings, lists, links, tables,
and emphasis are preserved; images keep their original URLs). Conversion runs
server-side through Pandoc, the same binary used for Word import/export. Plain
text pastes are untouched, and if conversion is unavailable the paste falls back
to the plain text — so paste always does something sensible.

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

Every change to a documentation page (whether from the in-app editor or the scheduled GitHub sync (every 6 hours)) writes a row to the audit log.

**To see the history of a page:**

1. Open the page in the viewer.
2. Click **History** in the sidebar's **Actions** menu.

You'll land on the audit log filtered to `entity_type = github_docs` and `entity_id = <path>`. You can see every change in chronological order, with the actor's IDIR (or `cli` for sync-driven updates) and the SHA-to-SHA diff in each row.

The History link is visible to all authenticated users — read-only audit, even when editing isn't enabled for the user.

### Creating New Pages (Admins)

From the directory browser at `/documentation/`, admins see a **New page** button next to the page title. Clicking it opens a form with:

- **Type** — a dropdown of doc types (Guide, Reference, Development, General). The type *is* the physical folder: the page is filed under `docs/<type>/`. You no longer pick a raw folder — functions, teams, and sections organise the page inside the app (set them from the page's **Links**). An unrecognised type falls back to `docs/general/`, never the bare `docs/` root.
- **Title** — required. Becomes the first `#` heading of the page if your body doesn't have one.
- **Filename** — optional. If left blank, it's auto-derived from the title (`Statement on A11Y` → `statement-on-a11y.md`). The `.md` suffix is appended automatically.
- **Body** — Markdown, EasyMDE-backed. May start with its own `# Heading` — if it does, the title-as-heading is not prepended.

The button passes the currently-browsed folder via `?dir=`, so creating a new page from inside `docs/guides` pre-selects the matching **type**.

**Validation:**

- Path must start with `docs/` and end with `.md`.
- Path segments may only contain letters, numbers, `.`, `_`, and `-` (no spaces, no slashes other than separators).
- A fresh GitHub HEAD is checked before committing — if the path already exists, the form re-renders with your input preserved and a clear "A page already exists" flash.

The created page is searchable immediately — no waiting for the sync cron, thanks to the FTS-sync triggers added in this phase.

### Importing Word Documents (Admins)

Admins can create a new page from a modern Word document:

1. Open the target folder in `/documentation/`.
2. Click **Import Word** beside **New page**.
3. Select a `.docx` file up to 10 MB and click **Convert and preview**.
4. Review the rendered Markdown and extracted-image count.
5. Choose the **type** (which files it under `docs/<type>/`), page title, and filename.
6. Click **Commit page and images**.

The upload is converted locally by Pandoc; LSApp does not send the Word document
to an external conversion service. Embedded PNG, JPEG, GIF, and WebP images are
extracted into the page's `media/` folder with deterministic, content-hashed
filenames. The page and each image are then committed to GitHub `main` using the
same documentation write integration as the editor.

The preview is private to the admin who created it and expires after two hours.
Successful imports and failed conversions clean up their working files. Abandoned
previews are pruned during later imports.

**Round-trip updates.** There are two ways in: from the page itself, **⋮ More →
Update from Word** (pre-targets that page), or by uploading a file you exported
through the normal **Import Word** — if the `.docx` carries the invisible
`LSAppDocPath` marker, the review screen offers to **update that page in place**.
Either way, updating writes to the existing path, so the page keeps its owner,
bookmarks, and function links, and the owner is notified just as with an in-app
edit. Images that already exist (same content) are skipped; changed images are
added. You can always choose *Create a new page instead*.

Important limits and behaviour:

- Legacy `.doc` files are not accepted; save them as `.docx` first.
- LSApp validates the ZIP package as a real DOCX before running Pandoc and rejects
  compressed packages that expand beyond the safety limit.
- Conversion has a 60-second timeout and a memory ceiling.
- A fresh GitHub check is made for the page and every extracted image before any
  write. Imports never overwrite existing files.
- Each image and the Markdown page count as separate writes against the hourly
  documentation limit.
- Word layout is not a one-to-one match for Markdown. Review tables, callouts,
  captions, and complex formatting in the preview and edit the new page afterward
  if it needs cleanup.

If the import form says Pandoc is unavailable, a super user can see the configured
binary path and live `pandoc --version` result under **Settings → GitHub →
Documentation Writes**. See the
[production deployment guide](../development/production-deployment.md#portable-pandoc-for-word-imports)
for the no-installer Windows setup.

### Exporting Pages to Word

Anyone who can read a page can download it as a Word document:

1. Open the page in `/documentation/`.
2. Click the **Actions** menu in the page's sidebar and choose **Export to Word**.

Pandoc converts the page's stored Markdown to `.docx` using the same portable
binary and shell-free runner as the import above (reversed: Markdown → Word).
The page's images are fetched and embedded so the document is self-contained,
reusing the image proxy's cache. If an image can't be fetched it is left as a
link rather than failing the whole export.

The export carries an invisible `LSAppDocPath` property recording which page it
came from. This is the anchor for **round-trip editing**: when you re-upload the
file through Word import, the review screen offers to **update that same page in
place** rather than creating a copy (see the import section above). When Pandoc
isn't configured, the action reports a clear "Word export is unavailable" message
instead of a raw error.

### Moving or Renaming Pages (Admins)

The editor's **Page settings** sidebar has a **Move or rename this page** `<details>` reveal. Expand it, type a new path (e.g. change folder, change filename, or both), and click Move/rename.

GitHub records this as a **create at the new path + delete at the old path** — two separate commits — and the in-app history mirrors that with two audit rows. The original page is gone from the local mirror immediately; the new path renders the same content on its own viewer URL.

**Caveat:** internal markdown links to the renamed page (`[…](old-name.md)` inside other docs) are **not** auto-updated. You'll need to grep for them and update by hand. There's no in-app link checker yet.

**`partial_rename`:** if GitHub creates the new file but fails to delete the old one (e.g. someone else committed to the old path mid-rename, returning 409), the in-app flash explains what happened. You're left with two pages briefly; visit the old path and delete it manually if needed.

### Archiving Pages (Admins)

Stale-but-worth-keeping pages can be **archived** instead of deleted. The page viewer has an **Archive** button in its header (next to Edit/History); clicking it moves the file under `docs/archive/`, preserving its sub-path (`docs/guides/foo.md` → `docs/archive/guides/foo.md`). Archiving is just a move — the same create-at-new + delete-at-old machinery as rename, so the content stays fully versioned in GitHub and browsable. No SHA is entered by hand; the handler reads the current SHA from GitHub itself.

When you view a page that's already archived, the button becomes **Restore** (and an "Archived" badge appears in the page's sidebar). Restoring strips the `docs/archive/` prefix so the page returns to exactly where it came from.

**Invisible in-app.** Once archived, a page is removed from *everywhere* in the app — it never appears in search, the folder browser (the `docs/archive` folder is not shown, and navigating to it redirects to the docs home), the page picker, or documentation sections. As far as the app is concerned an archived page lives only on GitHub. The one exception is its **direct viewer link**: opening it still shows the "Archived" badge and the **Restore** button, so restoring is one click (the archive action's flash hands you that URL). "Archived" is derived purely from the `docs/archive/` path prefix, so it needs no schema, flags, or extra sync bookkeeping.

### Deleting Pages (Admins)

The editor's **Page settings** sidebar has a **Delete this page** `<details>` reveal below the rename block. Expand it, then click "Yes, delete `<path>`". Two-step intent — opening the reveal, then clicking the destructive button — replaces the JS confirm() popup that this codebase otherwise wouldn't allow.

A successful delete:

- Commits a delete to GitHub `main` immediately.
- Removes the page from the local mirror.
- Writes an audit `delete` row.
- Redirects you back to `/documentation/` with a success flash.

**There is no in-app undo.** The page can be restored via GitHub's UI by reverting the delete commit, but nothing in LSApp can recover it.

## Sections (Admins)

Admins can group documentation pages into **sections** and scope each to teams, via
**Sections** in the documentation sidebar (`/documentation/sections.php`). Each
section has a name, an ordered list of pages (added with the page picker), and an
optional set of teams. A section with **no teams** is global (everyone); a section
scoped to a team is featured to members of that team **and its sub-teams** (scope
rolls up `teams.parent_team_id`, so a Coaching member also sees Leaders sections).

Scoping is **surfacing, not access control** — every page stays viewable and
searchable by any authenticated user regardless of section. On the documentation
landing, curated sections come first and are **expanded** — grouped under a
heading named after the viewer's team (e.g. **For Operations & Technology**, or
**For your team** when the team isn't known) for team-scoped sections, and
**Everyone** for global ones. (Your bookmarks live in the sidebar now, not beside
these sections.) Below them comes the **label-driven browse** — a **By function**
group, an **Unfiled** bucket (pages with no function, team, or section — a nudge to
organise them, themselves grouped by type), and a **Browse by type** facet that lists each doc **type** (Guide,
Reference, Development, …) as a **collapsed** section of all its pages, with a page
count in each summary. Browse-by-type replaces the old raw-folder outline: it groups
by the same top-level folders but shows the type **label**, not the folder slug.
(Each section is a native `<details>`, so the whole landing works with no
JavaScript.)

Every doc page shows its linkages **prominently at the top** (#370), in place of a
folder breadcrumb: **Section** and **Team** on one line (the sections the page
belongs to, and the team(s) those sections are scoped to — each team linking to its
team page, or **Everyone** for a global section), with **Function** below (each
linking to the function map). A page with no linkages shows an **Unfiled** hint
instead. Admins manage the links **inline in the page's sidebar** under **Links** —
a type-ahead picker plus remove chips for functions and sections alike, no trip to
the function map or the sections admin. The picker is a progressive enhancement:
with JS off it falls back to a plain dropdown.

## Bookmarks

Any signed-in user can bookmark a documentation page with the **Bookmark** button in the page header. Bookmarks are personal — you only ever see your own — and they show up in two places: a **Bookmarked docs** card on your profile, and an optional **Bookmarked docs** dashboard widget. If a bookmarked page is later renamed, the bookmark follows it; if the page is deleted, it shows as unavailable so you can drop it.

## Page ownership

A page can have an **owner** — the person responsible for its content, so readers know who to ask. The **Owner** panel in the page's sidebar shows the current owner (to every reader) and offers the actions inline: any signed-in user can **claim** an unowned page for themselves; the owner or an admin can **release** it; and an **admin can assign or reassign** ownership to any person with the people picker. Every profile carries a **Documentation owned** card listing the pages that person owns — ownership is public, so anyone can see who is responsible. (Your **Bookmarked docs** card, by contrast, is private to you.)

When someone **edits an owned page in the hub**, the owner is emailed a short "your page was updated" notification (with who edited it and a link to review). The owner is not emailed about their own edits, and the notification respects the daily-digest preference. External edits made directly on GitHub don't trigger it. Ownership follows a page through a rename.

## Documentation Dashboard

The **Dashboard** link in the documentation sidebar opens a read-only overview at `documentation/dashboard.php` (any signed-in user). It carries the **same sidebar as the rest of the hub** (search, menu, bookmarks) with its section nav folded in, and it's a **progressive-disclosure** view — one section shown at a time, so you're never scrolling a wall of panels — and only the selected section's queries run:

- **Overview** — the totals (pages, folders, owned vs. unowned, bookmarks, function-linked, archived) and a per-folder breakdown.
- **Ownership** — an owners leaderboard, recent ownership claims, and the **Unowned pages** worklist (active pages with no owner; its count also rides along as a nav badge).
- **Activity** — recently updated pages, the ones longest since updated, and the most-bookmarked pages.
- **Linkages** — the function and team linkages: **Docs by function** (functions grouped by category, each expandable to its linked docs), **Functions without docs** (a coverage worklist), and **Docs by team** (sections and docs scoped per team). The function and team **names are links** — functions to the function map, teams to their card on the teams page.

Switching sections swaps the panel in place (htmx) and keeps the URL in sync; with no JavaScript each nav item is a plain link that loads the section as a full page.

When you **rename or move** a page, LSApp automatically repoints the inbound links in other pages to the new path (committed per page), so a rename never silently breaks references. **Archiving** a page instead leaves those links in place and just flags the pages that still point at it, since archiving is a winding-down signal rather than a move you'd want silently propagated.

## Operational Dependency

This subsystem depends on the `github_docs_sync` scheduled task. If the sync has
not run, the documentation browser will have limited or no mirrored content.
Word imports additionally require a working Pandoc executable configured through
`PANDOC_BINARY_PATH`; ordinary documentation browsing and editing do not.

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

### "Pandoc is unavailable" on Word import

Open **Settings → GitHub → Documentation Writes** as a super user. The Word
document imports status shows the exact configured executable and the health-check
failure. On Windows, confirm that:

- `PANDOC_BINARY_PATH` points directly to `pandoc.exe`, not just its folder.
- The file still exists after a side-by-side version upgrade.
- The IIS application-pool identity has read and execute permission on the portable
  Pandoc folder.
- AppLocker or antivirus has not blocked the new executable.

## Related

- [Scheduled Tasks](../reference/scheduled-tasks.md)
- [Dashboard](dashboard.md)
- [Documentation Index](../README.md)
