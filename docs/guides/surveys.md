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
- trigger sync (also available to anyone from the course page's Feedback → Survey view)
- review imported question definitions

### Survey Report

The report page provides:

- aggregated results
- charted multiple-choice responses
- text response listings
- filters such as class code and date range

### CSV Export

Any authenticated user can export response data for offline analysis, from the
course page's Feedback → Survey view. Syncing first pulls anything submitted since the last
sync; there is a 60-second rate limit per survey.

## Typical Workflow

1. An Active course has a CHEFS form ID
2. The **Course Survey Sync** task adds a *pending* survey for it (hourly, or on
   demand — see below)
3. An admin configures the form secret and sets the survey to Active
4. The survey is synced
5. Staff review results in the report page

## Course Survey Sync

The `survey_course_sync` scheduled task (`tools/survey-course-sync.php`, hourly)
looks at every **Active** course with a CHEFS form ID and adds a `pending`
survey for any form that doesn't have one yet (#525). It only ever adds — an
existing survey's name, status and secret are left alone — so it is safe to run
as often as you like.

It skips, and reports, two cases that need fixing on the course itself:

- **Shared form ID** — two Active courses use the same CHEFS form. The survey is
  attached to the first course (by course ID); the others are listed.
- **Malformed form ID** — anything other than a lowercase UUID with no spaces.
  The course page finds its survey by the exact stored ID, so the sync won't
  guess at a cleaned-up version.

Super users can preview what a run would add, run it immediately, and see the
pending surveys waiting for a form secret at **Settings → Course Survey Sync**
(`/settings/survey-course-sync.php`). From the command line:

```bash
php tools/survey-course-sync.php --dry-run   # report only
php tools/survey-course-sync.php             # apply
```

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
