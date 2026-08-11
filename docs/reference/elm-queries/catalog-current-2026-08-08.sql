-- ELM catalog query -- LIVE definition. Verbatim `View SQL` from PeopleSoft
-- Query Manager, captured 2026-08-08. This is the one that feeds the sync.
-- NOTE: a second, much older catalog query also exists in ELM. Tell them apart by
-- this one's `C.LM_CS_SHRT_NM IN ('Topic','Group','Audience')` clause; the old one
-- lacks it. Do not edit the old one.
--
-- The SQL below is VERBATIM. Keep it that way so the next capture diffs cleanly;
-- all analysis lives in this header.
--
-- Observed output, from the 2026-07-23 CSV export:
--   591 rows -> 208 distinct course codes (2.84x fan-out)
--   every row's Short Name is Topic (220), Audience (196) or Group (175) -- no others
--   keywords query: 2590 rows -> 399 distinct course codes (6.49x)
--
-- ===========================================================================
-- DIFFERENCES FROM THAT OLDER QUERY -- exactly three
-- ===========================================================================
--   1. E.LM_DMTHD_TYPE_ID IN (1016,1019,1020)   <- 1020 added
--   2. AND C.LM_CS_SHRT_NM IN ('Topic','Group','Audience')          <- NEW
--   3. AND B.EFFDT = (SELECT MAX(Q.EFFDT) FROM PS_LM_CI_TBL Q ...)  <- NEW
--
-- ===========================================================================
-- FINDING 1: the app's category-accumulation code is unreachable
-- ===========================================================================
-- Clause 2 restricts categories to those three short names, and the CSV confirms
-- no other value ever appears. sync/process.php:248 switches on Short Name with
-- cases Audience / Group / Topic and a `default:` branch that accumulates into
-- $categories. That default branch CANNOT be reached. Therefore:
--
--   * $categories is always '' (process.php:272)
--   * it is written to intermediate column 5, "Category" (buildCourseArray)
--   * nothing reads it -- 'Category' appears at process.php:33 (header) and :244
--     (reading ELM's own column) and NOWHERE in course_sync_service.php
--
-- So the intermediate CSV carries a permanently-empty column. Any scheme that
-- aggregates `long::short` pairs for the app to re-split, in order to preserve the
-- Short Name dispatch, is solving a problem that cannot occur.
--
-- The consolidation is therefore simpler than any long::short scheme: emit three
-- scalar columns (Topic, Group, Audience) instead of one row per category. That
-- alone turns 591 rows into 208, one per course, with no app-side splitting.
--
-- Note on faithfully reproducing current behaviour: for Group and Topic the app
-- keeps only the LAST value seen (process.php:259,262) and rows arrive ordered by
-- category long name (ORDER BY 5), so MAX(C.LM_CS_LONG_NM) reproduces it exactly.
-- Audience is different -- the app validates against a hardcoded list and warns on
-- anything else (:252-256), so keep supplying the raw value and leave that
-- validation in PHP, or the warning disappears.
--
-- ===========================================================================
-- FINDING 2: clause 3 is a bug -- it compares EFFDT across two tables
-- ===========================================================================
--   AND B.EFFDT = (SELECT MAX(Q.EFFDT) FROM PS_LM_CI_TBL Q WHERE B.LM_CI_ID = Q.LM_CI_ID)
--
-- B is PS_LM_CATG_CI_TBL (category assignment). Q is PS_LM_CI_TBL (the course
-- item). Those tables have independent effective dates, so this keeps a category
-- row only when its EFFDT happens to equal the course's latest EFFDT. Whenever a
-- category was assigned on a different date than the course row was last
-- effective-dated, the category is silently dropped. A correlated MAX over
-- PS_LM_CATG_CI_TBL itself is almost certainly what was intended.
--
-- ===========================================================================
-- FINDING 3: clauses 2 and 3 quietly convert the LEFT JOINs into INNER joins
-- ===========================================================================
-- B and C are LEFT OUTER JOINed, so a course with no categories yields NULLs for
-- them. But NULL IN ('Topic',...) and NULL = (subquery) both evaluate to UNKNOWN,
-- so those rows are filtered out. Any course with no category rows -- or whose
-- only category rows fail Finding 2's EFFDT test -- disappears from the feed
-- entirely. Consistent with the catalog carrying 208 courses while the keywords
-- query sees 399, though that gap has other causes too (the active-offering and
-- learner-group filters).
--
-- ===========================================================================
-- OTHER THINGS WORTH KNOWING ABOUT THIS QUERY
-- ===========================================================================
-- * PS_LM_CI_TBL J is unused: no field, no real filter. It is the only one of the
--   four LM_CI_TBL aliases with no child table joined to it -- that is how to spot
--   it on the Records tab without reading SQL. Safe to delete.
-- * K.LM_DMTHD_TYPE_ID = E.LM_DMTHD_TYPE_ID cross-links the activity join to the
--   D/E/F group. Any collapse of D into A must preserve it or the active-offering
--   filter silently changes.
-- * ORDER BY sorts on column 13, which IS the ministry CASE. Deleting that column
--   must also fix the sort, or it moves to the ELM search link.
-- * I.LM_LRNR_GRP_DESCR NOT IN ('LC Admin','Testers') is dead -- the IN list two
--   lines above already restricts the column to two values.
-- * The excluded-categories NOT IN correlates on the OUTER B.LM_CATG_ID, making L
--   and M inert. It is a per-ROW filter ("drop this row if its category is
--   excluded"), NOT a per-course one. Rewriting it as NOT EXISTS would drop the
--   whole COURSE if it has any excluded category -- a silent behaviour change.
--   Exclude per-value inside the category subqueries instead.
-- * Columns the app never reads: K.LM_DURN_DAYS / HRS / MINS (zero references
--   anywhere) and the ministry CASE (process.php:312 fills that slot from Keyword
--   Type 1039 instead). COUNT(DISTINCT K.LM_ACT_CD) is read at process.php:309
--   into the intermediate but never read out of it -- removing it needs a paired
--   app change.

SELECT DISTINCT A.LM_CRSE_CODE, A.LM_CS_LONG_NM, A.LM_CS_DESCR, F.LM_DM_LONG_NM, C.LM_CS_LONG_NM, I.LM_LRNR_GRP_DESCR, K.LM_DURN_DAYS, K.LM_DURN_HRS, K.LM_DURN_MINS, COUNT(DISTINCT  K.LM_ACT_CD), A.LM_CI_ID, TO_CHAR(CAST((A.LM_ROW_MAINT_DTTM) AS TIMESTAMP),'YYYY-MM-DD-HH24.MI.SS.FF'), CASE
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 00 THEN 'Learning Centre'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 01 THEN 'Public Service Agency'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 02 THEN 'Attorney General'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 03 THEN 'Agriculture'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 04 THEN 'Advanced Education'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 05 THEN 'Children & Family Devt'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 06 THEN 'Citizens Serv/MTICS'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 07 THEN 'CSNR'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 08 THEN 'Education'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 09 THEN 'Energy & Mines'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 10 THEN 'Environment'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 11 THEN 'Finance'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 12 THEN 'Forests, Lands, NRORD'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 13 THEN 'Health'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 14 THEN 'Indigenous Relations'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 15 THEN 'Jobs, Eco Recov/JEDC'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 16 THEN 'Labour'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 17 THEN 'Municipal Affairs'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 18 THEN 'Mental Health'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 19 THEN 'Public Safety Sol Gen'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 20 THEN 'Social Development'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 21 THEN 'Tourism, Arts, Culture'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 22 THEN 'Transportation'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 23 THEN 'Telus'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 24 THEN 'Office of the Premier'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 25 THEN 'Small Bus Red Tape'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 26 THEN 'GCPE'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 27 THEN 'CLBC'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 28 THEN 'OMBD'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 29 THEN 'FSA'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 30 THEN 'LWRS'
    ELSE 'Unknown'
END, CONCAT(CONCAT(CONCAT(CONCAT('https://learning.gov.bc.ca/psc/CHIPSPLM_6/EMPLOYEE/ELM/c/LM_OD_EMPLOYEE_FL.LM_FND_LRN_FL.GBL?Page=LM_FND_LRN_RSLT_FL&Action=U&KWRD=',CHR(34)), A.LM_CRSE_CODE),'-'),CHR(34)), C.LM_CS_SHRT_NM
  FROM (((PS_LM_CI_TBL A LEFT OUTER JOIN  PS_LM_CATG_CI_TBL B ON  A.LM_CI_ID = B.LM_CI_ID ) LEFT OUTER JOIN  PS_LM_CATG_TBL C ON  B.LM_CATG_ID = C.LM_CATG_ID ) LEFT OUTER JOIN  PS_LM_ACT K ON  A.LM_CI_ID = K.LM_CI_ID ), ((PS_LM_CI_TBL D LEFT OUTER JOIN  PS_LM_DMTHD_TBL E ON  D.LM_CI_ID = E.LM_CI_ID ) LEFT OUTER JOIN  PS_LM_DMTH_TYP_TBL F ON  E.LM_DMTHD_TYPE_ID = F.LM_DMTHD_TYPE_ID ), ((PS_LM_CI_TBL G LEFT OUTER JOIN  PS_LM_CI_SEC_TBL H ON  G.LM_CI_ID = H.LM_CI_ID ) LEFT OUTER JOIN  PS_LM_LRNR_GROUPS I ON  H.LM_LRNR_GROUP_ID = I.LM_LRNR_GROUP_ID ), PS_LM_CI_TBL J
  WHERE ( A.LM_CI_ID = D.LM_CI_ID
     AND A.LM_CI_ID = G.LM_CI_ID
     AND A.LM_CI_ID = J.LM_CI_ID
     AND K.LM_DMTHD_TYPE_ID = E.LM_DMTHD_TYPE_ID
     AND A.EFFDT =
        (SELECT MAX(A_ED.EFFDT) FROM PS_LM_CI_TBL A_ED
        WHERE A.LM_CI_ID = A_ED.LM_CI_ID
          AND A_ED.EFFDT <= SYSDATE)
     AND D.EFFDT =
        (SELECT MAX(D_ED.EFFDT) FROM PS_LM_CI_TBL D_ED
        WHERE D.LM_CI_ID = D_ED.LM_CI_ID
          AND D_ED.EFFDT <= SYSDATE)
     AND G.EFFDT =
        (SELECT MAX(G_ED.EFFDT) FROM PS_LM_CI_TBL G_ED
        WHERE G.LM_CI_ID = G_ED.LM_CI_ID
          AND G_ED.EFFDT <= SYSDATE)
     AND J.EFFDT =
        (SELECT MAX(J_ED.EFFDT) FROM PS_LM_CI_TBL J_ED
        WHERE J.LM_CI_ID = J_ED.LM_CI_ID
          AND J_ED.EFFDT <= SYSDATE)
     AND I.LM_LRNR_GRP_DESCR IN ('All Government of British Columbia Learners','Ministries - All')
     AND A.LM_CI_STATUS = '10'
     AND A.LM_CS_LONG_NM NOT LIKE 'Test%'
     AND I.LM_LRNR_GRP_DESCR NOT IN ('LC Admin','Testers')
     AND (( K.LM_ACT_STATUS = '1'
     AND E.LM_DMTHD_TYPE_ID IN (1016,1019,1020))
     OR ( E.LM_DMTHD_TYPE_ID <> 1016
     AND K.LM_ACT_STATUS IN ('1')
     AND K.LM_START_DT > sysdate)
     OR ( A.LM_CI_ID IN (SELECT N.LM_CI_ID
  FROM PS_LM_CI_TBL N, PS_LM_DMTHD_TBL O, PS_LM_ACT P
  WHERE N.LM_CI_ID = O.LM_CI_ID
     AND O.EFFDT =
        (SELECT MAX(O_ED.EFFDT) FROM PS_LM_DMTHD_TBL O_ED
        WHERE O.LM_DMTHD_TYPE_ID = O_ED.LM_DMTHD_TYPE_ID
          AND O.LM_CI_ID = O_ED.LM_CI_ID
          AND O.LM_DMTHD_ID = O_ED.LM_DMTHD_ID
          AND O_ED.EFFDT <= SYSDATE)
     AND O.LM_DMTHD_TYPE_ID = P.LM_DMTHD_TYPE_ID
     AND O.LM_CI_ID = P.LM_CI_ID
     AND O.LM_DMTHD_ID = P.LM_DMTHD_ID
     AND N.LM_CI_ID = P.LM_CI_ID
     AND O.LM_DMTHD_TYPE_ID IN (1,2,3,4,5,1017,1019)
     AND P.LM_ACT_STATUS = '1'
     AND P.LM_END_DT IS NULL)))
     AND A.LM_CI_ID NOT IN (SELECT DISTINCT L.LM_CI_ID
  FROM PS_LM_CI_TBL L, PS_LM_CATG_CI_TBL M
  WHERE L.LM_CI_ID = M.LM_CI_ID
     AND B.LM_CATG_ID IN (1001,1002,1003,1006,1007,1008,1010,1014,1016,1017,1018,1019,1020,1021,1022,1023,1024,1025,1026))
     AND C.LM_CS_SHRT_NM IN ('Topic','Group','Audience')
     AND B.EFFDT = (SELECT MAX( Q.EFFDT)
  FROM PS_LM_CI_TBL Q
  WHERE B.LM_CI_ID = Q.LM_CI_ID))
  GROUP BY  A.LM_CRSE_CODE,  A.LM_CS_LONG_NM,  A.LM_CS_DESCR,  F.LM_DM_LONG_NM,  C.LM_CS_LONG_NM,  I.LM_LRNR_GRP_DESCR,  K.LM_DURN_DAYS,  K.LM_DURN_HRS,  K.LM_DURN_MINS,  A.LM_CI_ID,  A.LM_ROW_MAINT_DTTM,  CASE
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 00 THEN 'Learning Centre'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 01 THEN 'Public Service Agency'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 02 THEN 'Attorney General'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 03 THEN 'Agriculture'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 04 THEN 'Advanced Education'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 05 THEN 'Children & Family Devt'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 06 THEN 'Citizens Serv/MTICS'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 07 THEN 'CSNR'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 08 THEN 'Education'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 09 THEN 'Energy & Mines'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 10 THEN 'Environment'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 11 THEN 'Finance'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 12 THEN 'Forests, Lands, NRORD'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 13 THEN 'Health'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 14 THEN 'Indigenous Relations'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 15 THEN 'Jobs, Eco Recov/JEDC'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 16 THEN 'Labour'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 17 THEN 'Municipal Affairs'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 18 THEN 'Mental Health'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 19 THEN 'Public Safety Sol Gen'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 20 THEN 'Social Development'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 21 THEN 'Tourism, Arts, Culture'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 22 THEN 'Transportation'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 23 THEN 'Telus'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 24 THEN 'Office of the Premier'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 25 THEN 'Small Bus Red Tape'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 26 THEN 'GCPE'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 27 THEN 'CLBC'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 28 THEN 'OMBD'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 29 THEN 'FSA'
     WHEN SUBSTR( A.LM_LRQ_THRESHOLD, 2, 2) = 30 THEN 'LWRS'
    ELSE 'Unknown'
END,  CONCAT(CONCAT(CONCAT(CONCAT('https://learning.gov.bc.ca/psc/CHIPSPLM_6/EMPLOYEE/ELM/c/LM_OD_EMPLOYEE_FL.LM_FND_LRN_FL.GBL?Page=LM_FND_LRN_RSLT_FL&Action=U&KWRD=',CHR(34)), A.LM_CRSE_CODE),'-'),CHR(34)),  C.LM_CS_SHRT_NM
  ORDER BY 2, 1, 4, 5, 13
