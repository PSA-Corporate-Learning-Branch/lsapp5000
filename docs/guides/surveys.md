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

- survey list and reports: authenticated users
- survey config, sync, and export operations: admin-level actions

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
- trigger sync
- review imported question definitions

### Survey Report

The report page provides:

- aggregated results
- charted multiple-choice responses
- text response listings
- filters such as class code and date range

### CSV Export

Admins can export response data for offline analysis.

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
- [Courses and Classes](courses-and-classes.md)
