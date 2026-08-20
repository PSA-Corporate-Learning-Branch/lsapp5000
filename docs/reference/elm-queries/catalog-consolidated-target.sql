-- ============================================================================
-- TARGET: one consolidated ELM catalog query. PROPOSAL, not yet built or run.
-- ============================================================================
-- Replaces BOTH current queries (catalog-current-2026-08-08.sql and the keywords
-- query, GBC_ATWORK_CATALOG_KEYWORDS) with a single query returning ONE ROW PER COURSE.
--
-- Expected shape: 208 rows instead of 591 + 2590. No SELECT DISTINCT, no GROUP BY,
-- no fan-out to collapse, and sync/process.php's mergeKeywords/mergeCourses become
-- a straight per-row mapping.
--
-- ---------------------------------------------------------------------------
-- DESIGN: every multi-valued thing is a scalar subquery
-- ---------------------------------------------------------------------------
-- The base FROM is PS_LM_CI_TBL A and nothing else. Filters that used joins are
-- EXISTS; display columns that used joins are scalar subqueries. One row per
-- course is therefore guaranteed by construction rather than papered over with
-- DISTINCT, and the four-way cartesian product disappears.
--
-- The output column order below matches the existing 15-column intermediate CSV
-- (sync/process.php:33) with "Category" omitted -- see note 1 below -- so Stage 2
-- (course_sync_service.php) needs NO changes at all.
--
-- ---------------------------------------------------------------------------
-- !! UNVERIFIED: the keyword table names !!
-- ---------------------------------------------------------------------------
-- PS_LM_KWRD_CI_TBL / PS_LM_KWRD_TBL / LM_KWRD / LM_KWRD_ID / LM_KWRD_TYPE_ID are
-- INFERRED, not read from real SQL -- we have never captured the keywords query's
-- View SQL. Every category and course table below IS verified against the live
-- catalog query. Get the keywords query's View SQL and
-- correct the three keyword subqueries before trusting this.
--
-- The category tables/columns ARE verified: PS_LM_CATG_CI_TBL B, PS_LM_CATG_TBL C,
-- LM_CS_SHRT_NM, LM_CS_LONG_NM, LM_CATG_ID.
--
-- ---------------------------------------------------------------------------
-- WHAT CHANGES -- read these before building; note 2 needs a decision
-- ---------------------------------------------------------------------------
-- 1.  "Category" column dropped. It is always '' today: the live query restricts
--     categories to Topic/Group/Audience, which makes process.php:264's `default:`
--     branch unreachable, so $categories never accumulates. Nothing reads the
--     column. Keep emitting '' from PHP if you want the intermediate byte-identical.
--
-- 2.  Courses with NO categories. Today they are EXCLUDED, as an accident: B and C
--     are LEFT OUTER JOINed but `C.LM_CS_SHRT_NM IN (...)` and the B.EFFDT clause
--     both evaluate UNKNOWN against NULLs, silently making those joins INNER. The
--     final EXISTS below reproduces that exclusion. DELETE IT if you would rather
--     fix the accident -- but that admits courses the feed has never carried.
--
-- 3.  The B.EFFDT bug is NOT reproduced. The live query has
--       AND B.EFFDT = (SELECT MAX(Q.EFFDT) FROM PS_LM_CI_TBL Q WHERE B.LM_CI_ID = Q.LM_CI_ID)
--     which compares a CATEGORY ASSIGNMENT's effective date against the COURSE
--     ITEM's latest effective date -- two unrelated tables. It silently drops
--     categories whose assignment date differs from the course's. Omitting it means
--     categories currently missing will reappear. EXPECT a category diff when
--     validating, and confirm it is recovery, not corruption.
--
-- 4.  Partner key for courses with two Type-1039 keywords. 5 courses have two (301
--     have one). Today process.php:165 keeps the LAST one in keywords-CSV row order;
--     MIN() below picks the alphabetically first. Those 5 could change partner.
--     Check them by hand before switching.
--
-- 5.  Keyword string ordering, and this one has a visible consequence. The value is
--     stored verbatim (course_sync_service.php:379) AND compared for change
--     detection (:340). Today it is keywords-CSV row order joined with ', ';
--     LISTAGG below sorts alphabetically. Different order = every course reports a
--     changed `keywords` field on the first run after the switch, producing one
--     large spurious diff and a wave of audit rows. Harmless but alarming if
--     unexpected. Note also 8 duplicate (course, keyword) pairs exist and today's
--     string keeps them (process.php:167 appends unconditionally), so LISTAGG is
--     deliberately NOT DISTINCT here.
--
-- ---------------------------------------------------------------------------
-- FIDELITY NOTES on the collapses
-- ---------------------------------------------------------------------------
-- * Delivery Method -> MIN(). 3 of 208 courses have two delivery methods. Today the
--   app keeps $courseEntries[0] (process.php:209) and rows arrive ORDER BY 2,1,4,...
--   where column 4 IS the delivery-method long name -- so first-row-wins is the
--   alphabetically first, which MIN() reproduces exactly.
-- * Learner Group -> MIN() over the allowed list. All 208 courses have exactly one,
--   so this is a no-op today; MIN() just guarantees it stays one row if that changes.
-- * Group / Topic -> MAX(). The app keeps "only the last value" (:259, :262) and rows
--   arrive ordered by category long name (ORDER BY 5), so last-wins == MAX().
-- * Audience -> MAX(), and leave PHP's validation alone. process.php:252-256 accepts
--   only four known values and records a warning otherwise; pushing that list into
--   SQL would delete the warning. Keep supplying the raw value.
-- * Available Classes retained purely so the intermediate contract is unchanged. It
--   is read at process.php:309 and never read out of the intermediate by Stage 2, so
--   it can be dropped later in a paired app change.
-- * E (PS_LM_DMTHD_TBL) has no EFFDT filter in the live query either. Mirrored here,
--   deliberately. It may be a latent bug; not fixing it in the same change.
-- ============================================================================

SELECT
  /* 1 Course Code         */ A.LM_CRSE_CODE
  /* 2 Course Name         */ , A.LM_CS_LONG_NM
  /* 3 Course Description  */ , A.LM_CS_DESCR
  /* 4 Delivery Method     */ , (SELECT MIN(F2.LM_DM_LONG_NM)
                                   FROM PS_LM_DMTHD_TBL E2, PS_LM_DMTH_TYP_TBL F2
                                  WHERE E2.LM_CI_ID = A.LM_CI_ID
                                    AND F2.LM_DMTHD_TYPE_ID = E2.LM_DMTHD_TYPE_ID)
  /* 5 Learner Group       */ , (SELECT MIN(I2.LM_LRNR_GRP_DESCR)
                                   FROM PS_LM_CI_SEC_TBL H2, PS_LM_LRNR_GROUPS I2
                                  WHERE H2.LM_CI_ID = A.LM_CI_ID
                                    AND I2.LM_LRNR_GROUP_ID = H2.LM_LRNR_GROUP_ID
                                    AND I2.LM_LRNR_GRP_DESCR IN ('All Government of British Columbia Learners','Ministries - All'))
  /* 6 Available Classes   */ , (SELECT COUNT(DISTINCT K2.LM_ACT_CD)
                                   FROM PS_LM_ACT K2
                                  WHERE K2.LM_CI_ID = A.LM_CI_ID)
  /* 7 Link to ELM Search  */ , CONCAT(CONCAT(CONCAT(CONCAT('https://learning.gov.bc.ca/psc/CHIPSPLM_6/EMPLOYEE/ELM/c/LM_OD_EMPLOYEE_FL.LM_FND_LRN_FL.GBL?Page=LM_FND_LRN_RSLT_FL&Action=U&KWRD=',CHR(34)), A.LM_CRSE_CODE),'-'),CHR(34))
  /* 8 Course Last Mod.    */ , TO_CHAR(CAST((A.LM_ROW_MAINT_DTTM) AS TIMESTAMP),'YYYY-MM-DD-HH24.MI.SS.FF')
  /* 9 Course Owner Org    */ , (SELECT MIN(NK.LM_KWRD)                       -- partner key; see note 4
                                   FROM PS_LM_KWRD_CI_TBL KC, PS_LM_KWRD_TBL NK
                                  WHERE KC.LM_CI_ID        = A.LM_CI_ID
                                    AND NK.LM_KWRD_TYPE_ID = KC.LM_KWRD_TYPE_ID
                                    AND NK.LM_KWRD_ID      = KC.LM_KWRD_ID
                                    AND KC.LM_KWRD_TYPE_ID = 1039)
  /* 10 Course ID          */ , A.LM_CI_ID
  /* 11 Keywords           */ , (SELECT LISTAGG(NK.LM_KWRD, ', ') WITHIN GROUP (ORDER BY NK.LM_KWRD)
                                   FROM PS_LM_KWRD_CI_TBL KC, PS_LM_KWRD_TBL NK
                                  WHERE KC.LM_CI_ID        = A.LM_CI_ID
                                    AND NK.LM_KWRD_TYPE_ID = KC.LM_KWRD_TYPE_ID
                                    AND NK.LM_KWRD_ID      = KC.LM_KWRD_ID)   -- includes type 1039, as today
  /* 12 Group              */ , (SELECT MAX(C2.LM_CS_LONG_NM)
                                   FROM PS_LM_CATG_CI_TBL B2, PS_LM_CATG_TBL C2
                                  WHERE B2.LM_CI_ID   = A.LM_CI_ID
                                    AND C2.LM_CATG_ID = B2.LM_CATG_ID
                                    AND C2.LM_CS_SHRT_NM = 'Group'
                                    AND B2.LM_CATG_ID NOT IN (1001,1002,1003,1006,1007,1008,1010,1014,1016,1017,1018,1019,1020,1021,1022,1023,1024,1025,1026))
  /* 13 Audience           */ , (SELECT MAX(C2.LM_CS_LONG_NM)
                                   FROM PS_LM_CATG_CI_TBL B2, PS_LM_CATG_TBL C2
                                  WHERE B2.LM_CI_ID   = A.LM_CI_ID
                                    AND C2.LM_CATG_ID = B2.LM_CATG_ID
                                    AND C2.LM_CS_SHRT_NM = 'Audience'
                                    AND B2.LM_CATG_ID NOT IN (1001,1002,1003,1006,1007,1008,1010,1014,1016,1017,1018,1019,1020,1021,1022,1023,1024,1025,1026))
  /* 14 Topic              */ , (SELECT MAX(C2.LM_CS_LONG_NM)
                                   FROM PS_LM_CATG_CI_TBL B2, PS_LM_CATG_TBL C2
                                  WHERE B2.LM_CI_ID   = A.LM_CI_ID
                                    AND C2.LM_CATG_ID = B2.LM_CATG_ID
                                    AND C2.LM_CS_SHRT_NM = 'Topic'
                                    AND B2.LM_CATG_ID NOT IN (1001,1002,1003,1006,1007,1008,1010,1014,1016,1017,1018,1019,1020,1021,1022,1023,1024,1025,1026))
  FROM PS_LM_CI_TBL A
 WHERE A.EFFDT = (SELECT MAX(A_ED.EFFDT)
                    FROM PS_LM_CI_TBL A_ED
                   WHERE A_ED.LM_CI_ID = A.LM_CI_ID
                     AND A_ED.EFFDT   <= SYSDATE)
   AND A.LM_CI_STATUS    = '10'
   AND A.LM_CS_LONG_NM NOT LIKE 'Test%'

   /* learner-group gate (was a join + IN list; the NOT IN ('LC Admin','Testers')
      that sat beside it was dead, since the IN list already allows only two values) */
   AND EXISTS (SELECT 'X'
                 FROM PS_LM_CI_SEC_TBL H3, PS_LM_LRNR_GROUPS I3
                WHERE H3.LM_CI_ID        = A.LM_CI_ID
                  AND I3.LM_LRNR_GROUP_ID = H3.LM_LRNR_GROUP_ID
                  AND I3.LM_LRNR_GRP_DESCR IN ('All Government of British Columbia Learners','Ministries - All'))

   /* active-offering test: the same three OR branches as the live query. Branches 1
      and 2 relied on K.LM_DMTHD_TYPE_ID = E.LM_DMTHD_TYPE_ID cross-linking the
      activity join to the delivery-method group; that pairing is preserved inside
      this EXISTS rather than across the FROM clause. */
   AND ( EXISTS (SELECT 'X'
                   FROM PS_LM_ACT K3, PS_LM_DMTHD_TBL E3
                  WHERE K3.LM_CI_ID = A.LM_CI_ID
                    AND E3.LM_CI_ID = A.LM_CI_ID
                    AND K3.LM_DMTHD_TYPE_ID = E3.LM_DMTHD_TYPE_ID
                    AND ( ( K3.LM_ACT_STATUS = '1'
                        AND E3.LM_DMTHD_TYPE_ID IN (1016,1019,1020) )
                       OR ( E3.LM_DMTHD_TYPE_ID <> 1016
                        AND K3.LM_ACT_STATUS = '1'
                        AND K3.LM_START_DT > SYSDATE ) ))
      OR EXISTS (SELECT 'X'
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
                    AND P.LM_END_DT IS NULL) )

   /* partner gate: courses with no Type-1039 keyword never leave ELM. This is the
      SQL equivalent of process.php:217's `if ($partnerKey === '') continue;` and is
      the single biggest reason to consolidate -- ~93 of the 399 keyword-bearing
      courses are opted out and currently travel all the way into PHP to be dropped. */
   AND EXISTS (SELECT 'X'
                 FROM PS_LM_KWRD_CI_TBL KC3
                WHERE KC3.LM_CI_ID        = A.LM_CI_ID
                  AND KC3.LM_KWRD_TYPE_ID = 1039)

   /* category gate -- see note 2. Reproduces today's accidental exclusion of
      courses with no Topic/Group/Audience category. DELETE these 7 lines to let
      them through instead; that is a feed-content change, so decide deliberately. */
   AND EXISTS (SELECT 'X'
                 FROM PS_LM_CATG_CI_TBL B4, PS_LM_CATG_TBL C4
                WHERE B4.LM_CI_ID   = A.LM_CI_ID
                  AND C4.LM_CATG_ID = B4.LM_CATG_ID
                  AND C4.LM_CS_SHRT_NM IN ('Topic','Group','Audience')
                  AND B4.LM_CATG_ID NOT IN (1001,1002,1003,1006,1007,1008,1010,1014,1016,1017,1018,1019,1020,1021,1022,1023,1024,1025,1026))
 ORDER BY A.LM_CS_LONG_NM, A.LM_CRSE_CODE
