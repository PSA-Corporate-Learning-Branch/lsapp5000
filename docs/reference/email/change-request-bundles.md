# Change request notification bundles

Course change requests use fixed ten-minute notification windows. The first event
for a recipient and request opens a window; later creation, assignment, comment,
status, or edit activity joins that summary without extending the deadline. An
event at or after the deadline opens a new window. Different requests remain
separate.

A person who is the submitter, assignee, developer-pool member, and course-team
member still receives one summary per window. Email addresses are compared without
case distinctions. The wizard shows each recipient once and honours unchecked
recipients across all creation templates, including submitter and developer-pool
notifications. Urgent directors remain mandatory as before. Urgent request activity
uses the same ten-minute window.

Summaries show the final assignment, priority and status, first/final values for
changed fields, and distinct comment previews. The full request timeline remains
the record of every edit. A person's own comment does not start a new notification
to themselves, but it does update their already-pending summary. Existing pending
recipients also see subsequent reassignment so their summary does not incorrectly
say the request is still assigned to them. Opting out of creation notifications
does not opt someone out of later events that would normally notify them.

## Delivery preferences

- **Batched — about 10 minutes for change requests**: the summary enters the normal
  email queue after its deadline and is delivered on the next scheduler run, subject
  to the normal CHES rate limit.
- **Daily digest**: the same summary is added to the recipient's daily digest,
  including its activity details. Multiple windows can contribute multiple summaries
  for the same request during a day.

The existing `instant` preference value is retained for compatibility. Other event
types keep their existing immediate/digest rules. For change requests, the person's
preference at bundle processing time governs delivery, including creation and
assignment notifications; individual template `allow_daily_digest` flags do not
split a request across delivery modes.

Active templates and their recipient settings still determine which new recipients
are notified. The semantic activity summary replaces the individual template's
subject/body. Custom template text is not copied into bundles. The template editor
explains this distinction. Events without a request ID retain the existing generic
email behaviour because they cannot be grouped safely.

## Deployment and processing

Run the idempotent migration after deploying:

```sh
php tools/migrate_change_notification_bundles.php
```

It creates `change_notification_bundles` and backfills the `course-change-updated`
template. Fresh installs include the schema and template; existing installations
also initialize the table on the first staged change notification.

No new scheduled task is required. The existing once-per-minute `email_queue` task
runs `processChangeNotificationBundles()` before sending normal queued mail. The
daily digest processor also flushes due bundles before assembling digests, avoiding
a scheduler-order race at the daily send time. A window still open at that time
joins the next digest run. Existing already-queued emails are not rewritten.

```sh
php tools/process_email_queue.php --dry-run
```

Dry runs report due bundle routing without staging digest items, creating queue
rows, or changing bundle status. They do not accelerate the ten-minute deadline.

## Reliability and inspection

Staging and processing use SQLite write transactions. Concurrent staging merges
into a single window. Each queue/digest insertion and the corresponding bundle
status update commit together, so overlapping processors cannot hand off the same
bundle twice. This guarantee covers the handoff; CHES delivery retains the normal
email queue retry behaviour.

Processing failures leave the bundle `pending`, record `last_error`, and retry on
the next scheduled run. The worker processes up to 500 due bundles per invocation.
Deleted requests, or known internal recipients whose account is inactive or whose
email changed, are skipped. Standalone recipient addresses retain normal email
behaviour.

The main database's `change_notification_bundles` table is available in Saved
Queries. Its `window_start`/`due_at` are Unix seconds; status is `pending`, `queued`,
`digest`, or `skipped`. `payload_json` stores the summary, and `email_queue_id` or
`digest_item_id` identifies its handoff. `email_log` records source notifications
as `deferred`; several source templates can contribute to one delivered summary.
The staging table has no audit triggers, like the existing digest/queue tables;
its status and destination IDs record processing.
