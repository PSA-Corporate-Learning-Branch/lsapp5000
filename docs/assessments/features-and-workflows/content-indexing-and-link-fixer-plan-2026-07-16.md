# Content Indexing & Link Fixer — Current-State Reconciliation and Implementation Plan

**Date**: 16 July 2026
**Author**: Corporate Learning Branch
**Status**: Reconciliation + implementation plan (supersedes the sequencing in both docs below; their designs remain the reference material)
**Related**:
- [learning-inventory-content-indexing-plan.md](learning-inventory-content-indexing-plan.md) (March 2026) — the filesystem content-index proposal ("the March plan")
- [cross-repo-link-fixer-assessment-2026-07-02.md](cross-repo-link-fixer-assessment-2026-07-02.md) (July 2026) — the two-plane link-fixer assessment ("the July assessment")

## Executive Summary

Both documents were re-verified against the codebase and live inventory data on 16 July 2026. **Neither has been implemented** — no `file_contents`, `file_links`, `github_repos`, `repo_links`, or any other proposed table exists; `tools/content-index.php`, `content-inventory/search.php`, and `content-inventory/links.php` do not exist.

**The July assessment holds up completely.** Every "Have it" / "Build" verdict was re-verified true; the only drift is line numbers in `github_client.php` (+~160 lines from the commit-attribution work, PR #239) plus one attribution correction (the 100 MB/250 MB caps belong to the convert service, not the zipball). PR #239 actually *adds* reuse: `githubResolveCommitAuthor()` gives fixer commits per-user attribution for free.

**The March plan needs seven concrete corrections before implementation** — the scanner half of the subsystem was substantially rewritten after it was written (multi-source, resumable engine, unified scheduler), and two of its schema snippets are provably broken (verified empirically, see [Empirical findings](#empirical-findings)).

**Real sizing data changes the economics.** From the prod-derived inventory snapshot: 65,941 indexable text files totalling 5.12 GB — but 3.79 GB of that is `.js` (overwhelmingly vendored course-player libraries). The primary use case (HTML) is only ~15,700 files / 0.14 GB. Indexing JS links-only cuts expected DB growth from the March plan's 4–7 GB to **~2 GB**.

**Recommended sequence**: filesystem index → filesystem search/links UI → Git-plane index → unified link search → Git-plane fixer (writes) → filesystem fixer (writes, gated). Read-only milestone in ~2 working weeks; everything hardened in ~5 weeks.

---

## Verification: July Assessment vs. Today's Code

| Assessment claim | Verdict | Notes |
|---|---|---|
| Response headers discarded by HTTP layer | **Still true** | `githubApiRequestRaw()` now at `includes/github_client.php:99` (curl block 127–142); no `CURLOPT_HEADER`/`HEADERFUNCTION`; no `X-RateLimit-*`, `Retry-After`, `Link`, or `ETag` handling anywhere |
| No org-repo lister | **Still true** | Only `/orgs/{org}/repos` call is the **POST** in `githubCreateOrgRepo()` (`:1158`) |
| Git-data primitives present, `base_tree` missing | **Still true** | blob/tree/commit/ref now at `:1206–1348` (assessment cited 1047–1189); `githubCreateTree()` still sends only `['tree' => …]` |
| `github_docs` single-repo hardcoded | **Still true** | `path` is the sole unique key (`schema.sql:3301`); bulk sync `tools/github-docs-sync.php` hardcodes owner/repo/docs-root (lines 32–34), uses per-file Contents API with blob-SHA skip |
| Conversion queue: atomic claim, self-heal, email | **Verified** | `claimNextCourseRepoConversion()` (`course_repo_convert_service.php:652`), 30-min stale reclaim (`:722`), `notifyCourseRepoConversion()` (`:842`) |
| PAT-only auth | **Still true** | `getGitHubConfig()` reads `github_api_token_encrypted` + `github_org` only; zero GitHub-App/OAuth code; `settings/github.php` is PAT-only |
| Zipball limits "100 MB/file, 250 MB total" | **Correction** | Those are `COURSES_CONVERT_MAX_*` caps enforced by the *filesystem-side* convert service (`config.php:351–357`, `course_repo_convert_service.php:170`). `githubDownloadRepoZipToFile()` (`:287`) has **no size cap of its own** — the index worker must add one |
| *(new since)* Commit attribution | **New reuse** | `githubResolveCommitAuthor()` (`:962`) + `githubApplyCommitAuthor()` (`:703`): author = acting human, committer = token identity. Fixer batches should pass the acting super's identity through this |

No proposed Git-plane table (`github_repos`, `repo_index_runs`, `repo_index_worklist`, `repo_files`, `repo_links`, `link_fix_batches`, `link_fix_jobs`) exists anywhere. The assessment's build list, data model, phasing, and decision table remain the reference design for Phases 3 and 5 below.

## Verification: March Plan vs. Today's Code — Seven Corrections

The plan's core design (content table + external-content FTS5 + link table + change log, incremental by hash, separate CLI indexer) is still right. These parts of it are stale or wrong:

### 1. The inventory is multi-source now; the plan is single-root

`files`, `scan_runs`, `deletion_queue`, and all four summary tables carry a `source` column (`'learning'` = Intranet, `'public'` = NonSSO). Roots and base URLs live in the `CONTENT_INVENTORY_SOURCES` registry (`includes/config.php:465`) — there is no single `CONTENT_INVENTORY_SCAN_ROOT` any more (the CLAUDE.md line saying so is stale; fix it in Phase 1).

**Consequences**: the indexer takes `--source=` like the scanner and resolves relative links against the *per-source* `base_url`; new tables need no `source` column of their own (they FK to `files.id`, which encodes it); the search/links UIs get the same source switcher the other inventory pages have (`content-inventory/includes/sidebar_nav.php:34`).

### 2. The scheduling section is obsolete — use the unified scheduler, and there is no "after the nightly scan" moment

The scanner is no longer a 2-minute nightly job: it runs **every 5 minutes** under the unified scheduler (`content_folder_scan`, `includes/scheduler.php:72`, seeded at `database/schema.sql:1390–1400`), processing a resumable `scan_dirs` worklist in 40-second budgeted slices, with a daily fresh pass gated to 02:00 and a six-step, per-source, budgeted finalize.

**Consequences**: register `content_index` as a new scheduler task (the CLAUDE.md 4-step: schema.sql seed + `TASK_REGISTRY` + `tests/setup.sql` + CLI with `runtime_guard`), platform `windows`, suggested `*/10 * * * *` with the same `max_seconds`-budget shape as the scanner. Gate indexing per source on "a completed `scan_runs` row exists for this source" rather than a clock offset. The indexer is trivially resumable by construction (per-file idempotent upserts), so it needs a run-header table but no directory worklist.

### 3. Drop the `files` table changes entirely — no scanner modifications

The plan adds `is_indexable`, `content_indexed_at`, and `content_hash` to `files` and puts a classification step in the scanner. Don't: the scanner's hot loop was just performance-tuned (~70× preload-index speedup, commit `07de769`) and stabilized; keep it stat-only and untouched. The indexer derives its worklist directly:

```sql
SELECT f.id, f.full_path, f.source, f.name, f.modified_at, f.size_bytes
FROM files f
LEFT JOIN file_contents fc ON fc.file_id = f.id
WHERE lower(f.extension) IN (…)           -- candidate set, config-driven
  AND f.size_bytes <= :max_size
  AND f.queue_status IS NULL
  AND (fc.id IS NULL OR f.modified_at <> fc.mtime_at_index)
ORDER BY (fc.id IS NULL) DESC, f.modified_at DESC
LIMIT :batch
```

A 317K-row scan for this predicate is milliseconds in SQLite; no new `files` index or column needed. Note the change test is **string equality against a stored copy of `modified_at`** (`mtime_at_index`), not `modified_at > indexed_at` — the plan's ordering comparison mixes filesystem-local mtimes with `datetime('now')` UTC and can silently skip or re-do work across the tz offset. Equality against a copied value is timezone-proof; the SHA-256 hash remains the authoritative "did content change" check after read.

### 4. The plan's FTS5 triggers are the anti-pattern — copy `courses_fts`, and denormalize `name`

Two defects, both verified empirically ([details below](#empirical-findings)):

- Plain `DELETE FROM file_contents_fts WHERE rowid = old.id` does not work on an external-content FTS5 table. Use the **`'delete'` command form** exactly as `courses_fts` does (`database/schema.sql:605–630`): `INSERT INTO fts(fts, rowid, …) VALUES('delete', old.id, …)` in both the update and delete triggers. Do *not* copy `github_docs_fts` — it is standalone (not content-linked), which is why its plain DELETEs are legal.
- The plan sources the FTS `name` column from `files` via a JOIN in the trigger. External-content mode requires every FTS column to exist on the content table — as proposed, `snippet()` on the name column errors at query time and `INSERT INTO fts(fts) VALUES('rebuild')` hard-fails. **Add `name TEXT NOT NULL` to `file_contents`** (copied from `files.name` at index time; safe because a rename shows up as a new `files` row).

### 5. FK design is fine — cascade deletes fire triggers (verified) — but keep a rebuild command

`file_contents.file_id` keeps `ON DELETE CASCADE`: when the scanner's orphan cleanup deletes `files` rows, the cascade deletes the content rows **and fires the FTS delete trigger** (verified under both `recursive_triggers` settings). Unlike `deletion_queue`'s action-less FK — which wedged orphan removal until commit `733bd6c` — CASCADE deletes rather than aborts, so the scanner needs no new guard. Two belts-and-braces anyway: a PHPUnit test pinning cascade→trigger→FTS behaviour (so a PHP-bundled-SQLite regression surfaces), and a `--verify-fts` maintenance flag on the indexer wrapping FTS5 `integrity-check` / `rebuild`.

### 6. Link extraction: regex with byte offsets, not DOMDocument; store normalized targets

The plan proposes `DOMDocument` for HTML links and records only `line_number`. Two problems: DOM can't yield **byte offsets**, which the July assessment's Plane-B write path depends on ("replace bytes; don't reparse"), and raw-only targets make cross-plane search unreliable. Instead:

- Extract with `preg_match_all(…, PREG_OFFSET_CAPTURE)` across all types — attribute patterns (`href=`, `src=`, `srcset=`, `action=`, `data=`) for HTML, `url()`/`@import` for CSS, path-and-URL string literals for JS. PCRE offsets are byte offsets — exactly what a future byte-surgical fixer needs. Capturing them now costs nothing; backfilling later means re-reading everything.
- Store `raw_target` **and** `normalized_target` (scheme-lowered, host-lowered, tracking-stable form shared with the Git plane's `repo_links.normalized_target`) plus `byte_offset`; keep `line_number` for display.
- Resolution of relative/internal links must be **case-insensitive** (NTFS) and per-source: reuse the PR #237 resolver machinery in `includes/content_inventory_service.php` (`fileToUrl()` `:85`, `directoryToRelPath()` `:102`, and the DB-validated candidate matching in `folderListingResolve()` `:179`) rather than the plan's exact-match `str_replace('\\','/')`, which would mass-produce false "broken link" positives.

### 7. JS is 74% of the bytes and mostly vendored — index it links-only by default

Ground truth from the inventory snapshot (see sizing below): `.js` is 31,706 files / 3.79 GB; the largest single file is 4.8 MB (nothing anywhere trips the 10 MB guard). Course-player runtime (Storyline/Captivate output) dominates. Default: **extract and store links from JS, skip storing/FTS-indexing its content** (`content_index_js_mode = links_only`, config-overridable to `full` or `skip`). Full-text "search everything" stays intact for authored content (HTML/CSS/XML/JSON/TXT/CSV, ~1.35 GB); DB growth drops to ~2 GB total.

**Encoding**: lift the existing pipeline from `readImportCsvFile()` (`includes/import_helpers.php:216`) — `mb_detect_encoding([UTF-8, ISO-8859-1, Windows-1252], true)` → `mb_convert_encoding` → BOM strip. Do **not** run `sanitizeText()` on indexed content — it normalizes quotes/dashes, and the index must preserve the file's actual bytes' meaning for search and (later) fixing.

---

## Ground-Truth Sizing (prod-derived snapshot, 9 June 2026)

Inventory now spans two sources: **317,847 files / 75.4 GB** (the March plan's world was 260,338 / 48.4 GB — the `public` NonSSO source didn't exist yet).

| | learning (Intranet) | public (NonSSO) | Total |
|---|---|---|---|
| All files | 260,338 | 57,509 | 317,847 |
| Indexable text (≤10 MB) | 51,404 / 3.46 GB | 14,537 / 1.66 GB | **65,941 / 5.12 GB** |

By extension (both sources): `.js` 31,706 / 3.79 GB · `.html`+`.htm` 15,678 / 0.14 GB · `.css` 6,608 / 0.73 GB · `.xml` 7,175 / 0.11 GB · `.json` 3,070 / 0.33 GB · `.txt`+`.csv` 1,484 / 0.03 GB · `.php`+`.asp(x)` ~220 / ~0. Zero candidates are junk-flagged, dead-tech-flagged, or in the deletion queue; zero exceed 10 MB.

Projected DB growth (current `content_inventory.db`: 271 MB, WAL):

| Strategy | file_contents | FTS | file_links | Total growth |
|---|---|---|---|---|
| **JS links-only (recommended)** | ~1.35 GB | ~0.4–0.6 GB | 0.1–0.2 GB | **~2 GB** |
| Everything incl. JS content | ~5.1 GB | ~1.5–2 GB | 0.1–0.2 GB | ~7 GB (March plan's upper bound) |

<a id="empirical-findings"></a>
## Empirical Findings (scratch SQLite 3.51; pin with tests on the deployed PHP build)

1. **`ON DELETE CASCADE` fires child-table `AFTER DELETE` triggers** — with `recursive_triggers` both off (default) and on. Scanner orphan cleanup therefore keeps FTS consistent through the cascade, provided the triggers use the correct form.
2. **External-content FTS5 with a column missing from its content table is broken**: `snippet()` on that column errors at query time; `'rebuild'` fails with `no such column`. With the column denormalized onto the content table, the `'delete'` command, `rebuild`, and `integrity-check` all pass.

## Revised Schema (filesystem plane — replaces the March plan's DDL)

All in `content_inventory.db`, created by `tools/migrate_content_inventory_content_index.php` (+ mirrored in the scan service's `contentScanEnsureSchema()` self-heal only if we want parity; migration-only is acceptable). **No changes to `files` or the scanner.** No audit triggers apply (content DB has none).

- `file_contents` — `id` PK, `file_id` UNIQUE FK→`files(id)` ON DELETE CASCADE, `name` (denormalized for FTS), `content`, `content_hash` (sha256), `content_size`, `encoding`, `mtime_at_index` (equality-compared copy of `files.modified_at`), `indexed_at`
- `file_contents_fts` — FTS5 `(file_id UNINDEXED, name, content)`, `content='file_contents'`, `content_rowid='id'`, `tokenize='porter unicode61'`; triggers in the **`courses_fts` `'delete'`-command form**
- `file_links` — `id` PK, `source_file_id` FK→`files(id)` CASCADE, `raw_target`, `normalized_target` (indexed), `target_file_id` FK→`files(id)` SET NULL, `link_type`, `context`, `is_external`, `is_broken`, `byte_offset`, `line_number`, `extracted_at`
- `content_change_log`, `content_index_runs` — per the March plan (rename `index_runs` → `content_index_runs` to avoid a generic name in a shared-pattern codebase)

## The Plan

Sequencing rationale: the filesystem is where ~95% of the searchable content lives today and its scanner substrate just stabilized, so it goes first and ships standalone value (the OpenShift-migration search need). The Git plane follows (small, and its keystone benefits other features). Writes come last — Git writes before filesystem writes, because Git's safety is free and Plane B's write-permission question is still open.

| Phase | Delivers | Key work | Effort |
|---|---|---|---|
| **0 · Preflight** | Go/no-go inputs | Create the tracking GitHub issue; sign off the decision knobs below; check prod disk headroom for ~2 GB; probe one content read per source root under the scheduler-worker identity (scanner only ever `stat()`s — content reads are assumed but unproven); fix the stale `CONTENT_INVENTORY_SCAN_ROOT` line in CLAUDE.md | ½ d |
| **1 · FS content index** | March plan Phase 1, corrected per §1–7 | Migration; `tools/content-index.php` (flags: `--source`, `--full`, `--batch`, `--max-seconds`, `--links-only`, `--max-size`, `--extensions`, `--dry-run`, `--verify-fts`); scheduler registration (4-step); TDD: extraction/normalization/encoding/worklist units + the cascade→FTS pin test | 3 d |
| **2 · FS search + links UI** | March plan Phases 2–3 | `content-inventory/search.php` (FTS + exact-match modes, source switcher), `content-inventory/links.php` (broken links, external domains, URL lookup via `normalized_target`), dashboard cards, nav; super-only to start | 2 d |
| **3 · Git-plane foundation + index** | July assessment A0+A1 | Header capture in `githubApiRequestRaw` (keystone), rate governor, org lister + `github_repos`, zipball-based multi-repo index worker → `repo_files`/`repo_links` (+ an explicit zipball size cap — none exists today); design worker against `getGitHubConfig()` so the pending GitHub-App/installation-token work (attribution Ph3) slots in transparently | 4–5 d |
| **4 · Unified link search** | July assessment A2+B2 | One super-only page querying `repo_links` (main DB) + `file_links` (content DB) by `normalized_target` — **service-layer merge over two PDO handles** (per `getSecondaryDb()` convention), not `ATTACH` | 2 d |
| **5 · Git-plane fixer (writes)** | July assessment A3+A4 | `link_fix_batches`/`link_fix_jobs` (conversion-queue pattern), dry-run diff, `base_tree` param, one-commit-per-repo or PR, `[skip ci]` default, commit attribution via `githubResolveCommitAuthor()`, super-only + audited, rollback via recorded SHAs | 5–6 d |
| **6 · FS fixer (writes)** | July assessment B3 | **Gated**: requires the write-permission answer (July doc's open question) + explicit approval. Backup-before-edit (`_trash` pattern), byte-replace at recorded offsets with re-verification, encoding/BOM/CRLF-preserving atomic writes, plane routing (`COURSES_PUBLISH_DIR/*` hits → fix in the repo, never on disk) | 5–7 d |

**Read-only milestone = end of Phase 4 (~11–12 working days)**: paste a link, see every occurrence across all org repos and both filesystem sources. Zero write risk. Full hardened capability ≈ 5 weeks, at the optimistic end of the July assessment's 6–8-week envelope (the savings are real: no scanner changes, JS links-only, and the A-phase reuse claims all verified).

Each phase is a separate branch off `main`, `composer ci` before push, one PR per phase against the tracking issue.

## Decision Knobs (recommendations)

| Decision | Recommendation |
|---|---|
| JS content indexing | `links_only` default; config knob to widen. Revisit if someone actually needs full-text search inside JS |
| Initial extension set | All Tier-1 text types at once (HTML-only staging buys nothing — HTML is 0.14 GB) |
| Search/links access | Super-only at first (matches deletion-queue gating); drop to admin later if demand appears |
| Change-log retention | Unlimited for now; rows are tiny. Revisit with real data |
| Broken-link notifications | Dashboard card only; wire `triggerEmailEvent` later if wanted |
| Binary extraction (DOCX/PPTX/PDF) | Defer (March plan Phase 4 stance unchanged) |
| Git-plane knobs (PR-vs-commit, PAT-vs-App, match modes, `[skip ci]`, all-repos scope, super-only) | July assessment's recommendations stand unchanged |

## Open Items Carried Forward

1. **Plane-B write permission** (July assessment's open question) — must be answered before Phase 6 starts; does not block Phases 0–5.
2. **Prod disk headroom** — assumed fine for ~2 GB; verify in Phase 0.
3. **Tracking issue** — none exists yet for any of this work; Phase 0 creates it.
