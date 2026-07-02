# Calendar and iCalendar Subscriptions

LSApp provides an in-app class calendar and live iCalendar feeds for Outlook, Apple Calendar, Google Calendar, and other calendar applications.

## Calendar View

Open **Classes** and choose the **Calendar** tab for a month view of scheduled classes.

- Green events are active, yellow events are pending, red events are inactive, and grey events are closed.
- Today is highlighted.
- A day shows up to three classes before an overflow link appears; the overflow link opens that day in the list.
- Select an event to open the class record.
- Use the month arrows to move between months.
- The sidebar **search**, **status**, and **enrolment** filters apply to the calendar too, so you can narrow it to just the classes you care about.

The dashboard also provides a week-at-a-glance view, and eligible course pages provide a calendar tab scoped to that course.

## iCalendar Subscriptions

Open `/documentation/ical-subscribe.php`, or select **Subscribe** from a class calendar or eligible course page.

Each subscription uses a private, per-user token. It does not contain an IDIR or network password. Tokens can be revoked individually and expire after a rolling 12 months.

Available scopes are:

- all upcoming classes
- one course
- courses staffed by one team

Create a subscription, copy the URL shown once, and add it to the calendar application using that application's internet-calendar subscription workflow. The subscription manager includes instructions for Outlook desktop, Outlook on the web, Apple Calendar, and Google Calendar.

Calendar applications refresh feeds on their own schedule, which may take several hours. Recreating the same subscription is unnecessary; revoke it only when the URL should stop working.

## Event Content and Times

Events include the course name, delivery method, venue or city, and a link to the LSApp class page. They exclude enrolment counts, item codes, street addresses, and attendee names.

Classes with usable start and end times become timed events converted from Vancouver time to UTC. Multi-day classes become one timed event per day. Classes without usable times become all-day events.

## Security and Publishing

Tokens are random, stored as SHA-256 hashes, scoped, revocable, and omitted from audit-trigger payloads. The public endpoint returns the same `404` response for unknown, revoked, expired, or inactive-user tokens.

`includes/ical_publish_service.php` rebuilds `feed-data.json` when a token is created or revoked and through the `ical_publish` scheduled task every five minutes. The public `ical/feed.php` endpoint reads only this artifact; it loads no application code and opens no database.

The artifact is rebuilt wholesale, so revoked or expired tokens disappear from the next publication and no per-token files require cleanup.

## Deployment

1. Create a storage publish directory and set `ICAL_PUBLISH_DIR`. Development defaults to `<STORAGE_DIR>/ical-publish`.
2. Copy `ical/feed.php`, `ical/index.php`, and `ical/web.config` into the publish directory.
3. Junction the NonSSO host's `/ical` path to that directory.
4. Grant the NonSSO application pool read-only access.
5. Set `ICAL_PUBLIC_URL` on the intranet application.
6. Run `php tools/migrate_calendar_tokens.php`.
7. Confirm the `ical_publish` scheduled task is enabled.

`feed-data.json` must not be directly downloadable. The shipped `web.config` blocks it and disables directory browsing. The public host requires no database or write access.

See [Production Deployment](../development/production-deployment.md#9-calendar-feed-publishing-ical-subscriptions) for the complete IIS setup.

## Troubleshooting

**No events appear:** Confirm the subscription scope has upcoming classes and wait for the calendar application's next refresh.

**Updates stopped:** Check whether the token was revoked or expired and whether the user is active.

**New class changes are missing from all feeds:** Check the `ical_publish` task and `ICAL_PUBLISH_DIR` permissions.

**The feed URL returns `404`:** Confirm `ICAL_PUBLIC_URL`, the NonSSO junction, and the token's status. Invalid tokens intentionally return the same response.

## Related

- [Classes](classes.md)
- [Courses](courses.md)
- [Venues](venues.md)
- [Scheduled Tasks](../reference/scheduled-tasks.md#calendar-feed-publisher)
