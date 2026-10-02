# Creating Surveys

> **Status: stub.** This is a starting point — flesh out the CHEFS-specific
> steps and screenshots as the team refines the survey workflow.

Course feedback surveys are built in **CHEFS** (the [Common Hosted Forms
Service](https://submit.digital.gov.bc.ca/)). Once a survey exists in CHEFS you
link it to a course by pasting its **form ID** into the **Survey ID (CHEFS form
ID)** field on the course edit page. That connection powers the course's
**Feedback → Survey** view and the response reports in the Surveys sub-app.

## 1. Build the form in CHEFS

1. Sign in to CHEFS with your IDIR.
2. Create a new form (or copy an existing course-feedback template).
3. Add your questions, then **publish** a version — an unpublished form cannot
   receive responses.

## 2. Find the form ID

The form ID is the UUID that identifies the form in CHEFS. The most reliable way
to read it:

- Open the form in CHEFS (Manage Form / Submissions).
- Copy the `f=` value from the address bar, e.g.
  `…/app/form/manage?f=`**`a1b2c3d4-0000-0000-0000-abcdef123456`** — the bolded
  UUID is the form ID.

## 3. Connect it to the course

1. Open the course in LSApp and click **Edit Course**.
2. Paste the form ID into **Survey ID (CHEFS form ID)** (under *Course
   identifiers*) and save.
3. The course's **Feedback → Survey** view now renders, and the survey is picked up by the
   Surveys sub-app for syncing responses.

## Related

- [Surveys](surveys.md) — the Surveys sub-app: config, API sync, response
  reports, and CSV export.
