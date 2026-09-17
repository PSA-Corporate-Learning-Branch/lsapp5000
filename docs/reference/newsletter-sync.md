# Newsletter subscription sync and activity repair

CHEFS sync consumes each submission once per newsletter, including submissions
that do not change membership. Only an actual activation or removal of an active
subscriber adds a subscription activity entry. Fetching 488 submissions with 14
new subscribers therefore adds 14 subscribe events, and fetching the same export
again adds none.

The importer reads CHEFS JSON metadata from `form.confirmationId` (falling back to
`form.submissionId`) and `form.submittedAt` / `form.createdAt`. Flat legacy metadata
is also supported. See the [CHEFS export implementation](https://github.com/bcgov/common-hosted-form-service/blob/main/app/src/forms/form/exportService.js).
Inputs without an ID use a deterministic fingerprint of the form, email, action,
and submission date. Edited submissions are not new consent: use a new submission
for a later change of membership.

Dated submissions are processed oldest first. Older submissions cannot override
later local changes, deletes, or form submissions. Undated submissions can add a
new address but cannot override existing membership or a recorded deletion.
Unknown actions, malformed rows, invalid addresses/dates, and future submissions
are skipped. A later dated subscription can reactivate an unsubscribed address.

The `newsletter_sync_submissions` table is created automatically on the first sync.
Consumption, subscription changes, activity, and the sync summary commit together
under a SQLite write lock. Failed syncs roll back completely and can be retried.
Newsletter deletion also deletes its consumption records through a foreign key.

## Repair previously inflated activity (#435)

After deploying the fix, preview the repair on the host with the newsletter DB:

```sh
php tools/repair_newsletter_history.php --newsletter=18
```

The preview opens the configured `NEWSLETTER_DB_PATH` read-only and lists the
history IDs it would remove. To apply that repair:

```sh
php tools/repair_newsletter_history.php --newsletter=18 --apply
```

Omit `--newsletter=18` to inspect or repair all newsletters. The repair keeps the
first event when prior state is unknown, all manual/CSV/audit events, and genuine
subscribe/unsubscribe transitions. It removes only CHEFS entries that repeat the
membership state already established by preceding history. This works even for
old records whose submission ID was incorrectly recorded as `api-sync`.

Original rows are retained in `newsletter_history_archive`, with a reason and
archive date. Archiving and deletion happen in one transaction; rerunning the
repair is safe. The sync consults the archive too, so repairing history does not
allow old inputs to be replayed. The command never changes subscription status.
Normal database backups should include the archive; it contains the same subscriber
information as the original history.

Historical entries do not reliably say whether the *first* recorded event changed
membership. The repair leaves those ambiguous entries alone. It also preserves
recorded changes between subscribe and unsubscribe, even if an older buggy sync
caused that change. Review current membership separately if an old sync already
reactivated someone; history alone cannot reconstruct their latest consent.

The dashboard's active count is current membership. Monthly activity is recorded
changes during the last 12 months, so its net is not necessarily the current total.
The query builder now exposes `newsletters.subscriptions`,
`newsletters.subscription_history`, and (after repair)
`newsletters.newsletter_history_archive` for investigation.
