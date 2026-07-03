# Import Verification

Import Verification is a read-only checking tool that confirms data was imported
and synced correctly. It compares records against a source of truth and reports
any mismatches, missing rows, or broken references, so problems can be caught
before they affect the catalog. It never changes data — it only reports.

## The two modes

The tool has two tabs, each answering a different question.

### CSV-to-DB Import

Checks that the CSV/JSON source files were imported into the database correctly.
You can run it across all tables or pick a single table, and turn on **Verbose**
to list every mismatch rather than just a summary. Use this after a fresh import
or reseed to confirm the database matches its source files.

### Cross-System (Legacy vs DB)

Compares course and class data between the **legacy** application's data files and
this database. Both systems should be synced with the same ELM data before you
run it, so any differences point to a real discrepancy rather than a timing gap.
Use this while migrating from, or reconciling against, the legacy system.

## Reading the results

Each table or entity is shown as a card, green when everything matches and amber
when something does not. The counts to watch for are:

- **Match** — records that agree between the two sources.
- **Mismatch** — records that exist in both but differ on one or more fields (the
  differing fields are listed).
- **Legacy only / source only** — records present in one source but missing from
  the other.

A clean run shows every card green with zero mismatches.
