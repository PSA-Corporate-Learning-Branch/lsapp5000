# Post-Launch Decommission Assessment
## LSApp (lsapp5000) — 2026-04-08

## Purpose

This document identifies code and operational paths that are likely temporary for cutover from the legacy system to LSApp. The main goal is to reduce long-term maintenance burden and shrink the permanent application attack surface once production launch is complete and data migration has been signed off.

This is not a same-day launch checklist. It is a post-launch review to run after:

- production cutover is complete
- legacy data import has been validated
- rollback windows have expired or been explicitly closed
- operational teams agree the new system is the system of record

---

## Assessment Summary

The repository currently contains three broad classes of code:

1. Runtime application code that should remain part of the live system.
2. Transitional code needed during launch, migration, and stabilization.
3. One-time migration and verification code that should be archived or deleted once it is no longer operationally necessary.

The largest post-launch cleanup opportunity is category 3.

Likely candidates for removal after launch stabilization:

- `tools/migrate_*.php`
- legacy CSV/JSON import paths
- `includes/import_verifier.php`
- one-time verification dashboards or cutover-only admin utilities
- migration-only documentation that no longer supports operations

Likely candidates to keep longer:

- scheduler/runtime tooling still used in production
- support scripts required for backup, restore, or rollback
- documentation needed to explain the imported data model
- any verification artifact required for audit or signoff

---

## Recommended Review Windows

### Window 1: Immediate post-cutover

Keep all migration and verification code in place.

Use this period to:

- confirm imported records match expected counts and spot checks
- resolve live-launch defects
- preserve rollback options
- retain all tooling needed to re-run verification quickly

### Window 2: Stabilization complete

Move migration-only code out of the normal runtime surface.

Preferred options:

- archive to a `maintenance/legacy-migration/` area
- restrict access to those paths
- remove menu links and operational references

### Window 3: Final decommission

Delete code that is no longer needed for:

- rollback
- audit evidence
- reproducible import verification
- incident response

At this point, the new app should be the sole maintained path.

---

## Candidate Decommission Areas

### 1. Legacy migration scripts

These appear to be one-time or low-frequency cutover utilities rather than application features.

Examples:

- `tools/migrate_*.php`
- import-related cleanup scripts
- one-off data normalization scripts created specifically for legacy conversion

Action:

- classify each script as `delete`, `archive`, or `retain`
- remove from the main operational path after signoff
- keep only scripts that are still part of an intentional maintenance workflow

### 2. CSV/JSON import pipeline

The legacy import path appears to exist to bootstrap LSApp from old data sources, not as an ongoing production feature.

Likely components:

- import scripts under `tools/`
- import mapping and verification helpers
- source-data reconciliation paths

Action:

- delete if the app will not import legacy data again
- archive only if future rebuilds require exact reproducibility from original source exports

### 3. Import verification logic

`includes/import_verifier.php` is useful during migration validation but likely not part of steady-state runtime.

Risk of keeping it indefinitely:

- expands maintained code surface
- adds scanner noise and review overhead
- encourages treating migration tooling as permanent app functionality

Action:

- remove after migration signoff unless there is a clear audit requirement to keep it executable
- if retained, isolate it from normal app runtime and document why

### 4. Cutover-only admin pages and utilities

Any page that exists only to compare legacy and new records, run one-time imports, or manually reconcile initial migration should be considered temporary.

Action:

- remove navigation access first
- confirm no scheduled jobs or runbooks depend on the page
- archive or delete after operational review

---

## Retention Criteria

A post-launch script or helper should be retained only if it satisfies at least one of these:

- required for production runtime
- required for rollback during the agreed rollback window
- required for audit, legal, or compliance evidence
- required to reproduce migration validation during a formal review
- required for disaster recovery or environment rebuilds

If it satisfies none of these, it should be deleted.

---

## Security and Maintenance Impact

Removing migration-only code has immediate benefits:

- smaller codebase to review and test
- fewer false positives in security scans
- lower chance of old admin/import paths being exposed accidentally
- clearer distinction between runtime features and historical tooling

This matters because maintenance and security tooling currently sees temporary migration code alongside production code, which inflates noise and obscures the real long-term risk profile.

---

## Recommended Decommission Process

1. Inventory all migration-era scripts and pages.
2. Label each item `runtime`, `stabilization-only`, `archive`, or `delete`.
3. Confirm no cron job, runbook, or operator workflow still depends on it.
4. Preserve any audit evidence or final migration reports outside the active app surface.
5. Remove links and operator references first.
6. Delete or archive the code in one dedicated cleanup pass.
7. Re-run unit tests, lint, and security checks after the removal.

---

## Suggested Deliverables For The Cleanup Pass

- a decommission inventory with file-by-file disposition
- a final migration signoff note
- an archive location for retained historical scripts or reports
- a cleanup PR that removes obsolete launch-only code from the main repo surface

---

## Proposed Decision

Unless operational requirements say otherwise, LSApp should treat legacy import and verification code as transitional infrastructure, not permanent product code.

The default post-launch position should be:

- keep during cutover and stabilization
- archive briefly if needed for audit or rollback
- delete once no longer operationally justified

That should be the expected end state for the CSV import path, migration scripts, and related verification helpers.
