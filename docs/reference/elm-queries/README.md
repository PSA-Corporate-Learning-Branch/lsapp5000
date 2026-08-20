# ELM public query definitions

Verbatim `View SQL` output from PeopleSoft ELM Query Manager, kept here because these
definitions live **only** in ELM — there is no other copy, and they are not recoverable
from a CSV export because the join shape matters.

**When you change a query in ELM, paste the new `View SQL` here in the same commit.**
Keep the SQL bodies verbatim so successive captures diff cleanly — analysis belongs in the
header comment, not inline.

| File | What it is |
|------|------------|
| `catalog-current-2026-08-08.sql` | The live catalog query. Feeds the sync today. |
| `catalog-consolidated-target.sql` | **The goal:** one query replacing both current ones, one row per course. Not yet built. |

Build instructions: [`docs/guides/elm-query-consolidation-build.md`](../../guides/elm-query-consolidation-build.md).

## Watch out

**There are two catalog queries in ELM.** A much older one still exists and is easy to
open by mistake. Tell them apart by the live one's
`C.LM_CS_SHRT_NM IN ('Topic','Group','Audience')` clause — the old one lacks it. Don't edit
the old one.

## Still to capture

- **The keywords query** (`GBC_ATWORK_CATALOG_KEYWORDS`) — 2590 rows for 399 courses. The
  three keyword subqueries in the target file are written against *inferred* table names
  and cannot be trusted until this is captured.
- **Whatever backs the `GBC_LEARNINGHUB_SYNC2` REST endpoint.** It may be a third
  definition: the live catalog query renders `Course Last Modified` through
  `TO_CHAR(...,'YYYY-MM-DD-HH24.MI.SS.FF')`, but the CSV export shows
  `2025/08/13 11:46:48AM` and the API returns `2025-08-13T11:46:48-0700`. The API also
  labels that column with a field name rather than `EXPR<n>_<n>`, which is how it names the
  aggregate in column 10. Unexplained — resolve it before assuming the endpoint and the CSV
  are the same query.
