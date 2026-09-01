# Surveys

This guide covers the **Surveys** subsystem at `/surveys/`.

## What It Is For

The surveys area connects course evaluation forms in CHEFS to LSApp reporting.

Use it to:

- review which surveys exist
- configure a course’s CHEFS form secret and status
- sync question definitions and responses
- view response reports
- export filtered response data

## Access

- survey list, reports, **syncing responses, and CSV export**: any authenticated user
- survey configuration (the edit page, including the CHEFS form secret): admin
- a full re-sync, which can rewrite the stored question set: super

Sync and export are open to everyone **by design** (#476). Facilitators need
evaluation results in the room, right after a session — waiting for an admin or
for the automatic sync means the review never happens. There is no per-facilitator
scoping: any authenticated user can sync and export any survey, including the
free-text comments. That is a deliberate decision, not an oversight: the report
page has always been readable by every authenticated user, so the export is the
same data in a different container. Please don't narrow it without asking.

## Main Screens

### Survey List

The list shows available surveys with:

- status
- response counts
- course links
- last sync information

### Survey Edit

Admins use the edit page to:

- activate/deactivate a survey
- store or update the CHEFS form secret
- trigger sync (also available to anyone from the course page's Survey tab)
- review imported question definitions

### Survey Report

The report page provides:

- aggregated results
- charted multiple-choice responses
- text response listings
- filters such as class code and date range

### CSV Export

Any authenticated user can export response data for offline analysis, from the
course page's Survey tab. Syncing first pulls anything submitted since the last
sync; there is a 60-second rate limit per survey.

## Typical Workflow

1. A course has a `CHEFSFormID`
2. A survey record exists or is imported
3. An admin configures the form secret
4. The survey is synced
5. Staff review results in the report page

## Troubleshooting

### Sync fails

Check:

- form ID
- form secret
- CHEFS availability
- whether the form is published and accessible

### No responses appear

Check whether:

- the sync actually ran
- the right survey is selected
- report filters are hiding data

## Related

- [Surveys Reference](../reference/surveys.md)
- [Courses](courses.md)
