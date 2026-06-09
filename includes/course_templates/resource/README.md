# {{COURSE_NAME}}

> **Course model:** {{COURSE_MODEL}} · **Delivery method:** {{DELIVERY_METHOD}} · **Course ID:** `{{COURSE_ID}}`

{{COURSE_DESCRIPTION}}

This is a **Resource** — public reference content. It requires no sign-in, no
enrollment, and tracks no completion. Use it for job aids, reference material,
and documentation that should be freely available. This repository holds the
source content and deploys from the `main` branch to the public site.

## Getting started

1. Replace `index.php` with your public landing page.
2. Add your reference content alongside it.
3. Commit to `main` — every push is auditable, reviewable, and reversible.

## Accessibility

Public content especially should be accessible to everyone. Every push to `main`
runs an automated **Lighthouse accessibility audit**
(`.github/workflows/lighthouse.yml`), targeting a minimum score of **90%**. The
audit is reported but non-blocking. Check image alt text, colour contrast (≥
4.5:1), form labels, the page `lang` attribute, and a descriptive page title.

## Maintained by

{{COURSE_TEAM}}

---

*Scaffolded by LSApp on {{DATE}}.*
