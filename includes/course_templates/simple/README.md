# {{COURSE_NAME}}

> **Completion model:** {{COMPLETION_MODEL}} · **Delivery method:** {{DELIVERY_METHOD}} · **Course ID:** `{{COURSE_ID}}`

{{COURSE_DESCRIPTION}}

This is a **Simple / Self-paced** course. Learners work through the content at
their own pace and self-certify completion. This repository is the single source
of truth for the course's content and deploys from the `main` branch.

## What's in this repository

| File | Purpose |
|------|---------|
| `index.php` | The course landing page — your starting point. Replace its contents. |
| `styles.css` | A shared, accessible base stylesheet. Extend it; keep the contrast and focus styles. |
| `README.md` | This file — context for anyone who opens the repo. |
| `.github/workflows/lighthouse.yml` | Runs an automated accessibility audit on every push to `main`. |

## Getting started

1. Edit `index.php` — give learners a clear landing page and entry point.
2. Add your content (HTML pages, `styles.css` tweaks, images, and any media)
   alongside it. Keep related assets together in folders.
3. Commit to `main` — every push is auditable, reviewable, and reversible.

## Authoring tips

- Write in plain, well-structured HTML: one `<h1>` per page, then `<h2>`/`<h3>`
  in order; use lists and tables for what they are.
- Put images in an `images/` folder and always give them meaningful `alt` text
  (or `alt=""` if purely decorative).
- Keep each topic on its own page and link between them, rather than one very
  long page.

## Local preview

Open `index.php` directly in a browser, or serve the folder so relative links
and the stylesheet resolve exactly as they will once deployed:

```bash
php -S localhost:8000   # then visit http://localhost:8000
```

## Accessibility

Every push to `main` runs an automated **Lighthouse accessibility audit**
(`.github/workflows/lighthouse.yml`), targeting a minimum score of **90%**. The
audit is reported but **non-blocking**, so treat a low score as a to-do, not a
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
