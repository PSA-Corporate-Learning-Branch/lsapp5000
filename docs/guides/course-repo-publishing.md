# Course Repo Publishing (GitHub course sites)

LSApp can publish a course's GitHub repository as a browsable **course site**,
served either from the **IDIR-protected (private)** host or the **public** host.
This is the mechanism behind the "Course site" panel on a course's detail page.

- **Audience:** Admins (`role_level >= 1`) operate it; Super/DevOps set up the
  production hosting once.
- **Service:** `includes/course_publish_service.php`
- **Related:** [Data Sync](data-sync.md) (separate — that's the ELM/feed sync),
  [Production Deployment §8](../development/production-deployment.md),
  [Windows environment config](../development/windows-environment-config.md).

## What it does

Given a course whose **Repository URL** points at a GitHub repo, publishing
deploys the repo's current contents to a data folder **below web root**, which a
web host then serves through a directory junction. The course detail page shows a
"View course site" link, the last-synced timestamp, and the published ref.

A course is published to **exactly one side at a time** — private *or* public.
Switching sides moves the content and removes the old copy.

## How it works (technical)

1. **Download, not clone.** The service pulls the repo as a zip via the GitHub
   archive (zipball) API using `githubDownloadRepoZipToFile()` in
   `includes/github_client.php`, reusing the encrypted GitHub token configured at
   **Settings → GitHub API**. There is **no shell `git`**. The archive is
   streamed straight to a temp file (`CURLOPT_FILE`) rather than buffered in
   memory — a converted legacy-content repo can be hundreds of MB and would
   otherwise blow the web request's `memory_limit`.
2. **Extract in PHP.** `extractRepoZip()` unzips with `ZipArchive`, stripping
   GitHub's `{owner}-{repo}-{sha}/` wrapper directory, chunk-streaming each entry
   to disk (`stream_copy_to_stream`) so a single large file never has to fit in
   memory. Entries that would escape the destination (path traversal, `..`,
   absolute paths) are skipped.
3. **Atomic-ish swap.** Content is extracted to a hidden `.stage-…` folder, then
   `rename()`d into place; any existing copy is moved aside to `.old-…` and
   removed only after the new copy lands, so a failed publish leaves the old site
   intact.
4. **One-or-the-other.** After a successful publish, the opposite side's folder
   for that slug is removed (`removeCoursePublishDir()`), guarded so it can never
   delete anything outside the publish base directory.
5. **State recorded.** `courses.repo_publish_target`, `repo_published_at`, and
   `repo_published_ref` (short SHA, derived from the wrapper dir) are updated.

### Folder layout

`COURSES_PUBLISH_DIR` defaults to `<STORAGE_DIR>\courses\` (no override needed):

```
<STORAGE_DIR>\courses\
  ├─ private\<repo-slug>\    served by the IDIR-protected host
  └─ public\<repo-slug>\     served by the public host
```

The **slug** is the GitHub repo name and must match `^[A-Za-z0-9._-]+$`; URLs
that don't parse to a clean owner/repo are rejected. Publishing also requires the
repo **owner** to be the trusted org — `courseRepoOwnerAllowed()` rejects any repo
whose owner isn't the configured `github_org`.

## Admin workflow

1. **Set the Repository URL** on the course (`course_edit.php`) — a GitHub repo
   URL. The "Publish course site" dropdown is disabled until a repo URL exists.
2. **Choose a target** in the **Publish course site** dropdown:
   *Not published* / *IDIR-protected (private)* / *Public*. Saving the course
   stores the choice (`repo_publish_target`); the **first** deploy still needs a
   **Sync** (step 3). Once content is deployed, changing the dropdown keeps the
   folders tidy on its own (`reconcileCoursePublishTransition()` in
   `course_publish_service.php`):
   - switching **private ↔ public** *moves* the deployed folder to the other
     side (a same-volume rename, no re-download) and keeps the synced state;
   - switching to **Not published** removes the deployed folder from **both**
     sides and clears the publish state — same as the **Unpublish** button;
   - changing or clearing the **Repository URL** removes the old repo's
     deployed folder from both sides; the new repo needs a fresh **Sync**.
3. **Sync** from the course detail page (`course.php`): the **Course site** panel
   shows a **Sync repo** button. Clicking it downloads and deploys the repo to the
   chosen side, then shows the last-synced time, ref, and a **View course site**
   link.
4. **Re-sync** any time to pull the latest repo contents (the button repeats
   step 3).
5. **Unpublish** removes the deployed content from **both** sides and clears the
   publish state (confirmation prompted).

All four actions require admin; the publish/unpublish POST handlers in
`course.php` (`action=sync_repo` / `unpublish_repo`) re-check `isAdmin()`.

## Converting a legacy content folder to a repo

A course that has a **legacy content folder** on disk but **no Repository URL**
can be seeded into a brand-new GitHub repo straight from the course page — no
manual `git` work. The **Content Folder** panel on `course.php` shows a
**Convert to GitHub repo** disclosure (admins only) with a name + description
form; submitting it (`action=convert_to_repo`) **queues a background job** and
returns immediately. A real course folder is hundreds–thousands of files, which
takes minutes to package — far too long to hold a web request open — so the work
runs in the unified task scheduler, not inline.

### Lifecycle

1. **Enqueue (instant).** `enqueueCourseRepoConversion()` validates locally
   (name, folder exists on disk, size/count caps, no existing repo, no job
   already running) and inserts a `pending` row into `course_repo_conversion_jobs`.
   The panel then shows a "Converting…" status; reload to check.
2. **Worker (minutes).** The `course_repo_conversion` scheduled task
   (`tools/process_course_repo_conversions.php`, every minute) claims the job,
   runs `convertLegacyFolderToRepo()` with no time limit, and marks it
   `done`/`error`. The scheduler's per-task `flock` means one conversion runs at
   a time; others queue behind it. A job left `running` longer than
   `stale_minutes` (default 30) by a crashed worker is auto-reclaimed to `error`
   on the next run, and any unexpected exception marks the job `error` rather
   than leaving it wedged.
3. **Notify.** When the job finishes, the requestor is emailed via the templated
   queue — `course.repo.converted` on success, `course.repo.conversion_failed`
   on failure (`notifyCourseRepoConversion()`). On success the course's
   `repository_url` is set and the Repository / Course-site panel appears.

- **Service:** `includes/course_repo_convert_service.php`
  (`enqueueCourseRepoConversion()`, `processCourseRepoConversions()`,
  `convertLegacyFolderToRepo()`)
- **Queue table:** `course_repo_conversion_jobs` — migrate existing DBs with
  `php tools/migrate_course_repo_conversions.php`
- **Folder source:** the file bytes are read directly from disk at
  `CONTENT_INVENTORY_SOURCES[<source>].scan_root` + the course's
  `legacy_content_folder`. **This only works on a host where that scan root is
  configured** (i.e. production) — in dev, `scan_root` is empty and the action
  reports the folder can't be found.

### How it works (technical)

1. **Walk the folder** on disk, skipping `.git/`, `.DS_Store`, `Thumbs.db`,
   `desktop.ini`. A `realpath()` prefix check keeps resolution inside the scan
   root (a `..` in the folder name is rejected outright).
2. **Guard rails** (rejected with a message asking you to create the repo
   manually): per-file > `COURSES_CONVERT_MAX_FILE_BYTES` (100 MB — GitHub's hard
   file limit), total > `COURSES_CONVERT_MAX_TOTAL_BYTES` (250 MB), or more than
   `COURSES_CONVERT_MAX_FILES` files (2000). Override any in `config.local.php`.
3. **Create the empty repo, then `git push`.** `githubCreateOrgRepo()` makes an
   empty private repo via the API (using the same encrypted token as publishing),
   then `courseConvertGitPush()` packages the folder as a single commit and pushes
   it: a throwaway git dir whose **work-tree is the legacy folder** (nothing is
   written into the source), `git add -A` (junk excluded via the git-dir's
   `info/exclude`), one commit, and `git push` over HTTPS with a token-bearing
   `x-access-token:…@` remote (redacted from any error surfaced to the user).
   > **Why `git push`, not the GitHub contents/Git-Data API?** Real folders are
   > 1,000+ files and hundreds of MB. Per-file API uploads took ~25 min, weren't
   > atomic (the repo looked empty until the very end), and base64-encoding large
   > binaries in PHP blew the memory limit and crashed the worker. `git` packs and
   > streams natively — one connection, seconds, no PHP memory pressure.
   - **git binary:** resolved from `COURSES_CONVERT_GIT_BINARY` (default `git`).
     If git isn't on the service account's PATH, set an absolute path in
     `config.local.php`, e.g. `C:/Program Files/Git/cmd/git.exe`.
4. **Link the course** — `courses.repository_url` is set to the new repo's URL
   (captured by the courses audit trigger). The repo name must match
   `^[A-Za-z0-9._-]+$` and not already exist in the org.

> **Capped by design.** Folders over the size/count caps are rejected with a
> message asking you to create the repo manually, rather than risking a runaway
> push. If a push fails *after* the empty repo is created, the course is **not**
> linked and the new (empty/partial) repo's URL is surfaced so you can retry or
> delete it.

### Token permission

Beyond the **Contents: Read and write** the publish flow already needs, repo
creation requires the fine-grained token's **Administration: Read and write**
(Repository permission) — there is no `repo` scope on fine-grained tokens, and
`Administration` is the one that grants repository creation. Keep **Repository
access = All repositories** so a freshly created repo is in scope. The org must
also allow members (and the token) to create repositories.

## Configuration

| Key | Purpose | Notes |
|-----|---------|-------|
| `STORAGE_DIR` | Drives `COURSES_PUBLISH_DIR` (`<STORAGE_DIR>\courses\`) | Required; already set app-wide |
| `COURSES_PRIVATE_URL` | Base URL of the IDIR host's `/courses` | Optional — falls back to `APP_BASE_PATH . '/courses'` (same host) when empty |
| `COURSES_PUBLIC_URL` | Base URL of the public host's `/courses` | **Required for public publishing** — no fallback; empty ⇒ public course-site links aren't rendered |

These resolve from environment variables or `config.local.php`; env vars are
preferred on Windows — see
[Windows environment config](../development/windows-environment-config.md).
Neither URL takes a trailing slash.

The private side works with `COURSES_PRIVATE_URL` unset **only if** the app is
served at the site root (`APP_BASE_PATH = ''`), so the fallback `/courses/...`
resolves through the junction. If the app is served under a path (e.g. `/lsapp`),
set `COURSES_PRIVATE_URL` explicitly.

## Production setup (once)

See [Production Deployment §8](../development/production-deployment.md) for the
full sequence. In brief:

1. **Migration** — `php tools/migrate_course_repo_publish.php` adds the three
   `courses` columns and recreates the courses audit triggers.
2. **Create the publish targets:**
   ```powershell
   New-Item -ItemType Directory -Force -Path `
     "E:\WebSites\keplerlms-data\storage\courses\private", `
     "E:\WebSites\keplerlms-data\storage\courses\public"
   ```
3. **Junction each host's `wwwroot\courses`** at the matching subdir (same-volume
   junction, no symlink privilege needed):
   ```powershell
   # Intranet / IDIR host -> private
   New-Item -ItemType Junction `
     -Path   "E:\WebSites\Prod\BCPSA\Intranet\wwwroot\courses" `
     -Target "E:\WebSites\keplerlms-data\storage\courses\private"

   # Public / NonSSO host -> public
   New-Item -ItemType Junction `
     -Path   "E:\WebSites\NonSSOLearning\courses" `
     -Target "E:\WebSites\keplerlms-data\storage\courses\public"
   ```
   > ⚠️ Point each junction at the `private`/`public` **subdir**, never at the
   > storage root — linking `wwwroot\courses` to `<STORAGE_DIR>` would expose the
   > SQLite databases, logs, and encryption-key file over the web.
4. **Set `COURSES_PUBLIC_URL`** (and `COURSES_PRIVATE_URL` if the app isn't at the
   site root). The GitHub token must already be configured at Settings → GitHub
   API for downloads to work.

## Security notes

- Content is never cloned into a web-served folder directly — it lands in a data
  dir below web root and is exposed only through the `private`/`public` junctions.
- Zip extraction rejects path-traversal entries; deletion is confined to the
  publish base directory via `realpath()` prefix checks.
- The private host must enforce IDIR auth; the public junction must only ever
  point at the `public` subtree.

## Troubleshooting

| Symptom | Likely cause |
|---------|--------------|
| "Could not download the repository archive from GitHub." | GitHub token missing/invalid at Settings → GitHub API, or repo not reachable by the token |
| "Could not parse a GitHub repository from the URL." | Repository URL isn't a clean GitHub `owner/repo`; slug must match `^[A-Za-z0-9._-]+$` |
| Public course shows no "View course site" link | `COURSES_PUBLIC_URL` is unset (by design — set it) |
| Private link 404s | App is served under a path but `COURSES_PRIVATE_URL` unset, or the junction is missing/points at the wrong subdir |
| Link points at the right URL but 404s | `wwwroot\courses` junction missing, or pointing at the storage root instead of `…\courses\private` / `…\public` |
