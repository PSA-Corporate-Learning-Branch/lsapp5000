# Newsletter and Campaign Emailer

The newsletter emailer at `/newsletters/` is a dedicated sub-app for composing and sending email campaigns to managed subscriber lists. It has its own templating system, subscriber management, campaign tracking, scheduling, and audit capabilities.

This is completely separate from the [Automatic Email Notifications](auto-email-system.md) system, which handles event-triggered system emails. Both deliver through the BC Government's Common Hosted Email Service (CHES).

The newsletter system uses a separate SQLite database (`newsletters.db`) to avoid lock contention during high-volume sends.

## Emailer Dashboard

Navigate to **Emailer** from the main navigation to see all newsletters and one-off email lists.

The dashboard shows a table of all newsletters and one-off emails with:

- **Name** and description
- **Type** — Newsletter (recurring) or One-off (single send)
- **Recipients** — active subscriber count
- **Campaigns** — number of email sends
- **Status** — active or inactive badge
- **Actions** — dropdown with Dashboard, Send, Import CSV, Sync, Edit, and Delete options

The sidebar provides:

- **Search** by name or description
- **Type filter** — All, Newsletters, One-off Emails
- **Create New** buttons for Newsletter and One-off Email (superadmin)
- **Email Templates** link for managing newsletter HTML templates
- **Subscriber Audit** controls (see below)

## Creating a Newsletter

Click **Newsletter** or **One-off Email** in the sidebar to create a new email list.

**Newsletter** — for recurring campaigns with a persistent subscriber list. Configuration includes:

- **Name and description**
- **API Configuration** (optional) — for automated subscriber sync from BC Government Digital Forms (CHEFs):
  - Form ID (UUID)
  - API Username
  - API Password (stored encrypted)
  - API Base URL
- **Email Tracking** — optional tracking pixel URL for open tracking
- **Email Template** — select a newsletter HTML template to wrap around content
- **Feature Image URL** — banner image displayed at the top of emails

If API credentials are not provided, subscribers are managed manually via CSV import and the web UI.

**One-off Email** — for a single send to an imported list. Same configuration minus the API sync fields. The workflow is: create the email list, import recipients via CSV, compose and send.

## Newsletter Dashboard

Click a newsletter name to open its dashboard. This is the central hub for managing a specific newsletter's subscribers and campaigns.

The dashboard shows:

- **Summary cards** — active subscribers, unsubscribed count, total all-time, campaigns sent, and (if any) pending reconfirmation count with stage breakdown
- **List Activity (Last 12 Months)** — monthly table showing subscriptions, removals, and net change per month
- **Recent Audit Removals** — subscribers removed by the automated audit process, with reasons
- **Recent Campaigns** — table of past sends with subject, status, recipient count, and date

The sidebar provides:

- **Lookup Email** — search for a specific subscriber to check their status, audit flag, reconfirmation stage, and subscription date. Results show action buttons to remove or reactivate.
- **Add Subscriber** — enter an email address to add manually
- **Import CSV** — link to the CSV import page
- **Export Active (CSV)** — download the current active subscriber list

## Subscriber Management

### Adding Subscribers

There are three ways to add subscribers:

1. **Manual add** — type an email address in the sidebar of the newsletter dashboard and click Add. If the email was previously unsubscribed, it is reactivated.

2. **CSV Import** — navigate to the Import CSV page from the newsletter dashboard or the Actions dropdown.

   Upload a CSV file (maximum 5 MB) containing email addresses. The system automatically detects the email column by scanning header names for common patterns (Email, Email Address, E-mail, Mail, Subscriber, etc.). The email column can be in any position; other columns are ignored.

   The import process:
   - New emails are added as active subscribers
   - Previously unsubscribed emails are reactivated
   - Duplicates (already active) are skipped
   - Invalid email addresses are reported
   - All operations are recorded in subscription history

   A results summary shows counts for processed, new, reactivated, and skipped/invalid entries.

3. **API Sync** — if the newsletter has CHEFs API credentials configured, click **Sync** to pull in new submissions from the linked form. The sync compares form submissions against existing subscribers and adds any new emails.

### Removing Subscribers

- **Search and remove** — use the Lookup Email field in the sidebar, find the subscriber, and click Remove
- **Permanent delete** — superadmins see a delete button that permanently removes the subscriber record (not just unsubscribes)
- **Audit removal** — the automated subscriber audit removes inactive/terminated employees (see below)

### Subscription History

Every subscription change (subscribe, unsubscribe, delete, audit removal) is recorded in the `subscription_history` table with:

- The email address
- The action taken
- A timestamp
- The source (manual, CSV import, API sync, audit)
- The actor (who performed the action)

This history is visible on the newsletter dashboard in the List Activity table and can be exported.

## Composing and Sending

From the newsletter dashboard or the Actions dropdown, click **Send** to compose an email.

The compose page uses the standard sidebar layout:

**Sidebar** contains:
- **Subscriber count** and **estimated sending time** as widget cards
![Subscriber count and estimated sending time widget cards](../screenshots/email/newsletter-send-subscribers.png)
- **Template** selector — choose a newsletter HTML template
- **Attachment** — optionally attach a saved query's CSV output (with parameter fields if the query requires them)
- **Schedule** controls — send date/time, repeat frequency, day, and time for scheduled/recurring sends
- **Pending Campaigns** — any incomplete or scheduled campaigns for this newsletter

**Main content** contains:
- **From** — sender email address
- **Subject** — the email subject line
- **Content (Markdown)** — write the email body in Markdown with the EasyMDE editor. Content is rendered to HTML and wrapped in the selected template.
- **Preview** and **Send Immediately** buttons

### Previewing

Click **Preview** to see exactly what will be sent:

- Rendered HTML email in an iframe
- Subject line, from address, and recipient count
- Attachment filename and size (if applicable)
- Expandable list of all recipient email addresses
- Estimated sending time

Review the preview carefully. Once you are satisfied, click **Send Newsletter Now** to begin sending.

### Saved Query CSV Attachments

When composing, you can attach the results of a saved query as a CSV file:

![Saved query CSV attachment controls in the compose sidebar](../screenshots/email/newsletter-send-attachment.png)

1. Select a saved query from the **Attachment** dropdown in the sidebar
2. If the query has parameters, fill them in (the parameter fields appear below the dropdown)
3. The query runs at send time for fresh data
4. The CSV is attached to each outgoing email as a standard email attachment

This is useful for attaching reports, data extracts, or distribution lists alongside a newsletter. See [Saved Queries](admin/saved-queries.md) for more on saved queries.

### Scheduling a Send

Instead of sending immediately, you can schedule a newsletter for future delivery using the **Schedule** section in the sidebar:

![Schedule controls for setting send date, repeat frequency, and time](../screenshots/email/newsletter-send-schedule.png)

1. Set the **Send Date & Time** — when the email should go out
2. Optionally set a **Repeat** frequency (weekly, biweekly, monthly) with a day and time for recurring sends
3. Click **Schedule Send**

The campaign is created with a `scheduled` status and appears in the Pending Campaigns section with a clock icon and the scheduled date. Emails are not queued until the scheduled time — the subscriber list and any attached saved query CSV are evaluated fresh when the schedule fires.

**Recurring campaigns**: After each scheduled send completes, the system automatically creates the next campaign with the computed next date. The cycle continues until you manually cancel a future campaign.

**Processing**: A cron job (`tools/process-scheduled-campaigns.php`) checks for due campaigns every 5-15 minutes. When a campaign is due, it queues the emails for processing by the existing queue processor. Two-step cron setup:

```
# Check for due scheduled campaigns
*/15 * * * * cd /path/to/lsapp5000 && php tools/process-scheduled-campaigns.php >> storage/sync/logs/scheduled-campaigns.log 2>&1

# Process queued emails (existing)
* * * * * cd /path/to/lsapp5000 && php newsletters/process_email_queue.php >> storage/sync/logs/newsletter-queue.log 2>&1
```

### Incomplete Campaigns

If there are campaigns that were paused, interrupted, or scheduled for future delivery, they appear in the sidebar's Pending Campaigns section. Scheduled campaigns show the scheduled date; others show send progress. You can navigate to the campaign monitor to resume paused campaigns.

## Campaign Monitor

After clicking **Send Newsletter Now**, you are redirected to the campaign monitor. This page shows real-time progress as emails are sent in batches.

The monitor displays:

- **Status badge** — pending, processing, paused, completed, cancelled, or failed
- **Progress bar** — percentage complete with sent/remaining counts
- **Stats cards** — total, sent, pending, and failed counts
- **Activity log** — real-time log of batch processing with timestamps, success/error messages

### Controls

- **Start** — begin sending (shown when status is pending)
- **Pause** — stop sending after the current batch completes. Unsent emails remain in the queue.
- **Resume** — continue sending from where it was paused
- **Retry Failed** — reset failed emails to pending and restart sending
- **Cancel** — stop the campaign entirely. Unsent emails are marked as cancelled.
- **Refresh** — manually refresh the status display

Emails are sent in batches of up to 30 at a time, with a 60-second interval between batches. This rate limiting prevents overwhelming the CHES API and ensures reliable delivery.

### How Sending Works

The campaign monitor uses browser-based progressive sending:

1. The compose page creates a campaign record and queues individual email rows (one per subscriber)
2. The monitor page sends batches by making requests to the API controller
3. Each batch processes up to 30 pending emails, sending each one via CHES
4. The controller updates the queue status (sent/failed) and returns results
5. The monitor updates the progress display and starts the next batch after 60 seconds
6. When all emails are sent (or cancelled), the campaign is marked complete

If you close the browser during sending, the campaign is paused. Return to the campaign monitor to resume.

## Campaign Details

After a campaign completes, click **Details** in the campaign history to see:

- Full delivery statistics (sent, failed, pending, cancelled counts)
- Sending duration (time from first to last email sent)
- Stacked progress bar showing the breakdown
- List of failed emails with error messages (if any)
- HTML content preview
- Attachment information

## Newsletter Email Templates

Navigate to **Emailer > Email Templates** (from the sidebar) to manage the HTML templates that wrap around newsletter content. These are distinct from the automatic email notification templates managed at `/emails/`.

Newsletter templates use these placeholders:

- `{{newsletter_name}}` — the newsletter's name
- `{{subject}}` — the email subject line
- `{{content}}` — the rendered Markdown content (main body)
- `{{feature_image}}` — the feature image URL
- `{{#feature_image}}...{{/feature_image}}` — conditional block that only renders if a feature image is configured

Templates can be marked as the default, which means they are auto-selected when composing a new send for any newsletter that does not have a specific template configured.

Superadmins can create, edit, preview, and delete newsletter templates. Each template stores the full HTML with inline CSS for email client compatibility.

## Subscriber Audit

The subscriber audit system automatically verifies newsletter subscriber email addresses against the PSA demographic API to ensure they belong to active government employees.

### How It Works

The audit checks the `EMPL_STATUS` field from the demographic API:

- **Active (`A`)** — subscriber passes, audit flag is cleared
- **Inactive (`I`), Terminated (`T`), Retired (`R`), Deceased (`D`), Leave (`L`), Suspended (`S`)** — subscriber is automatically unsubscribed with the status code recorded as the audit flag
- **Not found** — subscriber is unsubscribed with `not_found` flag

Only `@gov.bc.ca` addresses on `type='newsletter'` lists are audited. One-off email lists and non-government addresses are skipped entirely.

### Running the Audit

There are two ways to run the audit:

**1. Automated (CLI)** — designed for hourly cron:

```
0 * * * * cd /path/to/lsapp5000 && php tools/newsletter-subscriber-audit.php >> storage/sync/logs/subscriber-audit.log 2>&1
```

Each run processes 15 emails with 300ms delays between API requests. Configurable via flags:

- `--batch=N` — emails per run (default: 15)
- `--delay=N` — seconds between requests (default: 0.3)
- `--stale-days=N` — re-audit interval (default: 30)
- `--dry-run` — preview without changes

**2. Manual (UI)** — the **Run Audit Batch** button in the Emailer dashboard sidebar. Superadmins can click this to run a small batch (5 emails) immediately and see results inline, including which subscribers were confirmed active and which were removed.

### Audit Visibility

The Emailer dashboard sidebar shows:

- **Audited count** — how many active subscribers have been verified out of the total auditable
- **Removed by audit count** — how many have been unsubscribed by the audit process
- **Recent removals** — list of recently removed emails with reasons (e.g., "EMPL_STATUS: Terminated", "No record found in demographic API")

The newsletter dashboard also shows recent audit removals specific to that newsletter, with dates and reasons.

### Audit Columns

On the `subscriptions` table in `newsletters.db`:

- `last_audited_at` — timestamp of the last API check
- `audit_flag` — null (clean), `not_found`, or the `EMPL_STATUS` value (e.g., `I`, `T`)

These are visible when looking up a subscriber in the newsletter dashboard sidebar.

## Subscriber Re-Confirmation

The re-confirmation system complements the demographic API audit by catching subscribers who are still active government employees but have stopped reading. It applies a rolling 6-month confirmation cycle to all `newsletter`-type lists (one-off sends are not affected).

### How It Works

After a subscriber has been on a list for 6 months without confirming, the system progressively prompts them across consecutive campaign sends:

1. **First ask (stage 1)** — a green banner is injected at the top of the email: *"Still reading? Click here to confirm your subscription."* The subscriber's status is recorded as "Asked" on the dashboard.

2. **Warning (stage 2)** — if the subscriber doesn't click the confirmation link before the next campaign send, the banner changes to amber: *"Action required: confirm your subscription to keep receiving this newsletter. If you don't confirm, you will be removed."*

3. **Unsubscribe (stage 3)** — if the subscriber still hasn't confirmed by the next send, they are automatically unsubscribed. Instead of the newsletter content, they receive a final notice explaining they've been removed, with a link to the CHEFs subscription form (if configured) so they can re-subscribe if they choose.

At any point during stages 1 or 2, clicking the confirmation link immediately resets the 6-month clock. The subscriber returns to normal status and won't be prompted again for another 6 months.

### Confirmation Link

The confirmation link in the email banner points to `/newsletters/confirm.php?token=...`. This is a public page — no IDIR authentication is required, since the link is clicked from an email. The page:

- Validates the token (64-character hex string)
- Checks it hasn't expired (90-day token lifetime)
- Resets the subscriber's confirmation clock
- Shows a branded success page

### Safeguards

- **24-hour guard** — if two campaigns are sent within 24 hours, the system will not double-advance a subscriber's stage. They see the same banner both times.
- **Per-newsletter** — re-confirmation is tracked independently per newsletter. A subscriber on two lists can be at different stages on each.
- **Resubscription resets the clock** — if a subscriber is unsubscribed by re-confirmation and later re-subscribes (via manual add, CSV import, or CHEFs form sync), their `confirmed_at` date is reset and the 6-month cycle starts fresh.

### Dashboard Visibility

When any active subscribers are pending re-confirmation, a **Pending Reconfirmation** card appears on the newsletter dashboard with a warning border, showing:

- Total count of subscribers in the re-confirmation flow
- Breakdown by stage (e.g., "12 asked, 3 final warning")

The subscriber lookup in the sidebar also shows a badge indicating the re-confirmation stage:

- **Reconfirm: Asked** (info badge) — stage 1, first prompt sent
- **Reconfirm: Final Warning** (warning badge) — stage 2, last chance

### Re-Confirmation Columns

On the `subscriptions` table in `newsletters.db`:

- `confirmed_at` — when the subscriber last confirmed (initially seeded from `created_at`)
- `reconfirm_stage` — `0` (confirmed/not due), `1` (first ask sent), `2` (warning sent)
- `reconfirm_token` — the confirmation token included in banner links
- `reconfirm_token_created_at` — when the token was generated (for 90-day expiry)

### Migration

```
php tools/migrate_reconfirmation.php
```

Adds the four columns, seeds `confirmed_at` for existing subscribers, and creates indexes. Idempotent — safe to run multiple times.

## Cross-References

- CHES credentials are configured in [Application Settings](admin/settings.md)
- Saved queries for CSV attachments are created in [Saved Queries](admin/saved-queries.md)
- The automatic email notification system is separate — see [Automatic Email Notifications](auto-email-system.md)
- The people audit (a related but separate process) is covered in [People and Teams](people-and-teams.md)
