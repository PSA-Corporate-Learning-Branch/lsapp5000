# Content Search & Link Reports

LSApp indexes the *content* of the production learning sites — not just their file listings — and every link written inside that content. That powers three things in the Content Inventory sub-app (super-only for now):

- **Search Content** — full-text search across everything on the Learning (intranet) and Public (NonSSO) shares
- **Link Reports** — dead URLs, missing files, external domains
- **URL lookup** — paste any URL and see every file *and every course repo* that links to it, even when the URL is dead

It exists for one core problem: **when content moves (especially during the GitHub migration), every reference to the old location breaks, wherever it lives.** This tooling finds all of those references in seconds. Tracking issue: [#307](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/307).

## What is indexed

Two "planes," one shared language:

| | Filesystem plane | Git plane |
|---|---|---|
| Covers | `/Learning` (intranet) + NonSSO share — ~66k text files | Course repos in the GitHub org |
| Which files | HTML, CSS, XML, JSON, TXT, CSV, Markdown ≤ 10 MB. JS is **links-only** (links extracted, source not searchable — most JS is vendored course-player runtime) | Same rules, from one zipball per repo |
| Which items | Every file the scanner has inventoried | **Only repos attached to a course** (`repository_url`) **or tagged with the `lsapp-index` GitHub topic**. The rest of the org is inventoried (name, dates) but never downloaded |
| Freshness | Re-indexed within ~10 min of the scanner seeing a change | Re-indexed within ~15 min of a push |
| Stored in | `content_inventory.db` (`file_contents`, `file_links`) | main DB (`github_repos`, `repo_files`, `repo_links`) |

Both planes record every link occurrence with its **exact byte offset** in the file and a **normalized target** that means the same thing on both sides — that is what makes cross-plane search (and the future automated fixer) possible.

**To opt a repo into indexing** without attaching it to a course: on github.com, repo → About → add the topic `lsapp-index`. It joins the index within a day (or immediately after `php tools/repo-index.php --enumerate`).

## Search Content

`Content Inventory → Search Content`

- **Word search** (default): ranked full-text search with highlighted snippets. Stemming is on — *learning* matches *learned/learns*. Add `*` for prefix matching (`facilit*`).
- **Exact text**: case-sensitive byte match, for code fragments, IDs, or exact phrases.
- Filter by source and file type. Result rows link to the live page and its folder in the inventory.

## Link Reports

`Content Inventory → Link Reports` — five views:

- **Dead URLs** (default): links written as web addresses — absolute or root-relative — whose target no longer exists on our sites. *This is the "someone clicks and gets a 404" list*, ranked by how many places reference each dead target.
- **Missing files**: document-relative references inside course packages whose target file is missing (package integrity — e.g. a half-copied course folder).
- **Broken link occurrences**: the flat list behind either report; every row shows the file, the link exactly as written, its tag context, and line number.
- **External domains**: every outside host we link to, ranked by link count.
- **URL lookup**: see below.

Both broken reports group **spelling variants of the same target into one row** (e.g. `../embc/Resources/x.pdf` and `/learning/RL_test/embc/Resources/x.pdf` are one dead target). Unresolved JS string literals are deliberately *excluded* from "broken" — module IDs and token names inside vendored players look like paths but aren't links; they're recorded as unverifiable instead.

## URL lookup — "who links to this?"

Paste a URL (or a bare path) into `Link Reports → URL lookup`. Three possible answers:

1. **Green — resolves to an inventory file.** Inbound links are found through the file itself, so *every spelling* is caught: relative, root-relative, absolute, default-document, any casing.
2. **Amber — the location is inside our sites but no such file exists.** The dead-URL case. Inbound links are found through the *canonical resolved identity* every link stores, so relative spellings still surface. This is the migration workflow: paste the 404, get the fix list.
3. **Grey — not our sites.** External URL; matched against link targets as written (normalized).

Below the filesystem results, a second table lists **course-repo occurrences**, each deep-linking to the exact file and line on GitHub.

## Operations

| Task | Schedule | What it does |
|---|---|---|
| `content_folder_scan` | every 5 min (Windows) | File metadata scan (pre-existing) — the indexer trusts only scanned files |
| `content_index` | every 10 min (Windows) | Indexes changed files' content + links, both sources |
| `repo_index` | every 15 min | Enumerates the org daily (metadata only); indexes in-scope repos whose `pushed_at` moved |

Useful CLI (run from the app root on the server):

```
php tools/content-index.php --probe             # verify content-read access per source
php tools/content-index.php --full --loop       # re-extract everything (after extractor changes)
php tools/content-index.php --verify-fts        # FTS integrity check / rebuild
php tools/repo-index.php --enumerate            # refresh the org repo inventory now
php tools/repo-index.php --repo=org/name        # index one repo (bypasses scope)
```

Everything is budgeted, resumable, and self-healing: interrupted runs lose at most one file/repo of work, and the schema repairs itself on every run. All of it is **read-only** — nothing in this tooling writes to the shares or the repos.

## Under the hood (pointers)

- Engines: `includes/content_index_service.php` (filesystem), `includes/repo_index_service.php` (Git), `includes/link_search_service.php` (unified lookup)
- The Git plane reuses the filesystem plane's extractors verbatim, so byte offsets and normalized targets are identical across planes
- Migrations: `tools/migrate_content_inventory_content_index.php`, `tools/migrate_github_repo_index.php`, `tools/migrate_broken_link_semantics.php`
- Roadmap and design decisions: [Content Index & Link Fixer — Status and Roadmap](../development/content-index-roadmap.md)
