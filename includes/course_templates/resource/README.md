# {{COURSE_NAME}}

> **Completion model:** {{COMPLETION_MODEL}} · **Delivery method:** {{DELIVERY_METHOD}} · **Course ID:** `{{COURSE_ID}}`

{{COURSE_DESCRIPTION}}

This is a **Resource** — public reference content. It requires no sign-in, no
enrollment, and tracks no completion. Use it for job aids, reference material,
and documentation that should be freely available. This repository holds the
source content and deploys from the `main` branch to the public site.

## What's in this repository

| File | Purpose |
|------|---------|
| `index.php` | The public landing page. Replace its contents. |
| `styles.css` | A shared, accessible base stylesheet. Extend it; keep the contrast and focus styles. |
| `README.md` | This file — context for anyone who opens the repo. |
| `.github/workflows/lighthouse.yml` | Runs an automated accessibility audit on every push to `main`. |

## Getting started

1. Edit `index.php` — make it a clear, scannable entry point to the resource.
2. Add your reference content alongside it. Group related pages and assets into
   folders and link between them.
3. Commit to `main` — every push is auditable, reviewable, and reversible.

## Authoring tips

- This is **public** — write for a reader who arrives with no context and no
  account, and avoid anything internal-only.
- Favour scannable structure: clear headings, short sections, and lists over
  walls of text.
- Keep images in an `images/` folder with meaningful `alt` text, and prefer
  real text over text baked into images.

## Local preview

Open `index.php` directly in a browser, or serve the folder so relative links
and the stylesheet resolve exactly as they will once deployed:

```bash
php -S localhost:8000   # then visit http://localhost:8000
```

## Accessibility

Public content especially should be accessible to everyone. Every push to `main`
runs an automated **Lighthouse accessibility audit**
(`.github/workflows/lighthouse.yml`), targeting a minimum score of **90%**. The
audit is reported but **non-blocking**. Check image alt text, colour contrast
(≥ 4.5:1), form labels, the page `lang` attribute, and a descriptive page title.

## Maintained by

{{COURSE_TEAM}}

---

*Scaffolded by LSApp on {{DATE}}.*
