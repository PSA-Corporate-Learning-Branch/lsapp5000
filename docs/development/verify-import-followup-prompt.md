# Verify-import follow-up — paste prompt

Paste this whole block into a new Claude Code session to pick up the
investigation.

---

`tools/verify-import.php` (which compares CSVs in `legacy-data/` against
the imported SQLite DB) is reporting FAIL on most tables even on a clean
import — but the row counts match perfectly. The "Match" column (rows
field-verified) is 0 for venues, classes, classes_changes, classes_notes;
low-but-not-zero for people, courses, partners. That means the row-by-row
field comparison logic in `includes/import_verifier.php` is broken or
mis-configured, not the import itself.

This blocks gating cutover on verify-import. Currently
`scripts/cutover-import.sh` runs it advisory-only (with an inline comment)
and gates only on `tools/cutover-reconcile.php`. We want verify-import
back as a hard gate.

Investigate `verifyCsvImport()` in `includes/import_verifier.php` (around
line 327) — figure out why field comparison reports 0 verified rows for
some tables. Likely candidates:

- The PK lookup against the DB is failing (e.g. CSV has `IDIR=foo` but DB
  is storing it differently — case, whitespace, NULL handling).
- The row-sampling logic is selecting rows that don't exist in the CSV.
- A change to import_csv_data.php transformed values in a way the
  verifier doesn't account for (e.g. sanitizeText on text fields).

To reproduce: run `php tools/verify-import.php` against the current
storage/course_management.db. To see per-mismatch detail: add `--verbose`.
To narrow to one table: `--table=venues`.

Don't gate cutover on it again until it's reporting cleanly. When the
fix lands, flip `cutover-import.sh` back to `if ! php tools/verify-import.php`
gating (search for "advisory" in that file).

Background context: this came up while building the legacy → lsapp5000
cutover toolkit. See `docs/development/legacy-cutover.md` for the
broader plan and `tools/cutover-reconcile.php` for the gate that's
working today.
