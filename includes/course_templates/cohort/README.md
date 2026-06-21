# {{COURSE_NAME}}

> **Completion model:** {{COMPLETION_MODEL}} · **Delivery method:** {{DELIVERY_METHOD}} · **Course ID:** `{{COURSE_ID}}`

{{COURSE_DESCRIPTION}}

This is a **Cohort / Facilitated** course. Learners progress together through
facilitator-led sessions, and completion is based on attendance. This repository
holds the course's source content and deploys from the `main` branch; cohorts,
sessions, and attendance are managed in LSApp.

## What's in this repository

| File | Purpose |
|------|---------|
| `index.php` | The learner-facing landing page for the cohort. Replace its contents. |
| `styles.css` | A shared, accessible base stylesheet. Extend it; keep the contrast and focus styles. |
| `README.md` | This file — context for anyone who opens the repo. |
| `.github/workflows/lighthouse.yml` | Runs an automated accessibility audit on every push to `main`. |

## Getting started

1. Edit `index.php` — give the cohort a clear landing page and orientation.
2. Add session materials, agendas, and any supporting content alongside it. A
   folder per session (e.g. `session-01/`) keeps things tidy.
3. Commit to `main` — every push is auditable, reviewable, and reversible.

## Authoring tips

- This repo is the **content**, not the schedule: keep dates, rosters, and
  attendance in LSApp, and link learners here for materials.
- Pre-reading, slides (exported to accessible HTML or tagged PDF), and
  post-session resources all belong here.
- Name files so a facilitator picking up the course can find things fast.

## Local preview

Open `index.php` directly in a browser, or serve the folder so relative links
and the stylesheet resolve exactly as they will once deployed:

```bash
php -S localhost:8000   # then visit http://localhost:8000
```

## Accessibility

Every push to `main` runs an automated **Lighthouse accessibility audit**
(`.github/workflows/lighthouse.yml`), targeting a minimum score of **90%**. The
audit is reported but **non-blocking**. Check image alt text, colour contrast
(≥ 4.5:1), form labels, the page `lang` attribute, and a descriptive page title
— and make sure any slides or handouts you link are accessible too.

## Course team

{{COURSE_TEAM}}

---

*Scaffolded by LSApp on {{DATE}}.*
