# Codebase Size Snapshot — 17 July 2026

**Date**: 17 July 2026
**As of commit**: `1477428` (merge of PR #284, admin Add Person)
**Method**: line counts over git-tracked files only — `storage/`, `import-data/`, and the Composer `vendor/` tree are gitignored and therefore excluded automatically. Raw `wc -l` line counts (blank lines and comments included), which is the honest way to read every number below.

## Headline

**~191,000 lines of first-party code** (PHP application + tests + own JS/CSS + SQL). Counting everything authored in the repo — code, config, scripts, and documentation prose — **~236,000 lines**.

## Breakdown

| Category | Files | Lines |
|---|---:|---:|
| **PHP application** (root pages, `includes/`, `tools/`, sub-apps) | 549 | **134,107** |
| **Tests** (PHPUnit suites + fixtures under `tests/`) | 189 | 43,939 |
| First-party JS/CSS (`assets/`, excluding vendored) | 27 | 8,736 |
| SQL (`database/schema.sql` + `tests/setup.sql`) | 2 | 4,387 |
| *First-party code subtotal* | *767* | ***191,169*** |
| Config / scripts / other (composer, workflows, shell, JSON) | 43 | 8,680 |
| Documentation prose (`docs/` markdown/html/txt) | 187 | 36,402 |
| *Authored total* | *997* | ***236,251*** |
| Vendored assets (htmx etc. under `assets/vendor/`) — not ours | 23 | 4,185 |

## Notable ratios

- **Tests : app code ≈ 1 : 3** (43,939 test lines against 134,107 application lines) — a strong ratio for a traditional PHP codebase, sustained by the local-first CI model (`composer ci` = lint + PHPStan + security + PHPUnit before every push). At this snapshot the suite is 2,326 tests / 7,636 assertions.
- **Docs ≈ 27% of the size of the app code** — 187 markdown documents spanning guides, assessments, and specs, served in-app through the documentation hub.
- The `database/schema.sql` alone is a meaningful artifact: one canonical file defining the full main-DB schema, seed data, and every audit trigger.

## Measurement notes

- Counts are raw physical lines. Non-blank/non-comment "logical" counts would run ~20–30% lower; the raw number is used because it is reproducible with no tooling.
- `docs/` contains committed **MP4 presentations and screencasts**; a naive `wc -l` over all of `docs/` reports ~351K "lines" because it counts newline bytes inside the video binaries. The documentation figure above counts text formats only (`.md`, `.html`, `.txt`).
- Secondary SQLite databases (newsletters, content inventory, surveys) have no checked-in schema file of their own — their schemas live in migrations under `tools/`, which are counted in the PHP application figure.

## Reproducing / refreshing this snapshot

```bash
git ls-files | awk -F. '
{
  file=$0; ext=(NF>1 ? tolower($NF) : "(none)"); grp="other"
  if (file ~ /^assets\/vendor\//) grp="vendored-assets"
  else if (file ~ /^tests\//) grp="tests"
  else if (file ~ /^docs\//) grp="docs"
  else if (ext=="php") grp="php-app"
  else if (ext=="sql") grp="sql"
  else if (ext=="md") grp="docs"
  else if (ext=="js"||ext=="css") grp="assets-own"
  print grp"\t"file
}' | while IFS=$'\t' read -r grp f; do
  echo -e "$grp\t$(wc -l < "$f" 2>/dev/null || echo 0)"
done | awk -F'\t' '{sum[$1]+=$2; cnt[$1]++}
  END {for (g in sum) printf "%-16s %6d files %9d lines\n", g, cnt[g], sum[g]}' | sort -k4 -rn

# Docs prose only (excludes committed video binaries):
git ls-files docs/ | grep -E '\.(md|html|txt)$' | while read -r f; do wc -l < "$f"; done \
  | awk '{s+=$1; n++} END {printf "%d text files, %d lines\n", n, s}'
```

When refreshing, copy this file to a new dated filename rather than editing in place — the point of a snapshot is the series.
