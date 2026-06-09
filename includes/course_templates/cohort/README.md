# {{COURSE_NAME}}

> **Course model:** {{COURSE_MODEL}} · **Delivery method:** {{DELIVERY_METHOD}} · **Course ID:** `{{COURSE_ID}}`

{{COURSE_DESCRIPTION}}

This is a **Cohort / Facilitated** course. Learners progress together through
facilitator-led sessions, and completion is based on attendance. This repository
holds the course's source content and deploys from the `main` branch; cohorts,
sessions, and attendance are managed in LSApp.

## Getting started

1. Replace `index.php` with the learner-facing landing page for the cohort.
2. Add session materials and any supporting content alongside it.
3. Commit to `main` — every push is auditable, reviewable, and reversible.

## Accessibility

Every push to `main` runs an automated **Lighthouse accessibility audit**
(`.github/workflows/lighthouse.yml`), targeting a minimum score of **90%**. The
audit is reported but non-blocking. Check image alt text, colour contrast (≥
4.5:1), form labels, the page `lang` attribute, and a descriptive page title.

## Course team

{{COURSE_TEAM}}

---

*Scaffolded by LSApp on {{DATE}}.*
