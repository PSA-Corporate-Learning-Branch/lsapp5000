# Building the consolidated ELM catalog query

Every block below is copy-paste-ready. Nothing needs adapting except one quoted word,
where it says so.

## First: try not to do this

Hand `docs/reference/elm-queries/catalog-consolidated-target.sql` to TES and ask them to
either create the query from SQL or wrap it in a **view** you can add as a single record.
Either is less work than the rest of this page, and a view can be version-controlled.

The rest of this page is for when that isn't available.

## What you're actually doing

Query Manager can't import SQL — `View SQL` is read-only output. The **one** box that
accepts SQL you type is on the **Expressions** tab.

**Expressions cannot contain a `FROM` clause.** Query Manager rejects them outright:

```
FROM clauses are not allowed in expressions (50,536)
```

So scalar subqueries are impossible as output columns — that rules out the obvious
approach of one correlated subquery per column, and it is why this page does not do that.

**What works instead: conditional aggregates over joined records.** Join each child table
once, then write an aggregate expression referencing the joined aliases. No `FROM`, so no
error, and Query Manager generates the `GROUP BY` itself — which is what collapses the
fan-out. The live query already relies on this for `COUNT(DISTINCT K.LM_ACT_CD)`.

Verified working in ELM on 2026-08-08:

```sql
MAX(CASE WHEN C.LM_CS_SHRT_NM = 'Topic' THEN C.LM_CS_LONG_NM END)
```

producing `GROUP BY A.LM_CI_ID, A.LM_CS_LONG_NM, A.LM_CS_DESCR, A.LM_CRSE_CODE`. Three of
those, one per short name, replace the entire category fan-out with three columns.

> **Watch for the LEFT-JOIN-becomes-INNER trap, because it recurs.** When you join an
> effective-dated record, Query Manager auto-adds `B.EFFDT = (SELECT MAX(...))` to the
> **WHERE** clause. Against a NULL from a left outer join that is UNKNOWN, so courses with
> no child row silently disappear and your left join is now an inner join. This is the same
> defect the live query has. It currently matches production behaviour, so it is not
> urgent — but know that it is happening rather than discovering it later.

Still unproven at the time of writing: whether `LISTAGG` is accepted as an aggregate
expression, and whether it needs `LISTAGG(DISTINCT ...)` (Oracle 19c+) to avoid repeating
keywords once a second one-to-many table is joined alongside categories.

---

# Part 0 — Four things that change, and one decision

Consolidating isn't purely mechanical: collapsing many rows into one forces choices the
old shape never had to make. Three of these are settled below; the fourth is yours.

**1. Courses with no category — YOUR DECISION.** Today they're excluded, by accident: the
live query `LEFT OUTER JOIN`s the category tables but then filters on them in `WHERE`,
and `NULL IN ('Topic',...)` is UNKNOWN, so those rows vanish. Step 3.4 reproduces that
exclusion. Skip 3.4 and those courses enter the feed for the first time. Either is
defensible — just decide on purpose rather than by default.

**2. Categories currently being dropped will reappear.** The live query has
`B.EFFDT = (SELECT MAX(Q.EFFDT) FROM PS_LM_CI_TBL Q ...)`, which compares a *category
assignment's* effective date against the *course item's* — two unrelated tables. Any
category assigned on a different date than the course was last effective-dated is
silently discarded today. This rebuild doesn't reproduce that, so expect categories to
come back. Confirm it looks like recovery, not corruption.

**3. Five courses may change partner.** 301 courses have one Type-1039 keyword; 5 have
two. Today PHP keeps whichever came last in the CSV; step 2.6 uses `MIN()`, the
alphabetically first. Check those five by hand.

**4. Every course will report a changed `keywords` field, once.** The value is stored
verbatim and also used for change detection (`course_sync_service.php:340`). Today's order
is CSV row order; `LISTAGG` sorts alphabetically. So the first sync after switching
produces one big diff and a wave of audit rows. Harmless — but alarming if you're not
expecting it.

---

# Part 1 — Start from an empty query

**Do not clone the existing query.** The target uses one record and four plain fields;
everything else is a pasted expression. Cloning means deleting a dozen records, fields and
criteria first, which is more work and more chances to leave something behind. Build fresh.

> **Where things live, because the tab names mislead.** The **Records** tab is a
> *search-and-add* screen — "Search By Record Name … begins with" is how you put a record
> *into* the query. The records your query already contains are listed on the **Query**
> tab, each with its alias and its field checkboxes. If you ever do need to remove a
> record, that's where.

1. **New Query** (link at the bottom of the Query Manager screen).
2. **Records** tab → **Search By** `Record Name` begins with `LM_CI_TBL` → **Search** →
   click **Add Record** on `LM_CI_TBL`.
3. `LM_CI_TBL` is effective-dated, so Query Manager will offer effective-date handling.
   Take the default (**Effective Date** = `First`/`Current`, whichever it defaults to) —
   it generates the `A.EFFDT = (SELECT MAX(...))` subquery for you, which is exactly what
   the live query has. Check **View SQL** to confirm it appeared.
4. You should land on the **Query** tab with `A = LM_CI_TBL` and a long list of field
   checkboxes. Tick exactly these four:
   `LM_CRSE_CODE`, `LM_CS_LONG_NM`, `LM_CS_DESCR`, `LM_CI_ID`.
5. **Criteria** tab → **Add Criteria**, twice:
   - `A.LM_CI_STATUS` `equal to` Constant `10`
   - `A.LM_CS_LONG_NM` `not like` Constant `Test%`
6. **Properties** → confirm **Distinct** is unticked. (A new query defaults to unticked;
   just make sure.)
7. **Save As** → a new name, Public, same folder as the existing queries. Query Manager
   won't let you overwrite an existing query via Save As, so if the name you wanted is
   taken by an earlier attempt, just increment it.

> **Housekeeping, and it matters more than it sounds.** Abandoned attempts stay in ELM as
> public queries forever, and the next person can't tell a draft from the real thing —
> that's exactly how the pre-existing decoy catalog query came to waste an afternoon.
> When this is finished: delete the abandoned drafts, and record the surviving name in
> `docs/reference/elm-queries/README.md`.
>
> **Built so far:** `GBC_LEARNINGHUB_SYNC4` (2026-08-08). Abandoned: `GBC_LEARNINGHUB_SYNC3`.

**Checkpoint.** `View SQL` should be ~10 lines: four columns, one table, the max-effdt
subquery, and your two criteria. **Run** it — thousands of rows is correct at this stage;
the filters arrive in Part 3.

---

# Part 2 — The ten output columns

For every block in this part:

> **Expressions** tab → **Add Expression** → set **Expression Type** and **Length** as
> given → paste the block into **Expression Text** → tick **Use as Field** →
> leave **Aggregate Function** UNCHECKED → OK.

**The unchecked `Aggregate Function` box is the one that matters.** Tick it by mistake and
you get either a `GROUP BY` error or silently duplicated rows.

### 2.1 Delivery Method — Character, length 100

```sql
(SELECT MIN(F2.LM_DM_LONG_NM)
   FROM PS_LM_DMTHD_TBL E2, PS_LM_DMTH_TYP_TBL F2
  WHERE E2.LM_CI_ID = A.LM_CI_ID
    AND F2.LM_DMTHD_TYPE_ID = E2.LM_DMTHD_TYPE_ID)
```

### 2.2 Learner Group — Character, length 100

```sql
(SELECT MIN(I2.LM_LRNR_GRP_DESCR)
   FROM PS_LM_CI_SEC_TBL H2, PS_LM_LRNR_GROUPS I2
  WHERE H2.LM_CI_ID = A.LM_CI_ID
    AND I2.LM_LRNR_GROUP_ID = H2.LM_LRNR_GROUP_ID
    AND I2.LM_LRNR_GRP_DESCR IN ('All Government of British Columbia Learners','Ministries - All'))
```

### 2.3 Available Classes — Number

```sql
(SELECT COUNT(DISTINCT K2.LM_ACT_CD)
   FROM PS_LM_ACT K2
  WHERE K2.LM_CI_ID = A.LM_CI_ID)
```

### 2.4 Link to ELM Search — Long Character, length 500

```sql
CONCAT(CONCAT(CONCAT(CONCAT('https://learning.gov.bc.ca/psc/CHIPSPLM_6/EMPLOYEE/ELM/c/LM_OD_EMPLOYEE_FL.LM_FND_LRN_FL.GBL?Page=LM_FND_LRN_RSLT_FL&Action=U&KWRD=',CHR(34)), A.LM_CRSE_CODE),'-'),CHR(34))
```

### 2.5 Course Last Modified — Character, length 40

```sql
TO_CHAR(CAST((A.LM_ROW_MAINT_DTTM) AS TIMESTAMP),'YYYY-MM-DD-HH24.MI.SS.FF')
```

### 2.6 Course Owner Org, i.e. the partner key — Character, length 100

```sql
(SELECT MIN(NK.LM_KWRD)
   FROM PS_LM_KWRD_CI_TBL KC, PS_LM_KWRD_TBL NK
  WHERE KC.LM_CI_ID        = A.LM_CI_ID
    AND NK.LM_KWRD_TYPE_ID = KC.LM_KWRD_TYPE_ID
    AND NK.LM_KWRD_ID      = KC.LM_KWRD_ID
    AND KC.LM_KWRD_TYPE_ID = 1039)
```

### 2.7 Keywords — Long Character, length 4000

```sql
(SELECT LISTAGG(NK.LM_KWRD, ', ') WITHIN GROUP (ORDER BY NK.LM_KWRD)
   FROM PS_LM_KWRD_CI_TBL KC, PS_LM_KWRD_TBL NK
  WHERE KC.LM_CI_ID        = A.LM_CI_ID
    AND NK.LM_KWRD_TYPE_ID = KC.LM_KWRD_TYPE_ID
    AND NK.LM_KWRD_ID      = KC.LM_KWRD_ID)
```

If Query Manager rejects `LISTAGG`, stop — there's no wizard workaround. Ask TES for a
view, or the second query has to stay.

### 2.8 / 2.9 / 2.10 Topic, Group, Audience — Character, length 100

Paste this **three times** as three separate expressions. Change **only** the quoted word
on the `LM_CS_SHRT_NM` line: `'Topic'`, then `'Group'`, then `'Audience'`.

```sql
(SELECT MAX(C2.LM_CS_LONG_NM)
   FROM PS_LM_CATG_CI_TBL B2, PS_LM_CATG_TBL C2
  WHERE B2.LM_CI_ID   = A.LM_CI_ID
    AND C2.LM_CATG_ID = B2.LM_CATG_ID
    AND C2.LM_CS_SHRT_NM = 'Topic'
    AND B2.LM_CATG_ID NOT IN (1001,1002,1003,1006,1007,1008,1010,1014,1016,1017,1018,1019,1020,1021,1022,1023,1024,1025,1026))
```

**Checkpoint.** **Run**. Still too many rows, but every column should be populated and
each course code should appear **exactly once**. A repeated code means an expression got
`Aggregate Function` ticked, or the Query tab has more than the one record `A`.

---

# Part 3 — The four filters

For every block in this part:

> **Criteria** tab → **Add Criteria** →
> **Expression 1 Type** = `Expression` → paste the block into its text box →
> **Condition Type** = `greater than` →
> **Expression 2 Type** = `Constant`, value `0` → OK.

The `> 0` is doing an `EXISTS`'s job. That's why you never touch **Define/Edit Subquery**,
and why there's no `AND`/`OR` grouping to get wrong.

### 3.1 Learner group must be one of the two allowed

```sql
(SELECT COUNT(*)
   FROM PS_LM_CI_SEC_TBL H3, PS_LM_LRNR_GROUPS I3
  WHERE H3.LM_CI_ID = A.LM_CI_ID
    AND I3.LM_LRNR_GROUP_ID = H3.LM_LRNR_GROUP_ID
    AND I3.LM_LRNR_GRP_DESCR IN ('All Government of British Columbia Learners','Ministries - All'))
```

### 3.2 Course must have an active offering

The fiddly one in the original — three OR'd branches. Adding the counts and testing `> 0`
gives the same answer as OR'ing them, in one paste.

```sql
((SELECT COUNT(*)
    FROM PS_LM_ACT K3, PS_LM_DMTHD_TBL E3
   WHERE K3.LM_CI_ID = A.LM_CI_ID
     AND E3.LM_CI_ID = A.LM_CI_ID
     AND K3.LM_DMTHD_TYPE_ID = E3.LM_DMTHD_TYPE_ID
     AND ((K3.LM_ACT_STATUS = '1' AND E3.LM_DMTHD_TYPE_ID IN (1016,1019,1020))
       OR (E3.LM_DMTHD_TYPE_ID <> 1016 AND K3.LM_ACT_STATUS = '1' AND K3.LM_START_DT > SYSDATE)))
 + (SELECT COUNT(*)
      FROM PS_LM_DMTHD_TBL O, PS_LM_ACT P
     WHERE O.LM_CI_ID = A.LM_CI_ID
       AND O.EFFDT = (SELECT MAX(O_ED.EFFDT)
                        FROM PS_LM_DMTHD_TBL O_ED
                       WHERE O_ED.LM_DMTHD_TYPE_ID = O.LM_DMTHD_TYPE_ID
                         AND O_ED.LM_CI_ID         = O.LM_CI_ID
                         AND O_ED.LM_DMTHD_ID      = O.LM_DMTHD_ID
                         AND O_ED.EFFDT           <= SYSDATE)
       AND P.LM_DMTHD_TYPE_ID = O.LM_DMTHD_TYPE_ID
       AND P.LM_CI_ID         = O.LM_CI_ID
       AND P.LM_DMTHD_ID      = O.LM_DMTHD_ID
       AND O.LM_DMTHD_TYPE_ID IN (1,2,3,4,5,1017,1019)
       AND P.LM_ACT_STATUS    = '1'
       AND P.LM_END_DT IS NULL))
```

### 3.3 Course must be opted in (Type-1039 partner keyword)

Currently this lives in PHP as `if ($partnerKey === '') continue;`. Moving it here means
opted-out courses never leave ELM at all.

```sql
(SELECT COUNT(*)
   FROM PS_LM_KWRD_CI_TBL KC3
  WHERE KC3.LM_CI_ID        = A.LM_CI_ID
    AND KC3.LM_KWRD_TYPE_ID = 1039)
```

### 3.4 Course must have a usable category — OPTIONAL, decide first

Reproduces today's behaviour, where courses with no Topic/Group/Audience category are
silently excluded. **Skip this step** if you'd rather let them through — that changes what
the feed contains, so make it a deliberate choice — see Part 0.

```sql
(SELECT COUNT(*)
   FROM PS_LM_CATG_CI_TBL B4, PS_LM_CATG_TBL C4
  WHERE B4.LM_CI_ID   = A.LM_CI_ID
    AND C4.LM_CATG_ID = B4.LM_CATG_ID
    AND C4.LM_CS_SHRT_NM IN ('Topic','Group','Audience')
    AND B4.LM_CATG_ID NOT IN (1001,1002,1003,1006,1007,1008,1010,1014,1016,1017,1018,1019,1020,1021,1022,1023,1024,1025,1026))
```

---

# Part 4 — Check it

**Fields** tab → drag the columns into this order. Irrelevant to the JSON API, but it
keeps the CSV export aligned with the current pipeline.

```
Course Code, Course Name, Course Description, Delivery Method, Learner Group,
Available Classes, Link to ELM Search, Course Last Modified, Course Owner Org,
Course ID, Keywords, Group, Audience, Topic
```

**Run**, then check:

| Check | Expected |
|---|---|
| Row count | **208** — not 591, not 2590 |
| Duplicate course codes | none |
| `Keywords` | a comma-separated list, not a single keyword |
| `Topic` / `Group` / `Audience` | populated on most rows, blank on some |
| Elapsed time | should beat the current query; if far worse, flag it before switching |

Wrong row count, in order of likelihood:

- **~591** — a second record crept onto the **Query** tab, re-fanning the rows.
- **thousands** — a Part 3 filter didn't save. Confirm all four are on the Criteria tab.
- **~100 or fewer** — a `> 0` was entered as `= 0`, or 3.4 is on when you meant to skip it.

Then hand-check the two cases where collapsing to one row had to make a choice: the
**3 courses with two delivery methods** and the **5 courses with two Type-1039 keywords**.

> **`View SQL` won't match `catalog-consolidated-target.sql` verbatim, and that's fine.**
> That file uses `EXISTS`; you built `COUNT(*) > 0`. Same semantics, different text. Query
> Manager also renames aliases and reformats. Compare behaviour — row counts and
> spot-checks — not text.

---

# Part 5 — Validate before switching the sync over

The row count and spot-checks above tell you the query is *plausible*. They don't tell you
it's *right*. Before anything points at this query, clear all of these:

1. **Course set.** Export the new query and the current pipeline's intermediate CSV, and
   diff the `Course ID` (`LM_CI_ID`) sets. Any course present in one and not the other must
   be explained by a decision in Part 0 — not shrugged at.
2. **Keyword strings.** For 20 courses, compare the new `Keywords` column against what the
   current pipeline produces. Contents must match; order will differ (Part 0, item 4).
3. **Partner keys.** Same 20 courses, plus specifically the 5 with two Type-1039 keywords.
4. **Categories.** Pick courses with all three of Topic/Group/Audience and confirm each
   lands in the right column. Then look at courses that gained a category relative to
   today — those are Part 0 item 2, and you want to satisfy yourself the recovered value
   is correct rather than stale.
5. **Timing.** Note the elapsed time against the current query. Faster is expected; much
   slower means the `COUNT(*) > 0` filters aren't being optimised and want revisiting.

Steps 1–4 are mechanical comparison work and are much better scripted than eyeballed — the
two current CSVs are already on disk to compare against. Worth doing before the switch,
not after.

Until every item passes, the current queries stay the source of truth.
