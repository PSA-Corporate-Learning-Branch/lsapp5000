# Content Index & Link Fixer — Status and Roadmap

**Updated:** 24 July 2026 · **Tracking:** [#307](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/307) · **User guide:** [Content Search & Link Reports](../guides/content-search-and-link-reports.md)

## The problem this solves

Learning content lives in two worlds: ~75 GB across the intranet `/Learning` and public NonSSO shares, and a growing set of GitHub course repos. As content migrates to Git, **every reference to an old location breaks — wherever that reference lives**: in other filesystem pages, in other repos, in decades of accumulated HTML. Before this work, finding those references meant grep-by-hand across a 300k-file share; fixing them meant nothing at all.

The program builds, in order: **(1) an index** of all content and every link in it, **(2) a search** over that index, and **(3) a fixer** that can rewrite a link everywhere it occurs — Git repos first (safe by nature), filesystem later (safety has to be manufactured).

## Where we are: the read-only milestone is shipped ✅

Phases 0–4 are built, deployed to production, and verified against real data (23–24 July 2026, PRs #308–#316). **Everything so far is read-only — zero write risk.**

| Shipped | What it gives us |
|---|---|
| Filesystem content index | ~66k text files' content + every link occurrence, with exact byte offsets, refreshed within minutes of a change |
| Search Content | Ranked full-text search (+ exact mode) across both shares |
| Link Reports | Dead URLs / Missing files / External domains, spelling variants collapsed per target |
| Git-plane index | Course-attached and `lsapp-index`-tagged repos: content + links, one API call per repo, rate-governed |
| Unified URL lookup | Paste any URL — **including a dead one** — and see every referencing file and repo, any spelling, with GitHub deep links |

Verified on production during rollout: a real dead-link case (`RL_test/EMBC` → sibling `embc/Resources` PDFs that exist only on the NonSSO site) was correctly detected, exposed a lookup gap, and drove the canonical-identity fix (#316) — now regression-tested.

### Decisions already made (and why)

| Decision | Call | Rationale |
|---|---|---|
| "Broken links" means | **Dead URLs** (address-shaped, authored) as the headline; in-package relative breakage is a separate *Missing files* view | Match what a human means by a broken link; keep package plumbing out of the headline |
| JS handling | Links extracted; source not stored/searchable; unresolved JS literals are *unverifiable*, never *broken* | 74% of text bytes are vendored player runtime; module IDs/token names would flood every report |
| Repo scope | **Course-attached (`courses.repository_url`) ∪ `lsapp-index` topic** — never the whole org | Most org repos have nothing to do with course content; topic is a zero-API-cost opt-in anyone can set |
| Access | Super-only, built to widen to admins later (one line per page) | Shake out semantics before broadening |
| Byte offsets + shared normalization | Every link stores its exact byte position and a cross-plane normalized target | The future fixer replaces bytes surgically and must match links across planes |

## Where we're going

### Phase 5 — Git-plane link fixer (next build; design-first)

Paste a dead URL → choose a replacement → **dry-run diff** → land the fix as one commit (or PR) per affected repo, with recorded SHAs for rollback. Super-only, fully audited. The safety is largely free — every change is a revertable commit.

**Open decisions — input welcome before design sign-off:**

- **Direct commit to default branch, or feature-branch + PR per repo?** (Recommendation on file: PR by default, configurable.)
- **Should fix commits carry `[skip ci]`?** (Recommendation: yes by default, opt-in to trigger workflows — a sweep shouldn't ignite N Actions runs.)
- **Match modes:** exact URL + host/path for v1; regex behind a flag; how clever is too clever?
- Who may run a batch, and what does the approval/report trail look like?

*Deliberately not started:* the Git plane currently indexes few/no repos (attachments are just beginning), and a fixer with nothing to fix teaches nothing. Design doc first, sign-off, then build.

### Phase 6 — Filesystem fixer (gated)

In-place edits on the production shares, with the Git safety net rebuilt by hand: backup-before-edit (the `_trash` pattern), byte-surgical replacement at recorded offsets with re-verification, encoding/BOM/line-ending preservation, atomic writes. Routes any hit under the course-publish folders to the *repo* instead (fix at source, never the build artifact).

**Gate: a policy decision that in-place production edits are acceptable, and under what controls.** (Capability is proven — the trash pipeline already writes under the content roots with the same identity.) This is the right agenda item for a broader conversation before anything is built.

### Pinned / deferred (decided, not scheduled)

- **External URL liveness** (dead links to *other* sites): deferred — will leverage related URL-checking work happening elsewhere rather than building independently.
- **Org repo directory page**: human-friendly listing of all org repos for non-GitHub folks; the inventory table already holds the data.
- **Widen access to admins** after the super-only shakeout.
- **Broken-link notifications** (email/digest) — dashboard-only today.

## Cost / risk profile so far

- Storage: ~2 GB in `content_inventory.db` (versus ~7 GB unscoped) + a small main-DB footprint for the repo plane.
- GitHub API: ~4 metadata calls/day + 1 call per pushed in-scope repo — noise against a 5,000/hr budget, with a header-driven governor regardless.
- Runtime: everything runs in budgeted 40-second slices under the unified scheduler; interrupted work resumes losslessly.
- Blast radius: read-only end to end; "rollback" of any component is disabling its scheduled task.

## Reference material

- Governing plan: `content-indexing-and-link-fixer-plan-2026-07-16.md` (assessment archive) — reconciles the March 2026 filesystem plan and the July 2026 two-plane fixer assessment; its corrections were applied and its empirical findings are pinned by tests.
- Phase-by-phase record with all merged PRs: issue [#307](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/307).
