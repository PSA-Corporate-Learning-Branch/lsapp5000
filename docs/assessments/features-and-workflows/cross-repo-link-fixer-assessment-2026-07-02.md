# Cross-Repo (and Cross-Filesystem) Link Fixer — Engineering Assessment

**Date**: 2 July 2026
**Author**: Corporate Learning Branch
**Status**: Assessment / Proposal
**Related**: [learning-inventory-content-indexing-plan.md](learning-inventory-content-indexing-plan.md) — the filesystem read/index half, which this assessment adopts and extends.

## Executive Summary

Build one tool where you paste a single link, find every occurrence across **all** of the branch's content, and replace them all in one resumable, resource-respecting sweep — even if that sweep takes hours, moving repo-to-repo and file-to-file in a rate-limit- and server-friendly way.

The content lives in **two planes**, and the tool has to span both because the migration between them is ongoing and will be for years:

- **Plane A — Git-backed:** every repository in the `PSA-Corporate-Learning-Branch` GitHub org, deployed to the public/private course hosts.
- **Plane B — Loose filesystem:** the ~48 GB `/Learning` share that has not yet migrated to Git.

**Verdict: highly feasible.** The GitHub plane is roughly **70% assembly of machinery this codebase already ships**. The filesystem plane's *read/index* half is already fully designed in the existing March-2026 content-indexing plan. What is genuinely new — and where the real work and risk sit — is (1) a single search surface unifying both indexes and (2) the *write* side for the filesystem plane, which has no Git history to fall back on.

| Metric | Value |
|--------|-------|
| Reuse (Git plane) | ~70% of the machinery already exists |
| Filesystem read half | Already spec'd (existing plan, not yet built) |
| New DB tables | 6 (Git plane) + 5 (filesystem plane) |
| Git-plane MVP | ~1 week |
| Everything, hardened (both planes) | ~6–8 weeks, delivered incrementally |
| Highest-value early ship | Unified read-only search across repos **and** disk (zero write risk) |

This assessment is grounded in a five-subsystem read of the codebase (`github_client`, `documentation_service`, `content_scan_service`, `course_repo_conversion_jobs`, repo/config discovery) plus the existing filesystem content-indexing plan.

---

## The Bottom Line

The feature is three problems stacked: **read** every repo/file's contents, **store** them in a searchable index, and **write** coordinated edits back. On the GitHub side, every one of those already has a proven, production-tested pattern in this repository — they have simply never been pointed at the whole org at once:

- The GitHub client already carries the exact git-object primitives to land many file edits as one clean commit per repo (`blob → tree → commit → ref`).
- The content-inventory scanner is already a resumable, budgeted, crash-safe crawler that stops mid-run and resumes exactly where it left off.
- The course-repo conversion queue is already an async, self-healing, one-job-per-repo executor with atomic claiming and email reporting.
- `github_docs` is already a GitHub-repo-into-SQLite-plus-FTS5 index — just hardcoded to a single repo today.

What is genuinely new on the Git plane is small and additive: teach the HTTP layer to read response headers (which unlocks pagination *and* rate-limit awareness), enumerate the org's repos, generalise the index to be multi-repo with per-link granularity, and wrap the git-object primitives in one "commit these changed files" helper. Nothing here fights the architecture; it extends it.

The sections *What You Already Have* through *The Link Fixer, Specifically* describe the **GitHub plane**. Everything migrates *toward* it, but most content is not there yet — the filesystem plane is picked up in *Two Content Planes* and *Fixing Files That Git Can't Protect You On*.

---

## What You Already Have — The Reuse Map

Every row below is code already running in production. The link fixer is largely a matter of aiming these at the whole org instead of one repo at a time.

| Capability | Status | Lives in | Reuse |
|------------|--------|----------|-------|
| **Atomic multi-file commit** — `blob → tree → commit → updateRef`, land all fixes in a repo as one commit | Have it | `github_client.php:1047–1189` | The correct write path. Needs a `base_tree` param added (one line) so unchanged files survive. |
| **Whole-repo read in one call** — streams a repo zipball to disk | Have it | `githubDownloadRepoZipToFile` (`:281`) | The cheapest way to index a repo. Extract, grep for links, discard. |
| **Resumable, budgeted crawler** — worklist cursor, per-run time budget, daily gate, stale-run self-abandon | Have it | `content_scan_service.php` | The "day-long, gentle, crash-safe" engine, verbatim. Directory cursor → repo cursor. |
| **Async per-repo job queue** — atomic claim, stuck-job self-heal, terminal states, email on done/fail | Have it | `course_repo_conversion_jobs` | The bulk-edit executor. One job per repo; add `batch_id`, `commit_sha`, `matched_count`. |
| **Repo → SQLite + FTS5 index** — blob-SHA change detection, full-text search, real-time triggers | Have it | `github_docs` / `github_docs_fts` | The index blueprint. Add a repo identity column; make the key composite. |
| **Read-modify-write with conflict guard** — fresh content+SHA, optimistic-lock write, re-fetch-on-conflict | Have it | `githubGetFileFresh` / `saveDocumentationPage` | Exactly the clobber-avoidance a fixer touching live files needs. |
| **Auth, org config & scheduler** — encrypted PAT (already write-scoped), org name, 4-step task registration | Have it | `getGitHubConfig` / `scheduler.php` | No new plumbing. The token already commits & creates repos today. |
| **List every repo in the org** — paginated `GET /orgs/{org}/repos` | **Build** | — nothing calls it today | Client only ever GETs org info and POSTs new repos; never lists them. |
| **Response-header capture** — rate-limit headers, `Link: next`, ETags, all discarded today | **Build** | `githubApiRequestRaw:93` | The keystone. curl runs without `CURLOPT_HEADER`, so no headers reach callers. |
| **Rate-limit governor** — backoff, `Retry-After`, secondary-limit handling, quota-gated stopping | **Build** | — 429 falls into a generic bucket | Depends on header capture. The one genuinely new subsystem on the Git side. |
| **Per-link index & the fixer UI** — link occurrences with offsets; paste-search-preview-replace surface | **Build** | — net new | The product itself. Rides on everything above. |

---

## What You'd Build — The Additive Work, in Dependency Order

Seven pieces on the Git plane. One is a keystone that everything else leans on; the rest are conventional service-plus-schema-plus-UI work that mirrors patterns already in the tree.

### Keystone (do this first) — Expose response headers in the HTTP layer

`githubApiRequestRaw()` reads only the status code — curl runs without `CURLOPT_HEADER`, so `X-RateLimit-Remaining`, `Retry-After`, `Link: rel="next"` and `ETag` are all thrown away. A single, careful change to capture headers unblocks pagination, rate-limit governance, *and* cheap conditional re-indexing (304s) at once. Everything else in this list depends on it.

### The rest

| Piece | What it is | Leans on |
|-------|-----------|----------|
| **Rate-limit & backoff governor** | Read the quota headers, stop the crawl loop cleanly when remaining dips below a threshold, honour `Retry-After`, classify a rate-limit 403 apart from a permissions 403, and space out mutating requests to respect GitHub's secondary limits. | header capture |
| **Org repo lister + inventory table** | Paginate `GET /orgs/{org}/repos?type=all&per_page=100` into a `github_repos` inventory (default branch, visibility, size, head SHA, archived, indexed-at). The crawl worklist source, and the "repos without a course" answer. | header capture (pagination) |
| **Multi-repo content index + FTS** | Generalise the `github_docs` shape into `repo_files` (composite `repo + path` key, arbitrary text types, blob-SHA change detection) plus a `repo_links` table with *per-occurrence* granularity — offset, raw target, normalised target, link kind. | `github_docs` + FTS triggers |
| **The indexing worker** | Clone the scanner's once-per-invocation dispatcher: cursor becomes "next un-indexed repo," budget gains a rate-limit axis, each repo is read via one zipball, extracted, parsed for links, upserted. Resumable across days by design. | `content_scan_service` shape |
| **"Commit these changed files" wrapper + PR path** | Add `base_tree` to `githubCreateTree` and wrap the git-object flow into one call that lands N edited files as a single commit on a chosen branch. Optionally open a PR per repo instead of committing to the default branch. | git-data primitives |
| **The link-fixer batch, queue & screen** | A super-only screen: paste a link → see every occurrence across the org → choose a replacement → dry-run diff → launch. Backed by a `link_fix_batches` / `link_fix_jobs` queue modelled on the conversion queue, one job per repo, with a batch-complete report. | conversion-queue executor |

---

## Two Content Planes — and Half of It Is Already Planned

The repos aren't the whole story. Most content still lives on the 48 GB `/Learning` share and won't finish migrating for years. There is already a proposal that designs the filesystem read side — adopt it, don't reinvent it.

> **Found it:** [`learning-inventory-content-indexing-plan.md`](learning-inventory-content-indexing-plan.md) (March 2026, status: **Proposal, not yet built**) extends the content inventory from paths-and-metadata to full *content* indexing: `file_contents` + FTS5, a `file_links` table, broken-link detection, and search / link-analysis UIs. It is, in effect, the **filesystem twin of the read half of this GitHub assessment** — same idea, different substrate.

Think of it as two planes that share one index and one search box, but split on how a fix is written:

| | **Plane A — Git-backed** | **Plane B — Loose filesystem** |
|---|--------------------------|-------------------------------|
| **Content** | Org repos, deployed to `COURSES_PUBLISH_DIR/{private,public}/<slug>/` via host junctions | The rest of `/Learning` — intranet and public/NonSSO shares — not yet in Git |
| **Source of truth** | The repo | The file on disk |
| **A fix is** | Edit source → atomic commit → republish. Never touch the deployed folder — it's a build artifact, overwritten on the next publish. | An in-place edit, with a manufactured safety net because there's no Git history to revert to. |

### The migration is itself the main source of broken links

The two planes aren't independent. When a course moves from `/Learning/old/path` to a GitHub-served URL, every reference to the old location breaks *wherever it lives* — in other repos, and in the mountain of filesystem content that hasn't moved. That is precisely why the fixer must span both planes over one normalised link index: you paste the old URL once, and it surfaces every occurrence, on disk and in Git alike. A single-plane tool would miss half the breakage for years.

### What neither document covers

- **A single search surface** unifying both indexes.
- **The write side for Plane B.** The existing plan *detects* broken filesystem links; it never proposes fixing them. Editing files in place on a production share with no version control is the genuinely new, riskier work (detailed below).

---

## How It Fits Together — The Pipeline, End to End

The index runs continuously and gently in the background; a fix is a short, bounded burst on top of it. Stages marked *reuse* lean on existing machinery; *new* stages are the build.

| # | Stage | Reuse / New | What happens | Built on |
|---|-------|-------------|--------------|----------|
| 01 | Enumerate | New | Paginate the org's repos into a local inventory. Runs daily; cheap. | `github_repos` · new lister |
| 02 | Crawl & index | Reuse | One zipball per repo → extract → parse links → upsert files + links + FTS. | scanner pattern · zipball |
| 03 | Search | New | Paste a link; the index returns every occurrence, per repo and file. | `repo_links` · FTS5 |
| 04 | Plan & dry-run | New | Pick replacement + scope; preview a per-occurrence diff before any write. | `link_fix_batches` |
| 05 | Execute | Reuse | One job per repo: re-read fresh, rewrite, land one commit or open a PR. | job queue · git-data |
| 06 | Verify & report | Reuse | Record commit SHAs, re-index touched repos, email a batch summary. | email events · re-index |

The filesystem plane mirrors this same shape (enumerate → index → search → plan → execute → verify), sharing stages 03–04 through the unified search surface and diverging at stage 05 into the in-place executor described later.

---

## Proposed Data Model — Six New Tables (Git Plane)

Each mirrors a table already in the schema. Two run the crawl (inventory + cursor), two are the index (files + links), two are the executor (batches + jobs). **Remember the audit-trigger rule** if any of these become audited entities: new/renamed/removed columns on audited tables require updating the `json_object()` trigger lists in `database/schema.sql`, `tests/setup.sql`, and a migration.

| Table | Holds | Key columns | Modeled on |
|-------|-------|-------------|------------|
| `github_repos` | Org repo inventory — the universe to crawl | `full_name`, `default_branch`, `visibility`, `head_sha`, `size_kb`, `archived`, `indexed_at` | new (feeds worklist) |
| `repo_index_runs` | Crawl run header + heartbeat lifecycle | `status`, `phase`, `last_progress_at`, tallies | `scan_runs` |
| `repo_index_worklist` | Crash-safe cursor — one row per repo per run | `run_id`, `repo`, `done`, `cursor`, `error` | `scan_dirs` |
| `repo_files` | Indexed text file contents (+ FTS shadow) | `repo_id`, `path`, `blob_sha`, `is_text`, `content` | `github_docs` |
| `repo_links` | Every link occurrence — the searchable index | `repo_id`, `path`, `offset`, `raw_target`, `normalized_target`, `link_kind` | new (per-occurrence) |
| `link_fix_batches` | One paste-and-replace operation | `find`, `match_mode`, `replacement`, `scope`, `dry_run`, `status` | new parent |
| `link_fix_jobs` | Per-repo unit of a batch — the executor rows | `batch_id`, `repo_id`, `status`, `matched_count`, `files_changed`, `commit_sha`, `pr_url`, `attempts` | `course_repo_conversion_jobs` |

The **filesystem plane** adds the five tables from the existing plan — `file_contents`, `file_contents_fts`, `file_links`, `content_change_log`, `index_runs` — in `content_inventory.db`. See that plan for their full definitions.

---

## The Rate-Limit Reality — "A Day or So" Is More Conservative Than You Need

The instinct to move gently is the right architecture — and the resumable engine means you *can* run at any pace. But the actual numbers say a full index is minutes, not days.

| | Figure | Note |
|---|--------|------|
| Core REST budget | 5,000 req/hr | Authenticated PAT. Reads are cheap against this. |
| Full index cost | ≈ 1 call/repo | One zipball reads an entire repo. 300 repos ≈ 300 calls — done in minutes, nowhere near the ceiling. |
| The real ceiling on writes | Secondary limits | Content-creating requests are throttled harder than the 5k/hr core. This — not core quota — governs the fix pace. |

**What actually constrains you:**

- **Reading is trivially within budget.** Enumerate is a handful of paginated calls; indexing is one zipball per repo. Even a few hundred repos is a sub-hour, low-hundreds-of-calls job — realistically minutes.
- **Writing is where you slow down on purpose.** A fix is one atomic commit per affected repo (a few object-creation calls each). GitHub's *secondary* rate limits throttle rapid content creation and want a beat between mutations to the same repo — so the executor should space commits out and let the queue drain gently. That's the "moving repo-to-repo in a resource-respecting manner" the brief describes, and the conversion-queue self-heal already makes an interrupted run safe to resume. A day-long window is a comfortable ceiling, not a requirement.

---

## The Link Fixer, Specifically — Matching Is Easy to Underestimate; Safety Is Easy to Skip

The demo — paste a URL, replace it everywhere — hides two areas that deserve deliberate design: how you decide two links are "the same," and how you avoid a bad replacement fanning out across the whole org.

### Matching & where links hide

- **Many forms, many files.** Markdown `[text](url)`, HTML `href`/`src`/`srcset`, CSS `url()`, bare URLs, and relative paths — across `.md`, `.html`, `.php`, `.css`, and config. String literals in `.js` are the trickiest and worth gating.
- **Match modes, not just equality.** Offer exact-URL, host+path (ignore query/fragment), path-prefix (rewrite a whole moved directory), and regex behind a power-user flag.
- **Normalise before comparing.** http vs https, trailing slash, case, `www.`, and absolute-vs-relative resolution — store a normalised target alongside the raw one so search is reliable.
- **Skip the noise.** Exclude binaries, minified and vendored files, and cap file size (reuse the convert limits — 100 MB/file, 250 MB total).

### Safety & reversibility

- **Dry-run is mandatory.** Every batch previews a per-occurrence diff and an affected-repo count before a single commit. Nothing writes without an explicit confirm.
- **Re-verify at execute time.** The index can go stale; the executor re-reads each file fresh (content + SHA) and no-ops if the link's already gone or already correct. Idempotent by construction.
- **Reversible.** Record every commit SHA on the job row so a batch can be reverted repo-by-repo.
- **Commit vs PR, and CI.** Decide direct-commit-to-default vs feature-branch-plus-PR (safer, reviewable, and required where `main` is protected). Decide whether fix commits carry `[skip ci]` — as the docs writer does today — or intentionally trigger each repo's workflows.

---

## Fixing Files That Git Can't Protect You On (Plane B — The Hard Part)

On the Git plane, safety is free: every fix is an atomic commit with history, revert, and optional PR review. The raw filesystem gives none of that — so the executor has to manufacture the safety net Git would otherwise provide.

### The safety net to build

- **Back up before every edit.** Copy the original into a versioned area mirroring the existing soft-delete `_trash/YYYY-MM-DD/` pattern (e.g. `_link-fix-backups/<batch>/`) — the manual analog of a revertable commit. The trash pipeline already proves the app identity can `mkdir`/`copy`/`rename`/`unlink` under the content root.
- **Replace bytes; don't reparse.** Use the exact offsets the index recorded to swap the target substring in the raw file. Do *not* round-trip through `DOMDocument` — it would reformat the whole file. A surgical byte replacement changes only what must change.
- **Preserve fidelity.** Old Windows-authored HTML is ISO-8859-1 / Windows-1252 / UTF-8-with-BOM, CRLF endings. Detect and preserve encoding, BOM, and line endings; write byte-identical except the target.
- **Write atomically.** Write a temp file and `rename()` over the original; skip-and-retry if the file is locked or open.

### Where & how it has to run

- **Public content is a separate app pool.** The intranet web identity can't read the public/NonSSO files from a web request — so Plane B work runs as a **scheduler worker on the box**, not a button-press. Same server, so paths are reachable; it just can't be synchronous.
- **No cross-file transaction.** Unlike one-commit-per-repo, filesystem edits are per file. That's fine: each is independently backed up and reversible, so a partial batch is always in a safe state.
- **Re-verify at write time.** A nightly index goes stale. The executor re-reads each file fresh, confirms the target still sits at the recorded offset, and no-ops otherwise — never trusting the index blindly for a write.
- **Route by plane.** A hit under `COURSES_PUBLISH_DIR/*` is Git-backed — fix it at the repo and republish, never on disk. Everything else is edited in place.

---

## Phased Plan & Effort

Rough, single-developer estimates. **A-phases are the GitHub plane; B-phases extend to the filesystem** (B1 largely adopts the existing March-2026 plan). The phases are independently useful — an org-wide code/link search is valuable on its own, before any write capability exists.

| Phase | Delivers | Leans on | Effort |
|-------|----------|----------|--------|
| **A0 · Foundation** | Header capture + rate-limit governor + org enumeration. The keystone and its immediate dependants; nothing user-facing yet. | `github_client` | 1–2 d |
| **A1 · Git index** | Crawl worker + `repo_files` / `repo_links` + FTS. The org content index, populated gently in the background. | scanner · `github_docs` | 3–4 d |
| **A2 · Search** | Paste-a-link → occurrences across the org. Read-only, shippable, useful immediately. | FTS · `repo_links` | 1–2 d |
| **A3 · Git fix** | Batch + job queue + dry-run + atomic commit / PR + UI. The actual replacement capability, super-only and audited. | conversion queue · git-data | 4–6 d |
| **A4 · Harden** | Re-index triggers, rollback, reporting, tests, docs. Production polish and safety nets. | email events · TDD | 2–3 d |
| **B1 · FS index** | Content indexing + FTS + `file_links` (the existing plan). Read text files, extract links, detect broken ones. | `content_scan_service` · existing spec | 5–8 d |
| **B2 · Unify search** | One search surface over both indexes. Paste a link, hit `repo_links` and `file_links` together; normalise targets. | ATTACH / service-layer merge | 2–3 d |
| **B3 · FS fix** | In-place executor: backup + byte-replace + worker + queue. The net-new, riskier half — no Git safety net, encoding-safe, plane-routed. | `_trash` pattern · job queue | 5–7 d |

**Summary:**

- **Git-plane MVP ≈ 1 week** — A0–A3 lite: index + search + direct-commit fix, super-only, no PR/rollback.
- **Everything, hardened ≈ 6–8 weeks** — both planes, unified search, write-safe filesystem executor.
- **Highest-value early ship = A2 + B2** — unified read-only search across repos *and* disk. Huge migration value, zero write risk.

---

## Decisions to Lock Before Building

None are blockers; each has a sensible default. Worth agreeing up front because they ripple into the schema and the write path.

| Decision | Recommendation |
|----------|----------------|
| **Direct commit, or feature-branch + PR?** | **PR by default, configurable.** Reviewable, safer, and mandatory where `main` is branch-protected. Fall back to direct commit where PRs aren't warranted. |
| **Keep the single PAT, or move to a GitHub App?** | **PAT for now.** It already carries write scope and creates repos. Revisit an App only if the org grows large or you need higher secondary-limit headroom and per-repo isolation. |
| **How clever should matching be?** | **Exact + host/path for the MVP**, regex behind a flag. Relative-link resolution is powerful but a fertile source of false positives — add it deliberately. |
| **Do fix commits trigger CI?** | **`[skip ci]` by default**, matching the docs writer, so a 300-repo sweep doesn't ignite 300 Actions runs. Make it opt-in per batch. |
| **"Every repo" — truly all, or an allowlist?** | **All org repos**, with `archived` and an explicit exclude flag on the inventory. Course-linkage is far from 1:1 (4 of 872 courses today), so don't scope by it. |
| **Who can run a fix?** | **Super-only and fully audited.** This writes to production course repos org-wide — it belongs with settings and destructive operations at role level 2. |
| **Where does the unified index live?** | **Two indexes, federated — don't force a merge.** Keep filesystem links in `content_inventory.db` (per the existing plan's FKs to `files`) and repo links in the main DB; the fixer queries both via `ATTACH` or a service-layer merge over normalised targets. |
| **How are filesystem edits made reversible?** | **Backup-before-edit into a versioned `_link-fix-backups/` area** (the `_trash` pattern), byte-level replacement at recorded offsets, and atomic temp-then-`rename()`. This is the stand-in for the Git history Plane B lacks. |

---

## Open Question to Resolve First

**Does the LSApp service identity have *write* (not just move-to-trash) permission on the intranet and public `/Learning` roots?** The soft-delete trash pipeline proves it can `rename`/`copy`/`unlink`, which strongly implies yes — but in-place content edits on production files is worth confirming explicitly before Plane B moves past design.

---

*Grounded in a five-subsystem code read (`github_client`, `documentation_service`, `content_scan_service`, `course_repo_conversion_jobs`, repo/config discovery) plus the existing [`learning-inventory-content-indexing-plan.md`](learning-inventory-content-indexing-plan.md). Org: `PSA-Corporate-Learning-Branch`.*
