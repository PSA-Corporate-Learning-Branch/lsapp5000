# ELM JSON → LSApp migration assessment (pre-implementation snapshot)

This assessment records the starting state. The move and JSON import implementation
are now complete locally; see the package README and
[the current runbook](../../../docs/guides/elm-json-sync.md) for operation and cutover.

Inspected 2026-09-08 against `/Users/ahaggett/LSApp/lsapp5000/sync/` and the three successfully downloaded ELM responses. LSApp source and databases were not modified or run. Only the pure enrolment-collapse function was exercised with mapped JSON rows; no persistence or notification functions were called.

## What is ready in Actions

The existing `.github/workflows/playwright.yml` already discovers all three Playwright tests, supplies IDIR/LearningHub secrets, installs Chromium, and provides scheduled/manual runs. The ELM-specific CI skips have now been removed. The workflow saves raw export files as `elm-json-exports` as well as its HTML report. `HubSync` remains explicitly skipped. This is **download verification**, not yet a production data sync. These edits are local; no push or Actions dispatch was performed.

Before activating the complete pipeline:

1. Verify these downloads from the actual GitHub runner with its configured service-account secrets. Success with local credentials does not establish remote connectivity or service-account access.
2. Deploy and validate the LSApp JSON import path below.
3. Replace the commented legacy uploads with the current LSApp destination/authentication and check the import/publish result.
4. Use explicit workflow stages: ELM downloads and LSApp import/publish must succeed before LearningHub starts. One worker serializes tests but is not a success dependency. Do not use alphabetical test order as the production dependency mechanism.
5. Only then re-enable HubSync. Avoid retrying a whole side-effectful upload or hub sync automatically without an idempotency strategy. The current bounded retries cover read-only export requests.

## Verified response shape

All three exports use this envelope (the equals sign in `queryname=` is literal):

```json
{
  "status": "success",
  "data": {
    "query": {
      "numrows": 626,
      "queryname=": "GBC_LEARNINGHUB_SYNC2",
      "rows": [
        { "attr:rownumber": 1, "A.LM_CRSE_CODE": "ITEM-2626" }
      ]
    }
  }
}
```

The example row is abbreviated. Field names are literal keys, including dots, not nested objects. Numeric values are JSON numbers; text is UTF-8. `attr:rownumber` is source metadata, not a course/class identity.

| Export | Raw rows | Interpretation |
|---|---:|---|
| Catalog | 626 | 219 distinct course codes; 190 pass the current learner-group and partner-key filters, before DB-dependent matching/resolution |
| Keywords | 2,634 | Multiple keyword rows per course; keyword type 1039 identifies the learning partner |
| Enrolment | 457 | 272 distinct offerings; multiple rows per offering/status |

All rows in each downloaded export have consistent key sets. Reported counts match array lengths. Enrolment contains 113 rows with blank status; preserve these offerings with zero status buckets, as the current function does. No duplicate offering/status pairs were present in this sample. These are observations of the current files, not permanent expected counts.

A read-only PHP probe mapped the 17 enrolment fields to the existing service input and called `elmCollapseEnrolmentRows()`: **457 input rows → 272 offerings, all 457 raw rows retained**. This confirms the grouping logic is reusable without rewriting database updates.

## Recommended implementation

Replace file-format handling and normalize the incoming records into the existing service contracts. Preserve course matching, duplicate detection, partner resolution, persistence/removal policy, notifications, and the public LearningHub feed schema. No database schema migration is currently indicated by the format change.

| Area | Required change |
|---|---|
| New `sync/includes/elm_json_reader.php` | Decode/validate envelope, expected query name, row counts, required keys and types; map each query into canonical records |
| `sync/process.php` | Read catalog/keywords JSON; retain keyword merge, exact learner-group whitelist, partner alias resolution, audience/topic/group rules; write keyed `intermediate_courses.json` rows |
| `sync/elm-course-sync.php` | Read and validate intermediate JSON; pass header-keyed rows to existing `runCourseSync()` |
| `sync/includes/course_sync_service.php` | Mostly documentation/type-contract updates; preserve reconciliation behavior |
| `sync/elm-enrolment-sync.php` | Replace CSV/encoding/header parsing with validated JSON and mapping; update source timestamp/path; keep snapshot, class update and heartbeat behavior |
| `sync/includes/enrolment_sync_service.php` | Initially accept a mapped 17-column array to preserve behavior and historical `raw_json` shape; a separate named-field refactor is optional |
| `sync/index.php` | JSON file controls, expected paths, statuses, ELM links, copy, validation and size limits; validate both catalog inputs together before saving or running anything |
| Tests/docs | JSON reader/mapping tests, intermediate JSON tests, enrolment integration fixture update, failure cases; refresh data-sync guide and requirements |
| `sync/feed-publish.php` | Keep its existing published JSON contract; it already reads the database, not raw ELM CSV |

Source uploads belong in configured `SYNC_DIR` (normally `storage/sync/`), not necessarily the directory containing the PHP scripts. Replace the internal intermediate CSV too, so there is no needless JSON→CSV→array round trip. Keep the existing canonical keys to minimize changes to reconciliation.

## Catalog field mapping

| Existing input name | JSON key |
|---|---|
| Course Code | `A.LM_CRSE_CODE` |
| Course Name | `A.LM_CS_LONG_NM` |
| Course Description | `A.LM_CS_DESCR` |
| Delivery Method | `F.LM_DM_LONG_NM` |
| Category | `C.LM_CS_LONG_NM` |
| Learner Group | `I.LM_LRNR_GRP_DESCR` |
| Available Classes | `EXPR8_8` |
| Link to ELM Search | `EXPR10_10` |
| Course Last Modified | `A.LM_ROW_MAINT_DTTM` |
| Course Owner Org | `EXPR14_14` |
| Course ID | `A.LM_CI_ID` |
| Short Name | `C.LM_CS_SHRT_NM` |

`K.LM_DURN_DAYS`, `K.LM_DURN_HRS`, and `K.LM_DURN_MINS` are also present. The current intermediate/service flow does not carry duration; do not silently expand business behavior during this migration. Course Owner Org is ultimately replaced with the resolved partner from keyword type 1039, matching current behavior.

`EXPR*` keys depend on the saved query definition. Validate them explicitly and confirm their meaning with the query owner before changing the queries; do not guess by field order.

## Keywords field mapping

| Existing input name | JSON key |
|---|---|
| Course Code | `A.LM_CRSE_CODE` |
| Keyword | `N.LM_KWRD` |
| Keyword Type ID | `N.LM_KWRD_TYPE_ID` |

`A.LM_CS_LONG_NM` and `O.LM_CS_LONG_NM` are also returned but are not used by the current keyword merge. Preserve them in the original uploaded export.

## Enrolment field mapping

| Existing position/name | JSON key |
|---|---|
| 0 Course Name | `LM_CS_LONG_NM` |
| 1 Class | `LM_ACT_CD` |
| 2 Start Date | `LM_START_DT` |
| 3 End Date | `LM_END_DT` |
| 4 Type | `LM_DM_LONG_NM` |
| 5 Facility | `LM_FCLTY` |
| 6 Class Status | `LM_ACT_STATUS` |
| 7 Min Enroll | `LM_MIN_ENRLMT` |
| 8 Max Enroll | `LM_MAX_ENRLMT` |
| 9 Enrollment Status | `LM_STTS` |
| 10 Reserved Seats | `LM_RSRV_SEAT_MAX` |
| 11 No. Learners | `EXPR12_12` |
| 12 Enroll Date | `LM_LST_ENRL_DT` |
| 13 Drop Date | `LM_LST_DROP_DT` |
| 14 Reminder Date | `LM_RMNDR_DT` |
| 15 Last Wtlst Date | `LM_WTLST_ENRL_DT` |
| 16 City | `CITY` |

Preserve all ten existing status buckets and the current Enrolled + In-Progress calculation for `classes.enrolled`. JSON dates already use `YYYY-MM-DD`; the catalog modification timestamp includes a time-zone offset. Keep date meaning intact and test any downstream date expectations. Validate types before casting numeric IDs to strings for the legacy service contract; preserve zero values rather than treating them as absent.

## Validation needed before database writes

- Reject malformed JSON, non-success envelopes, wrong query names, absent/mistyped fields, mismatched `numrows`, and missing course/offering identity.
- Preserve the intended reconciliation: a sync-managed course absent from a successfully validated, complete ELM feed is excluded from the generated LearningHub feed while its LSApp record remains active. In the current schema the ordinary removal path clears `hub_published` only (the sync never writes `hub_include_sync`, #575); courses excluded from the sync and persistent courses remain exempt. Failed, truncated or incorrectly parsed exports must not be treated as authoritative absence. Handle a genuinely empty complete feed explicitly, distinguishing it from an import failure.
- Treat a response at the requested 20,000-row cap as potentially truncated. The observed files are below that cap, but no pagination/completeness guarantee has been established.
- Require catalog and keywords to belong to the same successful upload batch; the current upload handler can accept only one and reuse a stale second file. Validate both before promoting the new batch, and prevent simultaneous import runs.
- Replace the enrolment upload's 1 MB cap with an explicit JSON limit sized for supported exports; coordinate PHP/web-server request limits. Validate contents rather than trusting the browser's MIME value.
- On parse/validation errors, exit nonzero. Some current course-script `die("...")` paths can exit successfully and allow later workflow stages to proceed.
- Verify business-rule parity on a disposable DB/isolated storage with notifications disabled. Do not run the existing CLI importers merely to inspect them: they write data and can queue notifications.

## Delivery from Actions to LSApp

The commented Playwright upload URLs target legacy `/lsapp/course-feed/` and `/lsapp/elm-sync-upload.php`. The inspected `lsapp5000` code instead exposes `sync/index.php`, protected by `requireAuth(1)` and CSRF checks. Its import scripts enforce CLI-only access.

For the initial migration, the existing authenticated Sync UI is the smallest integration surface: upload catalog + keywords together, wait for the complete process/sync/publish result, and upload enrolment through its tab. An authenticated automation endpoint that stages the files and invokes the same services is another option, but is additional work. The deployed `lsapp5000` base URL and automation-account authorization must be established before reconnecting uploads. Do not call the CLI-only PHP scripts as web URLs or assume saving artifacts in GitHub transfers them to LSApp.

## Acceptance checks

1. Pure JSON parsing/mapping: observed fixtures, UTF-8 text, empty strings, zero counts, IDs, expected query identities, malformed/wrong/empty/truncated input.
2. Enrolment collapse parity: the 457-row snapshot remains 272 offerings, with every status bucket and raw row retained; test persistent/blank statuses and date formats.
3. Existing course matching and integration suites pass using normalized JSON inputs; preserve partner and persistence behavior.
4. Upload validation cannot mix fresh and stale sources; a failed stage prevents publish and LearningHub sync.
5. One manual GitHub Actions download run succeeds with the service account, then one controlled end-to-end run after LSApp deployment. Resume LearningHub and scheduled end-to-end operation only after that verification.
