# Email Log

The **Email Log** tab (`Settings > Email Notifications > Email Log`) shows a filterable history of every email send attempt in the system. Use it to verify that events are triggering correctly, troubleshoot delivery failures, and audit who received what.

## Log Table

Each row in the log represents one send attempt:

| Column | Description |
|--------|-------------|
| Date | Timestamp of the send attempt |
| Event | The event trigger that caused the email (e.g., `partner.requested`, `course.change.comment`) |
| Template | The template slug used for rendering |
| Subject | The rendered subject line (with placeholders already replaced) |
| Recipients | Comma-separated email addresses that received the email |
| Status | Delivery outcome — see statuses below |
| Details | Expandable section with full context |

## Statuses

| Status | Meaning |
|--------|---------|
| `sent` | Successfully delivered via CHES |
| `failed` | CHES returned an error — check the error message in the expanded details |
| `skipped` | CHES not configured, template inactive, or no recipients resolved |
| `queued` | Placed in the async email queue, awaiting processing |
| `deferred` | Waiting for a ten-minute change-request summary or the [daily digest](daily-digest.md) |

## Filtering

The filter bar above the table offers four controls:

| Filter | Options |
|--------|---------|
| Event | Dropdown of all distinct event triggers that appear in the log |
| Status | All, Sent, Failed, Skipped |
| From date | Start of date range (inclusive) |
| To date | End of date range (inclusive) |

Click **Filter** to apply, or **Clear** to reset all filters. Filters are preserved in the URL query string, so filtered views can be bookmarked or shared.

## Expanded Details

Click **Expand** on any row to reveal additional information:

| Field | Description |
|-------|-------------|
| CHES TX | The CHES transaction ID (for sent emails) — useful for cross-referencing with CHES support |
| Error | The specific error message (for failed or skipped emails) |
| Sent by | The IDIR of the user whose action triggered the email |
| Preview | The first portion of the rendered email body |
| Context | The full JSON object of placeholder values used for rendering — shows exactly what data was available at send time |

## Pagination

The log is paginated at 50 entries per page. Navigation controls appear at the bottom when there are multiple pages, showing the current page within a window of surrounding page numbers.

## Common Troubleshooting

**All emails show as "skipped"**: CHES is not configured. Go to the [CHES Email](ches-configuration.md) tab and enter credentials.

**Template sends show "failed"**: Expand the row to see the CHES error. Common causes: expired credentials, rate limit exceeded, invalid recipient address.

**Expected email not in the log**: Check that the template is active on the [Email Templates](templates.md) tab. Inactive templates are silently skipped and produce no log entry.

**Email shows "deferred" instead of "sent"**: Change-request notifications wait for a fixed ten-minute window, then produce one summary per person and request. Daily-digest recipients receive that summary in their [daily digest](daily-digest.md). Other deferred events follow the normal end-of-day digest schedule. Several source log entries can contribute to one delivered summary.

## Related

- [CHES Configuration](ches-configuration.md) — credential setup for email delivery
- [Email Templates](templates.md) — manage template active status
- [Email Schema](../../reference/email/schema.md) — `email_log` table structure and columns
