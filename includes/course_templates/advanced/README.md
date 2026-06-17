# {{COURSE_NAME}}

> **Completion model:** {{COMPLETION_MODEL}} · **Delivery method:** {{DELIVERY_METHOD}} · **Course ID:** `{{COURSE_ID}}`

{{COURSE_DESCRIPTION}}

This is an **Advanced / Requirements** course. It is self-paced, but completion
is **earned**, not self-certified: a quiz, a **SCORM** package, or an **H5P**
activity determines when a learner is done. This repository holds the course's
source content and the graded activity, and deploys from the `main` branch.

## What's in this repository

| File | Purpose |
|------|---------|
| `index.php` | The course landing page — your starting point. Replace its contents. |
| `styles.css` | A shared, accessible base stylesheet. Extend it; keep the contrast and focus styles. |
| `README.md` | This file — context for anyone who opens the repo. |
| `.github/workflows/lighthouse.yml` | Runs an automated accessibility audit on every push to `main`. |

## Getting started

1. Edit `index.php` — introduce the course and link learners to the activity.
2. Add your content and the **completion activity** (see below) alongside it.
3. Commit to `main` — every push is auditable, reviewable, and reversible.

## Choosing a completion requirement

Pick the mechanism that fits the learning, and keep its files together in a
clearly named folder:

- **Quiz** — a self-contained, accessible HTML/JS quiz, or an embedded form.
  Good for knowledge checks; easiest to author and keep accessible.
- **SCORM** — a packaged SCORM module when you need standardised tracking.
  Drop the unpacked package in a `scorm/` folder and link to its entry point.
- **H5P** — interactive content (branching scenarios, interactive video, drag
  and drop). Export the `.h5p`, place it in an `h5p/` folder, and embed it.

Whichever you choose, make sure the activity itself meets the accessibility bar
below — interactive content is the easiest place to lose keyboard and
screen-reader users.

## Local preview

Open `index.php` directly in a browser, or serve the folder so relative links,
the stylesheet, and any packaged activity resolve as they will once deployed:

```bash
php -S localhost:8000   # then visit http://localhost:8000
```

## Accessibility

Every push to `main` runs an automated **Lighthouse accessibility audit**
(`.github/workflows/lighthouse.yml`), targeting a minimum score of **90%**. The
audit is reported but **non-blocking**, so treat a low score as a to-do, not a
broken build. Beyond the basics — alt text, colour contrast (≥ 4.5:1), form
labels, page `lang`, and a descriptive `<title>` — pay particular attention to
your quiz, SCORM, or H5P activity: it must be fully keyboard-operable and
announce state changes to assistive technology.

## Course team

{{COURSE_TEAM}}

---

*Scaffolded by LSApp on {{DATE}}.*
