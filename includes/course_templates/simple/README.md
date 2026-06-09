# {{COURSE_NAME}}

> **Course model:** {{COURSE_MODEL}} · **Delivery method:** {{DELIVERY_METHOD}} · **Course ID:** `{{COURSE_ID}}`

{{COURSE_DESCRIPTION}}

This is a **Simple / Self-paced** course. Learners work through the content at
their own pace and self-certify completion. This repository holds the course's
source content; it is the single source of truth and deploys from the `main`
branch.

## Getting started

1. Replace `index.php` with your course landing page.
2. Add your content (HTML/CSS, and any media) alongside it.
3. Commit to `main` — every push is auditable, reviewable, and reversible.

## Accessibility

Every push to `main` runs an automated **Lighthouse accessibility audit**
(`.github/workflows/lighthouse.yml`), targeting a minimum score of **90%**. The
audit is reported but non-blocking, so treat a low score as a to-do, not a
broken build. Common things it checks:

| Check | What to do |
|-------|-----------|
| Image alt text | Give every `<img>` a meaningful `alt` (or `alt=""` if decorative) |
| Colour contrast | Keep text contrast at or above 4.5:1 |
| Form labels | Associate every input with a `<label>` |
| Page language | Set `<html lang="en">` |
| Page title | Give every page a descriptive `<title>` |

## Course team

{{COURSE_TEAM}}

---

*Scaffolded by LSApp on {{DATE}}.*
