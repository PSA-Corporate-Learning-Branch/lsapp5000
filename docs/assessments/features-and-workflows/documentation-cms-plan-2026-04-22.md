# Documentation Sub-App: Mini-CMS Expansion

**Status:** Plan for review
**Date:** 2026-04-22
**Scope:** `documentation/` sub-app (the GitHub-backed docs browser at `/documentation/`)

## Goal

Expand the read-only GitHub-docs browser into a mini-CMS that lets admins
edit existing pages, create new pages, and upload Word documents that
get converted to Markdown — with every change committing back to the
repository so the sub-app and the repo stay in sync.

## What's already in place

- `documentation/index.php` + `github-doc.php` — render pages from the
  `github_docs` SQLite cache (columns: `path, name, directory, title,
  content, sha, size, synced_at`).
- `tools/github-docs-sync.php` — one-way sync from repo → DB, SHA-based
  change detection, runs on a cron.
- `includes/github_client.php` — already has both read (`githubApiRequest`,
  `getCachedRepoFile`) **and** write (`githubApiWrite`, `createGitHubIssue`)
  primitives, plus a libsodium-encrypted PAT in `app_settings`. The
  "can we write to the repo at all" question is already answered.

So we're building on working infrastructure, not starting from scratch.

## Design decisions (flag any to push back on)

1. **Direct-to-main by default**, gated behind an admin-only opt-in
   setting. A PR-flow mode can come later; for a small, trusted team the
   PR round-trip is a lot of friction for routine doc edits.
2. **Optimistic concurrency via `sha`** — GitHub's Contents API requires
   the current SHA on write. Fetch it fresh from the API immediately
   before saving (not from our DB cache) so we can't race with the cron
   or an upstream editor. On 409, show the user both versions and make
   them resolve before retrying.
3. **Bot commit identity, human attribution in the message** — commits
   are authored by the PAT owner; the real author goes in the commit
   message as `Edited by <displayName> (<IDIR>) via LSApp Documentation`.
   Per-user tokens would give real Git attribution but it's a much bigger
   change — defer.
4. **Admins only (`role_level >= 1`)** for writes from Phase 2 onward.
   No change to the read side.
5. **Word → Markdown via Pandoc** by default. See "Word conversion
   alternatives" below for the full set.

## Phased plan

### Phase 1 — Write primitives + conflict awareness (~150 LoC + tests, no user UI)

- `includes/github_client.php`:
  - `githubGetFileFresh($owner, $repo, $path, $branch)` — bypasses the
    cached helper; returns `{ content, sha }` straight from the API so
    we have the latest SHA before writing.
  - `githubWriteFile($owner, $repo, $path, $content, $commitMessage, $sha, $branch)`
    — wraps `PUT /contents/:path`, handles base64 encoding, takes optional
    `sha` for updates, returns structured error shape on 409/422/403.
  - `githubDeleteFile`, `githubRenameFile` (rename = write new + delete old).
- `settings/github.php`: new settings — **Documentation write mode**
  (`disabled | direct-to-main`), **Default branch** (`main`), **Commit
  author suffix** (default `via LSApp Documentation`).
- New service `includes/documentation_service.php` — path validation,
  commit-message composition, DB-row refresh after a successful write,
  409-retry dance.
- Unit tests: path-traversal rejection, base64 round-trip, stale-SHA
  conflict handling with mocked HTTP.

**Ship criterion:** a CLI-only "edit one known doc and commit" test
works end-to-end against a throwaway repo file.

### Phase 2 — Edit existing pages (~250 LoC)

- On `github-doc.php`, add an **Edit** button for admins. Clicking opens
  EasyMDE (already bundled) pre-populated from the DB content plus a
  silent fresh-SHA fetch. If the cached content differs from upstream,
  banner: *"This page was updated on GitHub after we last synced."*
- New handler `documentation/save.php`:
  - Sanitize title / content (reuse `sanitizeText`).
  - Call `githubWriteFile` with commit message
    `docs: update <path>\n\nEdited by <Name> (<IDIR>) via LSApp Documentation`.
  - On success: update the local `github_docs` row inline (don't wait
    for the cron).
  - On 409: render a diff + "reload upstream" button.
- Audit entry (`github_docs.updated`, path, user, new SHA).

**Ship criterion:** admin edits `docs/guides/leave-calendar.md`, sees
the change on GitHub seconds later, local view reflects it immediately.

### Phase 3 — Create a new page (~200 LoC)

- "New page" action on `documentation/index.php` → modal:
  - **Folder** dropdown from `SELECT DISTINCT directory FROM github_docs`
    plus "New folder…" text escape hatch.
  - **Filename** (auto-suffixed `.md`).
  - **Title** (first line; auto-prepended as `# <title>` if body doesn't
    start with a heading).
  - **Body** (EasyMDE).
- Validation: path must be under `docs/`, can't collide with an existing
  path (check cached `github_docs` **and** a fresh GitHub HEAD).
- Reuses Phase 1 `githubWriteFile` with no SHA (= create).
- Re-sync just the new row; redirect to the new page.

**Ship criterion:** admin creates `docs/guides/new-page.md` from the UI;
it lands in the repo and in the docs list.

### Phase 4 — Word → Markdown upload (~400 LoC + conversion binary)

- Admin-only `documentation/upload.php`:
  1. Upload `.docx` (cap 10 MB, MIME sniffed).
  2. Stash temp at `storage/uploads/docs-conversion/<uuid>/source.docx`.
  3. Run the conversion (default: Pandoc — see alternatives section).
  4. Post-process the MD: strip Word junk classes, collapse blank lines,
     rewrite image paths to repo-relative media (e.g.
     `docs/<folder>/media/<file>`).
  5. **Preview step**: show rendered MD and list of extracted images;
     user picks target folder / filename / title.
  6. On confirm: commit the `.md` plus each image via `githubWriteFile`
     (one commit per file; a single-commit-for-all via Git Data API
     trees is a v2 polish).
- Health check: settings page gains a **Pandoc health check** (shells
  out to `pandoc --version`). Uploads are gated on the check passing.
- Failure modes surfaced in UI: missing binary, malformed docx, too-big
  upload, image-count ceiling, commit conflict on any file.

**Ship criterion:** user drops a `.docx` with embedded screenshots,
picks a target folder, confirms preview → new `.md` + images land in
the repo and in the docs list.

## Cross-cutting infrastructure

- **Config**: `DOCUMENTATION_DEFAULT_BRANCH`, `DOCUMENTATION_WRITE_ENABLED`,
  `PANDOC_BINARY_PATH` in `includes/config.php`.
- **Security**: reuse `normalizeDocPath()` for traversal prevention; require
  `.md` extension on page writes; image MIME whitelist on uploads
  (png / jpg / gif / webp / svg).
- **Audit**: `documentation.write` events with path, SHA, action.
- **Rate limit**: simple per-IDIR token bucket in the service (e.g.
  30 writes/hour) to stop accidental loops.

## Risks

- **One global bot PAT** — any admin can write to any path under `docs/`.
  Acceptable initially; flag in settings UI.
- **Scheduled sync racing user writes** — mitigated by inline row updates
  after each write; only a real upstream edit during a user edit triggers
  409, which we handle.
- **Direct-to-main isn't reversible from the app.** Keep the "Open on
  GitHub" link on every doc so mistakes can be reverted in the GitHub UI.
- **Docx quality varies** — heavily formatted Word files (tracked changes,
  comments, SmartArt) will produce junk. The preview step is essential so
  users don't commit garbage.

---

## Word → Markdown conversion alternatives

Ranked for the Windows/IIS gov environment.

### 1. Pandoc *(recommended default)*

One-time Windows install (official MSI, Chocolatey, or portable zip).
Best all-around quality, handles embedded images, tables, footnotes,
styles. Runs via `proc_open` with an argv array. ~150 MB installed.

**Gotchas:**
- IIS app pool identity has to be able to execute `pandoc.exe` — install
  per-machine (not per-user) or point `PANDOC_BINARY_PATH` at a portable
  copy.
- PATH caching: a pool restart may be needed after PATH changes.
- AV/AppLocker may flag new binaries — pre-clear with whoever manages
  the box.

### 2. markitdown *(Microsoft, strong alternative)*

`pip install markitdown`. Microsoft's own open-source tool, designed
specifically for converting .docx/.pptx/.pdf/.xlsx into LLM-friendly
markdown. Actively maintained, uses Pandoc-style output, handles
embedded media. Requires Python on the box. A legitimate first-party
alternative that may produce cleaner output on Microsoft-authored docs
specifically.

### 3. mammoth (Node) + turndown

`mammoth` converts .docx → clean semantic HTML (ignores Word-soup
classes), then `turndown` converts HTML → Markdown. Node is already on
the box for Playwright/axe, so the install is essentially free.
Two-step pipeline, slightly less forgiving than Pandoc on complex docs,
but very clean output on straightforward content.

### 4. PHPWord + custom converter

Pure PHP, zero binary install. Reads docx natively. PHPWord gives a
DOM, not Markdown — we'd write the converter ourselves. Acceptable for
very simple docs (headings, paragraphs, basic lists); poor on tables,
embedded images, footnotes, tracked changes. Only worth it if binary
installs are administratively blocked.

### 5. Microsoft Graph API — `GET /drive/items/{id}/content?format=markdown`

If source docs typically live in OneDrive/SharePoint (likely in gov),
Graph returns Markdown directly from Microsoft's own rendering engine —
best fidelity possible, zero local binaries. Requires an app
registration in the gov tenant and users authenticating their own
SharePoint session. Worth exploring as a Phase 4 variant **if** users
will be pulling files straight from SharePoint. Doesn't help for
arbitrary desktop uploads.

### 6. LibreOffice headless

Technically possible (`soffice --headless --convert-to markdown`) but a
500+ MB install for output often worse than Pandoc. Skip.

### 7. Cloud APIs (ConvertAPI, Cloudmersive, etc.)

Good technically; almost certainly blocked by gov data-residency rules.
Internal doc contents must not leave the network. Ruled out.

### 8. Client-side mammoth.js

Would run in the browser, no server dependency. Requires JS, which
CLAUDE.md forbids. Ruled out.

### Recommendation

Default to **Pandoc**. If its Windows install is administratively
painful, **markitdown** is the no-questions-asked fallback —
Microsoft-made, purpose-built for this job, `pip install`. The
**Graph API** route is worth exploring as a future variant if most
source documents live in SharePoint anyway.

## Next step

If this plan is acceptable, start with Phase 1 (primitives). Everything
else rides on top of it and it's the lowest-risk unit to get right
first. Each phase is independently shippable and useful.
