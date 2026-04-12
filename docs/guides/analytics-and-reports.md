# Analytics and Reports

This guide covers the reporting-style pages in LSApp: the dashboard, the presentation dashboard, saved-query reporting workflows, and related operational notes for analytics and content reporting.

## Dashboard

The dashboard at `/index.php` is the main landing page for authenticated users.

It shows:

- team cards with people avatars
- upcoming and recent classes
- a 12-month enrolment chart
- course/topic/delivery breakdowns
- partner and platform summaries
- a global search bar

Use it for:

- a quick branch health check
- spotting upcoming delivery volume
- checking team makeup and leadership visibility
- jumping into search

Related docs:

- [Courses and Classes](courses-and-classes.md)
- [People and Teams](people-and-teams.md)
- [Global Search](admin/search.md)

## Presentation Dashboard

The presentation dashboard at `/bythenumbers.php` is a full-screen, meeting-friendly version of branch metrics.

It is designed for:

- branch meetings
- executive briefings
- orientation sessions
- planning discussions

It emphasizes high-level counts and visual summaries rather than record-level work.

## Saved Queries and Exports

For custom reporting, the primary admin tool is **Saved Queries**.

Typical uses:

- export course or class slices as CSV/XLSX
- build ad hoc operational reports
- attach query output to newsletters
- validate data before or after sync

See:

- [Saved Queries](admin/saved-queries.md)
- [Saved Queries Reference](../reference/saved-queries.md)

## Sync-Driven Metrics

Many analytics views depend on the latest imported data. In practice, the quality of reporting depends on:

- current course sync data
- current enrolment sync data
- up-to-date people/team assignments
- maintained taxonomy values

If a dashboard number looks wrong, check:

1. [Data Sync](data-sync.md)
2. [People and Teams](people-and-teams.md)
3. [Taxonomy Management](admin/taxonomy.md)

## Documentation and Content Analytics Notes

Older documentation referred to in-app pages such as `/documentation/snowplow.php` and `/documentation/video-embedding-guide.php`. Those routes are not part of the current `documentation/` app.

Current state:

- Snowplow notes are documented in [Snowplow Guide](snowplow.md)
- video embedding guidance is documented in [Video Embedding Guide](video-embedding.md)
- the documentation browser at `/documentation/` is a GitHub-synced docs viewer, not a custom analytics microsite

See:

- [Documentation Hub](documentation-hub.md)
- [Snowplow Guide](snowplow.md)
- [Video Embedding Guide](video-embedding.md)

## Troubleshooting Reporting Issues

### Dashboard numbers look stale

Check whether the latest sync jobs ran successfully:

- [Data Sync](data-sync.md)
- [Scheduled Tasks](../reference/scheduled-tasks.md)

### A report is missing expected records

Check:

- filters on the page
- course/class status values
- taxonomy assignments
- whether the underlying sync imported the latest data

### Documentation search results are missing a page

The documentation browser depends on the `github_docs_sync` scheduled task and the `github_docs` table. See:

- [Documentation Hub](documentation-hub.md)
- [Scheduled Tasks](../reference/scheduled-tasks.md)

## Related

- [Administrator Guide](administrator-guide.md)
- [Data Sync](data-sync.md)
- [Saved Queries](admin/saved-queries.md)
- [Documentation Hub](documentation-hub.md)
