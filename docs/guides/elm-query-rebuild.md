# Rebuilding the ELM Catalog Query in Query Manager (UI Guide)

> **Status: Pinned, not started.** This guide is a plan, not work-in-progress. Picking it up requires Query Manager access in PeopleSoft ELM, which we don't have at the time of writing.

## Returning to this guide later

If you've come back to this with the goal of starting Phase 1, skim this section first — it's the minimum context you need. The full background is in the rest of the guide.

**What this is for.** Rebuilding two PeopleSoft Query Manager public queries (`GBC_ATWORK_CATALOG` and `GBC_ATWORK_CATALOG_KEYWORDS`) so that the daily LearningHUB sync stops doing redundant work both in Oracle and in our PHP. The queries currently produce two CSVs that `sync/process.php` merges and filters; the rebuild eventually collapses them into one CSV with the partner-keyword opt-in pushed into SQL.

**The two existing queries** live in PeopleSoft (no copy in this repo). The output CSVs land in `storage/sync/` as `GBC_LEARNINGHUB_SYNC2.csv` (catalog — the file name does not match the query name; whoever uploads renames it) and `GBC_ATWORK_CATALOG_KEYWORDS.csv` (keywords).

**The original SQL** (as of this guide's writing) is preserved in this repo's git history alongside the conversation that produced this guide — if you need to diff against it, retrieve it from the conversation transcript or ask the person who provided it (Allan). Do not reverse-engineer it from the CSV; the join shape matters.

**Where to start.**

- If your goal is to *just clean up* without changing any downstream behavior: Phase 1. Each sub-step is independently reversible. No app changes needed. This is the right place to start when you first regain Query Manager access.
- If you have time and confidence to also change the CSV contract: Phase 2. Pair with `sync/process.php` changes — see Phase 4.
- If the original two queries no longer exist in PeopleSoft (someone else changed them in the interim): re-export them, save them somewhere durable, and *then* start Phase 1. Don't begin from a query you can't compare against.

**Don't skip Phase 3.** Validation against the current intermediate CSV is the only way you'll catch a join that quietly fans rows.

**Related app-side cleanups** identified in the same analysis (HTML-encoded course names, a dead whitelist, partner-code maps, silent audience drops) have since largely shipped in `sync/process.php` — see Phase 4 for status.

---

This guide walks through rebuilding the `GBC_ATWORK_CATALOG` (and optionally `GBC_ATWORK_CATALOG_KEYWORDS`) public queries in PeopleSoft Query Manager — the visual builder at **Reporting Tools > Query > Query Manager** — to match the slimmer, single-CSV target described in the redesign analysis. It is written for someone who has Query Manager access and the existing query open, but does not have direct SQL paste access.

> **Why we're doing this.** The current query has four self-joins of `PS_LM_CI_TBL` (one of them — alias `J` — entirely unused), a 32-branch ministry CASE that the app never reads, three duration columns the app no longer carries at all (the `Not Listed` placeholder now survives only in the legacy-parity `sync/process-similar.php`), an activity COUNT joined through `PS_LM_ACT` whose result is also unused, and a tautology (`(X = 1016) OR (X <> 1016)`) in the keywords variant. Removing those is mostly a deletion exercise; the bigger win is folding the keyword opt-in (Keyword Type ID `1039`) into a SQL `EXISTS` so courses without a Learning Partner keyword never leave ELM.

---

## Query Manager UI map

You will move between these tabs across the top of the query editor. Open one at a time:

| Tab | What it controls |
|-----|------------------|
| **Records** | The tables (records) in the FROM clause, including joins. |
| **Query** | Field checkboxes — picks which columns from each record appear in the SELECT. |
| **Fields** | Display order, column heading, sort order, aggregate-function flag, distinct flag. |
| **Criteria** | The WHERE clause — every condition, including auto-generated EFFDT subqueries. |
| **Having** | WHERE-style conditions that filter on aggregate results (only used if you have aggregates). |
| **Expressions** | Free-form SQL fragments (e.g. `LISTAGG(...)`, `CONCAT(...)`, `CASE WHEN ...`). Each expression can be flagged "Use as Field" to appear in the SELECT, and/or "Aggregate Function" if it aggregates. |
| **Prompts** | Bind variables — not needed here. |
| **View SQL** | Read-only preview of the generated SQL. Use this constantly to confirm each change. |
| **Run** | Executes the query and offers Excel/CSV download. |

Reference screenshots from Oracle's PeopleTools 8.58 PeopleBook (these are public docs.oracle.com URLs — you may need to be on a network that can reach them):

- **Records page** — [i7cb09f96n-7ffb.png](https://docs.oracle.com/cd/F30998_01/pt858pbr2/eng/pt/tpsq/img/i7cb09f96n-7ffb.png)
- **Query page (field picker)** — [i7cb09f96n-7ffa.png](https://docs.oracle.com/cd/F30998_01/pt858pbr2/eng/pt/tpsq/img/i7cb09f96n-7ffa.png)
- **Fields page** — [i7cb09f96n-7ff9.png](https://docs.oracle.com/cd/F30998_01/pt858pbr2/eng/pt/tpsq/img/i7cb09f96n-7ff9.png)
- **Edit Field Properties** — [i7cb09f96n-7ff6.png](https://docs.oracle.com/cd/F30998_01/pt858pbr2/eng/pt/tpsq/img/i7cb09f96n-7ff6.png)
- **Run page** — [i7cb09f96n-7ff4.png](https://docs.oracle.com/cd/F30998_01/pt858pbr2/eng/pt/tpsq/img/i7cb09f96n-7ff4.png)
- **Hierarchy/Related Record join select** — [ia2cf27cn-7483.png](https://docs.oracle.com/cd/F28299_01/pt857pbr3/eng/pt/tpsq/img/ia2cf27cn-7483.png)

If the images don't load, the Quest Oracle Community deep-dive ([linked at the bottom](#references)) covers the same screens.

---

## Recommended approach: clone, don't edit in place

1. Open `GBC_ATWORK_CATALOG` in Query Manager.
2. **Save As** → name it `GBC_ATWORK_CATALOG_V2` (or whatever your team's convention is). Public, same folder.
3. Make every change in the V2 copy. The current sync workflow keeps running against the original until you're ready to swap.
4. When V2 is verified, hand off the new public-query name and the new column order to whoever maintains `sync/process.php` so the upload step can switch.

> Tip: keep a third query, `GBC_ATWORK_CATALOG_DIFF`, that you use solely to compare row counts and `LM_CI_ID` sets between V1 and V2 by exporting both to Excel. Fastest sanity check.

---

## Phase 1 — Cleanup (no behavior change)

These steps are pure removal and re-aliasing. Each one shrinks the query without changing what rows or columns it should produce. Run **View SQL** after every step and spot-check against the original.

### 1.1 Delete the unused `J` alias

In the original SQL, `PS_LM_CI_TBL J` is referenced only by `A.LM_CI_ID = J.LM_CI_ID` and a redundant max-EFFDT subquery on itself. It contributes no fields and no real filter.

**In the UI:**

1. Go to **Records**. You'll see four rows for `LM_CI_TBL` (aliases A, D, G, J in the SQL — Query Manager labels them A, B, C, D internally based on insertion order; the alias number is shown at the right end of each row).
2. Identify the `LM_CI_TBL` row whose only usage is the self-join (the one whose alias does **not** appear in any field on the **Query** tab and whose criteria are only `A.LM_CI_ID = X.LM_CI_ID` plus a max-effdt subquery).
3. Click the **Delete record** trash icon on that row.
4. Query Manager will warn you about dependent criteria. Confirm — it auto-removes the join criterion and the orphan EFFDT subquery.
5. **View SQL** — confirm the `J` alias and its entire correlated max-effdt subquery are gone.

### 1.2 Collapse the remaining `LM_CI_TBL` self-joins (A / D / G)

A, D, G are all the same row for the same `LM_CI_ID`; the Query Manager visual builder created them because the original author added `LM_CI_TBL` once per related-record path (catalog → category, catalog → delivery method, catalog → security/learner-group). Functionally only `A` is needed; D and G's effdt subqueries are duplicates of A's.

**Decision point:** Some PeopleSoft Query Manager versions disallow a record being joined more than once "as base" — meaning you may not be able to fully eliminate D and G without rebuilding the related-record joins to hang directly off A. If that's the case in your environment, **skip this step in Phase 1** and pick it up in Phase 2 when you're rebuilding from scratch anyway.

If you can collapse them in place:

1. On **Records**, for each of D and G, change the join to point at A directly (click the join link → choose A as the parent).
2. Delete the redundant max-EFFDT criteria for D and G on the **Criteria** tab. Keep A's.
3. **View SQL** — only one `EFFDT = (SELECT MAX ...)` block should remain for `LM_CI_TBL`.

### 1.3 Delete the LRQ_THRESHOLD ministry CASE

This is the 32-branch CASE producing column 13 of the SELECT. The downstream app (`sync/process.php`) does not consume it — it builds "Course Owner Org" from Keyword Type 1039 in the keywords CSV.

1. Go to **Expressions**. Find the expression containing `SUBSTR(A.LM_LRQ_THRESHOLD, 2, 2)`.
2. Click **Delete** on that expression row. If Query Manager refuses because it's marked "Use as Field," first go to the **Fields** tab and remove the field, then return to **Expressions** and delete.
3. **View SQL** — both the SELECT-list CASE and its mirror in the `GROUP BY` should be gone.

### 1.4 Delete the duration fields and the activity COUNT

The duration trio (`K.LM_DURN_DAYS`, `K.LM_DURN_HRS`, `K.LM_DURN_MINS`) and `COUNT(DISTINCT K.LM_ACT_CD)` all live on the `PS_LM_ACT` join via alias K. The current `sync/process.php` builds a 15-column intermediate row with no duration column at all, and never reads the count — so these ELM fields are dead weight.

1. **Fields tab** — uncheck (or delete) the four columns: `LM_DURN_DAYS`, `LM_DURN_HRS`, `LM_DURN_MINS`, and the COUNT field.
2. **Query tab** — uncheck any K fields still selected.
3. **Records tab** — if `PS_LM_ACT K` is now unreferenced anywhere except the active-offering filter (Phase 1.5), keep it; otherwise delete it.
4. **View SQL** — confirm the GROUP BY shrinks to just the columns you actually need.

### 1.5 Tighten the active-offering test

The original has a three-branch OR clause and an `IN`-subquery that re-walks `PS_LM_DMTHD/PS_LM_ACT` with its own EFFDT subqueries. This is real logic — it filters to courses with at least one currently-active offering — but it can be simplified into a single `EXISTS`.

This change is invasive enough that it's better to make it during Phase 2 (rebuild) rather than Phase 1 (in-place cleanup). For Phase 1, **leave the active-offering OR clause as-is**, just confirm the criteria still reference the correct aliases after removing K's columns.

### 1.6 Clean up the keywords query

In `GBC_ATWORK_CATALOG_KEYWORDS`:

1. **Criteria tab** — find the row `(E.LM_DMTHD_TYPE_ID = 1016) OR (E.LM_DMTHD_TYPE_ID <> 1016)`. This is a tautology. Delete the whole criterion.
2. **Records tab** — the `D/E/F` and `G/H/I` join paths contribute no fields to this query's SELECT (which only shows course code, course name, keyword, keyword type id, keyword type name). Delete the records that aren't referenced by any field or any kept criterion.
3. **View SQL** — should be roughly half the original length.

> If you're going to do Phase 2 (consolidate to one query), you may not need to keep `GBC_ATWORK_CATALOG_KEYWORDS` at all. Decide based on whether your Query Manager version supports `LISTAGG` (most modern Oracle PeopleSoft installs do).

---

## Phase 2 — Consolidate to one query (optional but worthwhile)

The goal: one row per course, with keywords pre-aggregated and the partner gate enforced in SQL. This eliminates the keywords CSV, eliminates `process.php`'s `mergeKeywords` step, and prevents non-opted-in courses from ever leaving ELM.

### 2.1 Add the partner-keyword gate (`EXISTS` on Type 1039)

The Quest community has good notes on this; Oracle's official walkthrough is at [Working with Subqueries (PeopleTools)](https://docs.oracle.com/cd/E25688_01/pt852pbr0/eng/psbooks/tpsq/htm/tpsq04.htm).

1. Go to **Criteria**. Click **Add Criteria**.
2. **Expression 1 Type** = `Expression`. In the box, enter: `'X'` (literal — we just need something to attach the EXISTS to; PeopleSoft requires Expression 1 to be non-empty even though EXISTS doesn't use it).
3. **Condition Type** = `exists`. Once you pick this, **Expression 2** locks to "Subquery" — that's expected.
4. Click **Define/Edit Subquery**.
5. Query Manager opens a fresh **Records** tab inside the subquery scope.
6. Add `PS_LM_KWRD_CI_TBL`. On its **Query** tab, check no fields (a subquery used by EXISTS only needs to return any row; PeopleSoft will SELECT a `'X'` literal automatically).
7. On the subquery's **Criteria** tab:
   - Add `LM_CI_ID = A.LM_CI_ID` — but in Query Manager you reference the outer alias by typing it manually. Click **Add Criteria**, set Expression 1 to the subquery's `LM_CI_ID`, condition `equal to`, Expression 2 type = `Field`, and pick `A.LM_CI_ID` from the outer record list. (The dropdown shows outer-query fields prefixed with their alias.)
   - Add `LM_KWRD_TYPE_ID = 1039` — Expression 1 = subquery's `LM_KWRD_TYPE_ID`, condition = `equal to`, Expression 2 type = `Constant`, value = `1039`.
8. Click **Return to Outer Query**.
9. **View SQL** — you should see something like:
   ```sql
   AND EXISTS (
     SELECT 'X' FROM PS_LM_KWRD_CI_TBL
      WHERE LM_CI_ID = A.LM_CI_ID
        AND LM_KWRD_TYPE_ID = 1039
   )
   ```
10. **Run** the query. The row count should drop to roughly the count of opted-in courses (i.e., the number of rows the current `process.php` actually keeps after its partner-keyword opt-in gate (`if ($partnerKey === '') continue;`, around `sync/process.php:217`)).

### 2.2 Replace the excluded-categories block with `NOT EXISTS`

The original uses a correlated `NOT IN` subquery that's misleadingly written (the `B.LM_CATG_ID IN (...)` reference is to the outer B, not the inner table). Rewrite as a clean `NOT EXISTS`.

1. Go to **Criteria**. Find the `LM_CI_ID NOT IN (SELECT ... PS_LM_CATG_CI_TBL ...)` row. Click **Edit**.
2. Change **Condition Type** to `does not exist`.
3. **Define/Edit Subquery** → in the subquery, add `PS_LM_CATG_CI_TBL` with criteria:
   - `LM_CI_ID = A.LM_CI_ID` (outer reference, same technique as 2.1).
   - `LM_CATG_ID in list` — set value type to `List`, paste the IDs `1001, 1002, 1003, 1006, 1007, 1008, 1010, 1014, 1016, 1017, 1018, 1019, 1020, 1021, 1022, 1023, 1024, 1025, 1026`.
4. Return to outer query. **View SQL**.

### 2.3 Add the keywords aggregation expression (LISTAGG)

This is the column that replaces the second CSV. Reference: [Aggregate Data Into a Single Column (PeopleSoft Tricks)](https://peoplesofttricks.com/aggregate-data-into-a-single-column/) — it has the exact dialog screenshots.

Screenshots from that walkthrough:
- **Expression dialog** — [query_expression_using_listagg.png](http://peoplesofttricks.com/wp-content/uploads/2019/05/query_expression_using_listagg.png)
- **Result rows** — [query_using_listagg.png](http://peoplesofttricks.com/wp-content/uploads/2019/05/query_using_listagg.png)

In your query:

1. You need keyword data inside the main query. There are two ways; the cleaner one is via a **scalar subquery expression**:
2. Go to **Expressions** → **Add Expression**.
3. Configure:
   - **Expression Type**: Long Character
   - **Length**: 4000 (or whatever your DB's LISTAGG max is — Oracle's hard cap is 4000 for VARCHAR2; if you bust it, fall back to keeping the second CSV)
   - **Aggregate Function**: leave UNCHECKED (this is a scalar subquery, not an aggregate over the outer query)
   - **Expression Text**:
     ```
     (SELECT LISTAGG(N.LM_KWRD, '|') WITHIN GROUP (ORDER BY N.LM_KWRD)
        FROM PS_LM_KWRD_CI_TBL K
        JOIN PS_LM_KWRD_TBL N
          ON N.LM_KWRD_TYPE_ID = K.LM_KWRD_TYPE_ID
         AND N.LM_KWRD_ID      = K.LM_KWRD_ID
       WHERE K.LM_CI_ID = A.LM_CI_ID)
     ```
4. Tick **Use as Field**.
5. Save the expression.
6. On **Fields**, the new column appears at the bottom — drag it into the position where the app expects the new "Keywords" column.
7. **View SQL** to confirm the subquery is correctly correlated to outer `A.LM_CI_ID`.
8. **Run** — spot-check a few course codes against the current keywords CSV.

> **If your Query Manager rejects free-form SQL inside Expression Text** (some locked-down installs do), you have two fallbacks: (a) request the DBA to create a view that wraps the LISTAGG and join it as a record; (b) keep the keywords CSV but trim everything else.

### 2.4 Add a partner-code expression (Keyword Type 1039)

Same pattern as 2.3 but returning the partner key string:

```sql
(SELECT MIN(N.LM_KWRD)
   FROM PS_LM_KWRD_CI_TBL K
   JOIN PS_LM_KWRD_TBL N
     ON N.LM_KWRD_TYPE_ID = K.LM_KWRD_TYPE_ID
    AND N.LM_KWRD_ID      = K.LM_KWRD_ID
  WHERE K.LM_CI_ID         = A.LM_CI_ID
    AND K.LM_KWRD_TYPE_ID  = 1039)
```

`MIN()` defends against the (rare) case of multiple Type-1039 keywords on one course.

### 2.5 Aggregate categories into one column (preserving Short Name dispatch)

`sync/process.php` dispatches each category by the `Short Name` field (the switch is around lines 248-265) — `Audience`, `Group`, `Topic`, or default. To keep that working after consolidation, emit the long+short name pair on a single row:

```sql
(SELECT LISTAGG(C.LM_CS_LONG_NM || '::' || C.LM_CS_SHRT_NM, '|')
          WITHIN GROUP (ORDER BY C.LM_CS_LONG_NM)
   FROM PS_LM_CATG_CI_TBL B
   JOIN PS_LM_CATG_TBL    C ON C.LM_CATG_ID = B.LM_CATG_ID
  WHERE B.LM_CI_ID = A.LM_CI_ID
    AND B.LM_CATG_ID NOT IN
        (1001,1002,1003,1006,1007,1008,1010,1014,
         1016,1017,1018,1019,1020,1021,1022,1023,
         1024,1025,1026))
```

Then `process.php` splits the column on `|` and each token on `::` to recover the dispatch logic. (This is an app-side change; pair it with the query swap.)

### 2.6 Drop SELECT DISTINCT

Once the cartesian-product joins (the K activity join, the four CI_TBL aliases) are gone and the LISTAGGs replace one-row-per-keyword/category fan-out, **SELECT DISTINCT is no longer needed**. Removing it is a meaningful performance win on large catalogs.

1. **Properties** link (top of the query editor).
2. Untick **Distinct**.
3. **View SQL** — confirm `DISTINCT` is gone from the SELECT.
4. **Run** — row count should equal the count of opted-in active courses. If you see duplicates, one of the joins is still fanning out — typically a category or learner-group join you haven't replaced yet.

---

## Phase 3 — Validate before swapping

Don't switch the sync source until V2 has cleared all of:

1. **Row count**: V2 row count == count of opted-in active courses from V1 after `process.php`'s in-app filter. (Count V1's intermediate CSV after Stage 1, not the raw V1 CSV.)
2. **`LM_CI_ID` set match**: export V1 intermediate and V2 directly, sort both by `LM_CI_ID`, diff. Zero diff is the bar.
3. **Keyword string match**: for a 20-course sample, compare V2's pre-aggregated `Keywords` column against V1's app-merged result. Order may differ (`ORDER BY` in LISTAGG fixes that), separators must match what `process.php` parses.
4. **Partner code match**: same 20-course sample, V2's partner expression vs V1's Keyword Type 1039 lookup.
5. **A spot-check of categories**: pick three courses with multiple categories and confirm the `long::short|long::short` format round-trips through `process.php`'s dispatch.
6. **Performance**: run V2 in the Query Manager **Run** tab, note the elapsed time. Compare against V1. The cleanup alone should be 2–5× faster; consolidation depends on LISTAGG cost on your DB.

If any of those fail, V1 stays the source of truth and you fix V2 before considering the swap.

---

## Phase 4 — Hand off to the app

Once V2 is verified:

1. Coordinate with whoever owns `sync/process.php`. The Stage 1 process needs to know:
   - The new CSV's exact column order and header names.
   - The new keywords column separator (`|`).
   - The new categories column format (`long::short|long::short`) if you went with 2.5.
2. Stage 1 changes are minimal: `mergeKeywords` is gone; `mergeCourses` becomes a single-pass loop because there's now one row per course.
3. The app-side cleanups identified in the prior analysis have **already shipped** in `sync/process.php`: course names pass through as plain text, the Learner Group whitelist no longer contains `Excluded Managers`, partner codes resolve via `resolvePartnerAlias()`, and dropped audiences now emit warnings. No further work needed here.
4. Update `docs/guides/data-sync.md` to reflect the new single-CSV flow.

---

## References

- **Quest Oracle Community — Master Query Manager: In-Depth Guide** — covers all seven tabs (Records, Query, Fields, Criteria, Having, Expressions, Run): [questoraclecommunity.org](https://questoraclecommunity.org/learn/blogs/query-manager-deep-dive-for-technical-and-functional-users/)
- **Oracle PeopleTools 8.58 — Creating New Queries** (with screenshots of every page): [docs.oracle.com](https://docs.oracle.com/cd/F30998_01/pt858pbr2/eng/pt/tpsq/task_CreatingNewQueries-c0750c.html)
- **Oracle PeopleTools 8.57 — Joining Records** (hierarchy, related, any-record, and left-outer with screenshots): [docs.oracle.com](https://docs.oracle.com/cd/F28299_01/pt857pbr3/eng/pt/tpsq/task_JoiningRecords-c0754e.html)
- **Oracle PeopleTools 8.52 — Defining Selection Criteria** (EXISTS subquery walkthrough, criteria pages): [docs.oracle.com](https://docs.oracle.com/cd/E25688_01/pt852pbr0/eng/psbooks/tpsq/htm/tpsq04.htm)
- **Oracle PeopleTools 8.53 — Working with Subqueries** (the canonical EXISTS / NOT EXISTS pattern): [docs.oracle.com](https://docs.oracle.com/cd/E41633_01/pt853pbh1/eng/pt/tpsq/task_WorkingwithSubqueries-c0754c.html)
- **PeopleSoft Tricks — Aggregate Data Into a Single Column** (the LISTAGG-as-Expression walkthrough used in Phase 2.3, with the dialog screenshot): [peoplesofttricks.com](https://peoplesofttricks.com/aggregate-data-into-a-single-column/)
- **Wisconsin SFS — Advanced PeopleSoft Query for Developers** (PDF, has screenshots of the Edit Criteria Properties / subquery editor): [wisconsin.edu](https://www.wisconsin.edu/sfs/download/reporting/query/RPT.1.02.04-%E2%80%93-Advanced-PeopleSoft-Query-for-Developers.pdf)
- **Northwestern HR — Expression Functions in Query Manager** (compact reference for `%CONCAT`, `%DATEIN`, etc.): [northwestern.edu](https://hr.northwestern.edu/documents/work-essentials/query-expressions-job-aid.pdf)

Local repo references:
- `sync/process.php` — Stage 1 (merge / filter)
- `sync/elm-course-sync.php` — Stage 2 (DB sync)
- `docs/guides/data-sync.md` — current end-to-end sync guide
