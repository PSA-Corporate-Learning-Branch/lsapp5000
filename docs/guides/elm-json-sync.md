# ELM JSON synchronization (paused)

> The JSON cutover is paused pending authentication fixes. The active UI and CLI
> imports use CSV; see [Data Sync](data-sync.md). The JSON reader and automation
> package are retained for future work, but the GitHub Actions sync job is disabled.
> The remainder of this document describes the proposed JSON pipeline, not the
> currently deployed input contract.

ELM exports are UTF-8 JSON envelopes with `status: success`, the expected
`data.query["queryname="]`, a matching `numrows`, and a `rows` array. Literal
PeopleSoft field keys are mapped by `sync/includes/elm_json_reader.php`.

The authenticated `/sync/` page accepts catalog and keywords together, or an
enrolment export. It validates the whole upload before promotion. A catalog batch
is immutable under `SYNC_DIR/batches/<id>/`; `catalog_batch.json` atomically selects
both files. A request lock covers UI upload, import and publication, returning
HTTP 409 if another Sync request is active. Both files are required on every
catalog upload. Enrolment is staged before atomic replacement. Existing CSV files
are ignored. Retained old batches may be removed during normal storage maintenance.

Uploads are limited to 32 MB per file; production PHP `upload_max_filesize` must
allow 32 MB and `post_max_size` must accommodate two files (at least 65 MB).
Validate contents rather than relying on the browser's MIME type.

`process.php` merges the source JSON using the existing keyword, partner and
learner-group rules, then writes keyed `intermediate_courses.json` records.
`elm-course-sync.php` validates these records before calling the existing matching
and reconciliation service. `elm-enrolment-sync.php` maps JSON fields into the
existing status-collapse service, preserving all buckets and source rows. The
public JSON feeds produced by `feed-publish.php` keep the same external schema.

Courses genuinely absent from a complete feed stay in LSApp while ordinary
reconciliation clears `hub_published` (it never writes `hub_include_sync`, #575).
Courses excluded from the sync and persistent courses are left alone. Invalid input cannot be used for reconciliation.
Empty input/output requires explicit operator confirmation: after verifying that
an empty feed is intentional, run the relevant CLI stages with
`ELM_ALLOW_EMPTY_FEED=1`. This exception is unavailable through the upload UI.
Responses reaching the 20,000-row cap require a complete export/pagination solution
before import; the importer fails rather than treating a truncated feed as complete.

CLI scripts are not web endpoints. For an intentional manual run, use the normal
CLI stages with the configured storage/database paths:

```sh
php sync/process.php
php sync/elm-course-sync.php
php sync/feed-publish.php
php sync/elm-enrolment-sync.php
```

These commands write to the configured database and may queue notifications. Stop
if any command fails. The web UI stops the sequence on nonzero exit. Stage 1 removes
stale intermediate output before processing; a failed process cannot leave an old
intermediate file ready for a later sync. Use isolated storage and a disposable DB
for testing. The live Sync UI serializes runs; do not start separate CLI imports
while a UI workflow is running.

The Playwright package lives in `automations/elm-sync/` with its own dependencies,
config and ignored `.env`. See its README for VS Code usage and the gated Actions
cutover. It defaults to download-only; database uploads require import mode, and
LearningHub requires a separate explicit enable flag after LSApp verification.
