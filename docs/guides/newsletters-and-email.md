# Newsletters and Email

This guide covers the two email systems in the application: event-driven email notifications (triggered automatically by actions like partner approvals) and the newsletter system (for composing and sending email campaigns to subscriber lists). Both systems deliver email through the BC Government's Common Hosted Email Service (CHES).

## Email Notification System

### How It Works

The email notification system sends templated emails when specific events occur in the application. Emails are triggered by code, not by users pressing "send" -- they fire automatically when the triggering action happens (e.g., a partner request is submitted, a partner is approved).

The flow is:

1. An event occurs (e.g., a new partner request)
2. The code calls `triggerEmailEvent()` with the event name and context data
3. The system finds all active templates for that event
4. For each template, it resolves recipients, renders the subject and body with placeholder values, and sends via CHES
5. The result (sent, failed, or skipped) is logged to `email_log`

Emails never block the action that triggered them. If CHES is down or not configured, the email is logged as "skipped" and the original action completes normally.

### Managing Templates

Navigate to **Emailer > Email Templates** (superadmin only) to manage notification templates.

![Email templates list grouped by event trigger](../screenshots/email-templates.png)

The template list shows:

- Templates grouped by event trigger (e.g., `partner.requested`, `partner.approved`)
- Each template's name, recipient type, active status, send count, and last sent date
- A rendered preview of the HTML body

### Editing a Template

Click a template to open the editor.

![Email template editor with subject, body, and placeholder reference](../screenshots/email-template-edit.png)

Editable fields:

- **Name** -- human-readable template name
- **Subject** -- email subject line, supports `{{placeholder}}` tokens
- **HTML Body** -- the HTML email body with `{{placeholder}}` tokens
- **Plain Text Body** -- fallback text version
- **Recipient Type** -- how recipients are resolved:
  - **Function** -- sends to everyone assigned to a specific organizational function
  - **Superusers** -- sends to all active superadmins
  - **Submitter** -- sends to the person who triggered the event (from context)
  - **Dynamic** -- recipients are provided by the triggering code
- **Function Group** -- when recipient type is "Function", selects which function's members receive the email
- **From Email** -- sender address
- **Active** -- toggle to enable/disable without deleting

A reference panel on the right lists the available `{{placeholder}}` tokens for each event trigger, so you know what values you can use in the subject and body.

### Email Log

Navigate to **Emailer > Email Templates > Log** to see a history of all send attempts.

![Email log with filterable send history](../screenshots/email-log.png)

The log shows:

- **Event trigger** that caused the send
- **Recipients** (email addresses)
- **Subject** (rendered, with placeholders replaced)
- **Status** -- sent, failed, or skipped
- **CHES transaction ID** (for sent emails)
- **Timestamp**

Each row is expandable to show the full rendered body preview, error messages (for failures), and the complete context JSON that was used for rendering.

Filter by event trigger, status, and date range. The log is paginated at 50 entries per page.

### Email Redirect for Testing

To divert all outbound emails (both notifications and newsletters) to a test address instead of actual recipients, set the `CHES_REDIRECT_EMAILS` configuration:

In `config.local.php`:

```php
define('CHES_REDIRECT_EMAILS', 'tester@gov.bc.ca, dev@gov.bc.ca');
```

When active:

- All emails go to the redirect list instead of the resolved recipients
- The subject line is prefixed with `[TEST -> original@recipient.ca]` so you can see who would have received it
- The email log still records the original recipients (not the redirect addresses)
- Remove the setting to resume normal delivery

This is essential for development and staging environments to prevent accidentally emailing real users.

## Newsletter System

The newsletter system at `/newsletters/` manages email campaigns with subscriber lists. It uses a separate SQLite database (`newsletters.db`) to avoid lock contention during high-volume sends.

### Emailer Dashboard

Navigate to **Emailer** from the main navigation to see all newsletters and one-off email lists.

The dashboard shows a table of all newsletters and one-off emails with:

- **Name** and description
- **Type** -- Newsletter (recurring) or One-off (single send)
- **Recipients** -- active subscriber count
- **Campaigns** -- number of email sends
- **Status** -- active or inactive badge
- **Actions** -- dropdown with Dashboard, Send, Import CSV, Sync, Edit, and Delete options

The sidebar provides:

- **Search** by name or description
- **Type filter** -- All, Newsletters, One-off Emails
- **Create New** buttons for Newsletter and One-off Email (superadmin)
- **Email Templates** link for managing newsletter HTML templates
- **Subscriber Audit** controls (see below)

### Creating a Newsletter

Click **Newsletter** or **One-off Email** in the sidebar to create a new email list.

**Newsletter** -- for recurring campaigns with a persistent subscriber list. Configuration includes:

- **Name and description**
- **API Configuration** (optional) -- for automated subscriber sync from BC Government Digital Forms (CHEFs):
  - Form ID (UUID)
  - API Username
  - API Password (stored encrypted)
  - API Base URL
- **Email Tracking** -- optional tracking pixel URL for open tracking
- **Email Template** -- select a newsletter HTML template to wrap around content
- **Feature Image URL** -- banner image displayed at the top of emails

If API credentials are not provided, subscribers are managed manually via CSV import and the web UI.

**One-off Email** -- for a single send to an imported list. Same configuration minus the API sync fields. The workflow is: create the email list, import recipients via CSV, compose and send.

### Newsletter Dashboard

Click a newsletter name to open its dashboard. This is the central hub for managing a specific newsletter's subscribers and campaigns.

The dashboard shows:

- **Summary cards** -- active subscribers, unsubscribed count, total all-time, campaigns sent
- **List Activity (Last 12 Months)** -- monthly table showing subscriptions, removals, and net change per month
- **Recent Audit Removals** -- subscribers removed by the automated audit process, with reasons
- **Recent Campaigns** -- table of past sends with subject, status, recipient count, and date

The sidebar provides:

- **Lookup Email** -- search for a specific subscriber to check their status, audit flag, and subscription date. Results show action buttons to remove or reactivate.
- **Add Subscriber** -- enter an email address to add manually
- **Import CSV** -- link to the CSV import page
- **Export Active (CSV)** -- download the current active subscriber list

### Subscriber Management

#### Adding Subscribers

There are three ways to add subscribers:

1. **Manual add** -- type an email address in the sidebar of the newsletter dashboard and click Add. If the email was previously unsubscribed, it is reactivated.

2. **CSV Import** -- navigate to the Import CSV page from the newsletter dashboard or the Actions dropdown.

   Upload a CSV file (maximum 5 MB) containing email addresses. The system automatically detects the email column by scanning header names for common patterns (Email, Email Address, E-mail, Mail, Subscriber, etc.). The email column can be in any position; other columns are ignored.

   The import process:
   - New emails are added as active subscribers
   - Previously unsubscribed emails are reactivated
   - Duplicates (already active) are skipped
   - Invalid email addresses are reported
   - All operations are recorded in subscription history

   A results summary shows counts for processed, new, reactivated, and skipped/invalid entries.

3. **API Sync** -- if the newsletter has CHEFs API credentials configured, click **Sync** to pull in new submissions from the linked form. The sync compares form submissions against existing subscribers and adds any new emails.

#### Removing Subscribers

- **Search and remove** -- use the Lookup Email field in the sidebar, find the subscriber, and click Remove
- **Permanent delete** -- superadmins see a delete button that permanently removes the subscriber record (not just unsubscribes)
- **Audit removal** -- the automated subscriber audit removes inactive/terminated employees (see below)

#### Subscription History

Every subscription change (subscribe, unsubscribe, delete, audit removal) is recorded in the `subscription_history` table with:

- The email address
- The action taken
- A timestamp
- The source (manual, CSV import, API sync, audit)
- The actor (who performed the action)

This history is visible on the newsletter dashboard in the List Activity table and can be exported.

### Composing and Sending

From the newsletter dashboard or the Actions dropdown, click **Send** to compose an email.

The compose page shows:

- **From** -- sender email address (defaults to `donotreply_psa@gov.bc.ca`)
- **Subject** -- the email subject line (required)
- **Email Template** -- select a newsletter template from the dropdown. Templates wrap around your content with branded headers, footers, and styling. A default template is auto-selected if one is configured.
- **Content (Markdown)** -- write the email body in Markdown. The content is rendered to HTML and wrapped in the selected template. A Markdown editor (EasyMDE) provides formatting toolbar and preview.
- **Attach Query Results (CSV)** -- optionally attach a saved query's CSV output to each email (see below)

**Subscriber count and estimated sending time** are displayed at the top: emails are sent at 30 per minute, so 300 subscribers would take approximately 10 minutes.

#### Previewing

Click **Preview** to see exactly what will be sent:

- Rendered HTML email in an iframe
- Subject line, from address, and recipient count
- Attachment filename and size (if applicable)
- Expandable list of all recipient email addresses
- Estimated sending time

Review the preview carefully. Once you are satisfied, click **Send Newsletter Now** to begin sending.

#### Saved Query CSV Attachments

When composing, you can attach the results of a saved query as a CSV file:

1. Select a saved query from the **Attach Query Results** dropdown
2. If the query has parameters, fill them in (the form reloads to show parameter fields)
3. The query runs at send time for fresh data
4. The CSV is attached to each outgoing email as a standard email attachment

This is useful for attaching reports, data extracts, or distribution lists alongside a newsletter. See [Admin and Settings](admin-and-settings.md) for more on saved queries.

#### Scheduling a Send

Instead of sending immediately, you can schedule a newsletter for future delivery:

1. Click **Schedule for later** to expand the scheduling options
2. Set the **Send Date & Time** -- when the email should go out
3. Optionally set a **Repeat** frequency (weekly, biweekly, monthly) with a day and time for recurring sends
4. Click **Schedule Send**

The campaign is created with a `scheduled` status and appears in the Incomplete Campaigns section with a clock icon and the scheduled date. Emails are not queued until the scheduled time -- the subscriber list and any attached saved query CSV are evaluated fresh when the schedule fires.

**Recurring campaigns**: After each scheduled send completes, the system automatically creates the next campaign with the computed next date. The cycle continues until you manually cancel a future campaign.

**Processing**: A cron job (`tools/process-scheduled-campaigns.php`) checks for due campaigns every 5-15 minutes. When a campaign is due, it queues the emails for processing by the existing queue processor. Two-step cron setup:

```
# Check for due scheduled campaigns
*/15 * * * * cd /path/to/lsapp5000 && php tools/process-scheduled-campaigns.php >> storage/sync/logs/scheduled-campaigns.log 2>&1

# Process queued emails (existing)
* * * * * cd /path/to/lsapp5000 && php newsletters/process_email_queue.php >> storage/sync/logs/newsletter-queue.log 2>&1
```

#### Incomplete Campaigns

If there are campaigns that were paused, interrupted, or scheduled for future delivery, they appear as a warning card on the compose page. Scheduled campaigns show the scheduled date; others show send progress. You can navigate to the campaign monitor to resume paused campaigns.

### Campaign Monitor

After clicking **Send Newsletter Now**, you are redirected to the campaign monitor. This page shows real-time progress as emails are sent in batches.

The monitor displays:

- **Status badge** -- pending, processing, paused, completed, cancelled, or failed
- **Progress bar** -- percentage complete with sent/remaining counts
- **Stats cards** -- total, sent, pending, and failed counts
- **Activity log** -- real-time log of batch processing with timestamps, success/error messages

#### Controls

- **Start** -- begin sending (shown when status is pending)
- **Pause** -- stop sending after the current batch completes. Unsent emails remain in the queue.
- **Resume** -- continue sending from where it was paused
- **Retry Failed** -- reset failed emails to pending and restart sending
- **Cancel** -- stop the campaign entirely. Unsent emails are marked as cancelled.
- **Refresh** -- manually refresh the status display

Emails are sent in batches of up to 30 at a time, with a 60-second interval between batches. This rate limiting prevents overwhelming the CHES API and ensures reliable delivery.

#### How Sending Works

The campaign monitor uses browser-based progressive sending:

1. The compose page creates a campaign record and queues individual email rows (one per subscriber)
2. The monitor page sends batches by making requests to the API controller
3. Each batch processes up to 30 pending emails, sending each one via CHES
4. The controller updates the queue status (sent/failed) and returns results
5. The monitor updates the progress display and starts the next batch after 60 seconds
6. When all emails are sent (or cancelled), the campaign is marked complete

If you close the browser during sending, the campaign is paused. Return to the campaign monitor to resume.

### Campaign Details

After a campaign completes, click **Details** in the campaign history to see:

- Full delivery statistics (sent, failed, pending, cancelled counts)
- Sending duration (time from first to last email sent)
- Stacked progress bar showing the breakdown
- List of failed emails with error messages (if any)
- HTML content preview
- Attachment information

### Newsletter Email Templates

Navigate to **Emailer > Email Templates** (from the sidebar) to manage the HTML templates that wrap around newsletter content. These are distinct from the event-driven email notification templates.

Newsletter templates use these placeholders:

- `{{newsletter_name}}` -- the newsletter's name
- `{{subject}}` -- the email subject line
- `{{content}}` -- the rendered Markdown content (main body)
- `{{feature_image}}` -- the feature image URL
- `{{#feature_image}}...{{/feature_image}}` -- conditional block that only renders if a feature image is configured

Templates can be marked as the default, which means they are auto-selected when composing a new send for any newsletter that does not have a specific template configured.

Superadmins can create, edit, preview, and delete newsletter templates. Each template stores the full HTML with inline CSS for email client compatibility.

## Subscriber Audit

The subscriber audit system automatically verifies newsletter subscriber email addresses against the PSA demographic API to ensure they belong to active government employees.

### How It Works

The audit checks the `EMPL_STATUS` field from the demographic API:

- **Active (`A`)** -- subscriber passes, audit flag is cleared
- **Inactive (`I`), Terminated (`T`), Retired (`R`), Deceased (`D`), Leave (`L`), Suspended (`S`)** -- subscriber is automatically unsubscribed with the status code recorded as the audit flag
- **Not found** -- subscriber is unsubscribed with `not_found` flag

Only `@gov.bc.ca` addresses on `type='newsletter'` lists are audited. One-off email lists and non-government addresses are skipped entirely.

### Running the Audit

There are two ways to run the audit:

**1. Automated (CLI)** -- designed for hourly cron:

```
0 * * * * cd /path/to/lsapp5000 && php tools/newsletter-subscriber-audit.php >> storage/sync/logs/subscriber-audit.log 2>&1
```

Each run processes 15 emails with 300ms delays between API requests. Configurable via flags:

- `--batch=N` -- emails per run (default: 15)
- `--delay=N` -- seconds between requests (default: 0.3)
- `--stale-days=N` -- re-audit interval (default: 30)
- `--dry-run` -- preview without changes

**2. Manual (UI)** -- the **Run Audit Batch** button in the Emailer dashboard sidebar. Superadmins can click this to run a small batch (5 emails) immediately and see results inline, including which subscribers were confirmed active and which were removed.

### Audit Visibility

The Emailer dashboard sidebar shows:

- **Audited count** -- how many active subscribers have been verified out of the total auditable
- **Removed by audit count** -- how many have been unsubscribed by the audit process
- **Recent removals** -- list of recently removed emails with reasons (e.g., "EMPL_STATUS: Terminated", "No record found in demographic API")

The newsletter dashboard also shows recent audit removals specific to that newsletter, with dates and reasons.

### Audit Columns

On the `subscriptions` table in `newsletters.db`:

- `last_audited_at` -- timestamp of the last API check
- `audit_flag` -- null (clean), `not_found`, or the `EMPL_STATUS` value (e.g., `I`, `T`)

These are visible when looking up a subscriber in the newsletter dashboard sidebar.

## CHES Configuration

Both the notification system and the newsletter system require CHES to be configured for email delivery. If CHES is not configured:

- Notification emails are logged as "skipped"
- Newsletter sends will fail with an error

CHES credentials are configured in [Admin and Settings](admin-and-settings.md) under Settings > CHES Email. The configuration requires:

- Token Endpoint (OAuth2 URL)
- API Base URL
- Client ID
- Client Secret (stored encrypted)

A **Test Connection** button sends a test email to verify the integration.

## Cross-References

- CHES and demographic API credentials are configured in [Admin and Settings](admin-and-settings.md)
- Saved queries for CSV attachments are created in [Admin and Settings](admin-and-settings.md)
- Organizational functions used for email routing are managed in [People and Teams](people-and-teams.md)
- The people audit (a related but separate process) is covered in [People and Teams](people-and-teams.md)
