# ELM / LSApp / LearningHub automation

> Paused: ELM JSON authentication is unresolved. LSApp currently accepts CSV
> imports and the Actions sync job is disabled. This package is retained for
> future cutover work; its JSON import mode is not compatible with the active UI.

This independent Playwright package lives with LSApp's JSON importers. Open this
folder directly in VS Code, or use the commands below from this folder. Running
download checks does not require starting a local LSApp server.

```sh
npm ci
npx playwright install chromium
cp .env.example .env # only if .env does not already exist
npm run test:elm:list
npm run test:checks # intercepted upload checks; no production requests
npm run test:elm:headed
```

Use the Microsoft Playwright extension (`ms-playwright.playwright`) for VS Code's
Testing tab. The package uses Chromium and one worker. Local credentials belong
in this folder's ignored `.env`, not the application's root `.env`.

## Modes

- `ELM_SYNC_MODE=download` (default): log into ELM, fetch the three JSON queries
  with `maxrows=20000`, validate and save responses under `test-results/`.
- `ELM_SYNC_MODE=import`: also upload catalog and keywords together to
  `https://gww.bcpublicservice.gov.bc.ca/lsapp/sync/?tab=courses`, then enrolment
  through `?tab=enrolment`. Assert that LSApp completed each workflow. This mode
  writes to LSApp and publishes its feeds; use only after deploying its JSON code.
- `HubSync` is skipped unless **both** `ELM_SYNC_MODE=import` and
  `ELM_ENABLE_HUB_SYNC=1` are set. Keep the latter at `0` during verification.
  Its action must follow successful LSApp imports/publishing. The Actions workflow
  enforces this order; do not use local Run All to orchestrate a live full sync.

`IDIR_USER` / `IDIR_PASS` authenticate ELM and the LSApp host. `LH_USER` / `LH_PASS`
are used only for the separately enabled LearningHub step. `LSAPP_BASE_URL` can
point to another HTTPS deployment. Its account must have access to LSApp's Sync
page; the page supplies its own CSRF token.

Transient HTTP 500/502/503/504 export responses are retried up to twice. Every
failed response is attached to the report. Imports and the LearningHub action
are never automatically retried. The catalog test has an 11-minute ceiling;
enrolment has an 8-minute ceiling, including upload processing.

Use `npm run test:report` to open the latest local report. Copy JSON files you
want to retain before rerunning: Playwright clears its output directory.

## GitHub Actions cutover

Workflow: `.github/workflows/elm-sync.yml` in the repository root.

1. Push the retired workflow in the old automations repository, or disable that
   repository's workflow in GitHub, before enabling this repository's schedule.
   Cross-repository concurrency groups do not coordinate the two repositories.
2. Configure repository secrets `IDIR_USER`, `IDIR_PASS`, `LH_USER`, `LH_PASS`.
   Secrets do not move with source files. Only IDIR secrets are needed for downloads.
3. Run the new workflow manually with default download mode and verify its
   `elm-json-exports` and `elm-sync-reports` artifacts.
4. Deploy the LSApp JSON importer, then set repository variable `ELM_SYNC_MODE`
   to `import` for a controlled import run. LearningHub remains paused.
5. After verifying the published LSApp feed, set `ELM_ENABLE_HUB_SYNC` to `1`
   to include LearningHub after the successful import step.
6. Set `ELM_AUTOMATION_ENABLED=true` to enable scheduled runs at the existing
   14:00, 19:00 and 23:00 UTC times. Without it, scheduled jobs are skipped.

The live workflow is scheduled/manual only, separate from ordinary PR checks.
The original automation repository is retained as a disabled migration reference.

See [the migration assessment](docs/elm-json-migration.md) for the source field
mappings and original design. The current PHP implementation is authoritative.

## Current verification status

The PHP JSON readers accepted all three previously downloaded exports. Focused
PHP tests cover parsing, batch validation, CLI processing, reconciliation and the
updated Sync UI; intercepted browser checks cover JSON/CSRF upload wiring. A live
run from this package downloaded enrolment. Catalog/keywords still intermittently
return HTTP 500 (`URL Appears malformed`); a same-session diagnostic reproduced
the catalog error through both API fetch and direct browser navigation. Retrying
a server error is bounded; unresolved failures stop the import/hub workflow.
Production uploads have not been run, and the new schedule is not enabled.
