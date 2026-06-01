# Manual Accessibility Test Plan

**Status:** Active · **Standard:** WCAG 2.2 AA · **Owner:** whoever runs the release check
**Companion to:** the automated [accessibility testing assessment](../assessments/overall-technical/accessibility-testing-assessment-2026-05-30.md) and the [CI/CD a11y section](ci-cd.md#accessibility-testing).

---

## Why this exists

Automated tooling catches roughly **half** of WCAG issues by volume. Our automated layer is strong — axe-core across 137 routes in light / dark / forced-colors (`npm run axe`), plus a keyboard & focus-management harness (`npm run keyboard`) that drives Tab / Enter / Escape and asserts on `document.activeElement`. But three things **only a human** can judge:

1. **What a screen reader actually announces** — does the spoken output make sense, in a sensible order?
2. **Whether alt text and link text are *meaningful*** — automation confirms they *exist*, not that they're *useful* ("click here", "image123.png" pass automation, fail users).
3. **Reading / focus order makes sense to a person** — not just "no positive tabindex".

This plan is the manual half. It is deliberately structured on the **[GOV.UK basic accessibility check](https://www.gov.uk/service-manual/helping-people-to-use-your-service/testing-for-accessibility)** (keyboard, link text, contrast, alt text, form-label association) so it stays quick and repeatable.

### What the automated harness already covers (don't re-test by hand)

`scripts/keyboard-audit.js` already gates these, so the manual pass can assume them and focus elsewhere:

- every interactive element is Tab-reachable and shows a visible focus ring;
- no positive `tabindex`; no keyboard traps (outside intended modals);
- focus is preserved across htmx `hx-swap` (tab/calendar navigations);
- htmx tab swaps update the persistent `#a11y-live` polite region with a context message (WCAG 4.1.3) — automation confirms the region *updates*; the manual SR pass confirms it's actually *spoken*;
- Bootstrap modals trap focus and restore it on Escape; the navbar dropdown opens/closes by keyboard;
- the skip link moves focus into `<main>`;
- key landmarks/controls expose roles + non-empty accessible names.

The manual pass **verifies the lived experience** of the above with a real screen reader, and judges the things automation can't (announcement quality, alt/link-text meaning, reading order).

---

## When to run

| Trigger | Scope |
|---|---|
| **Each release** | The GOV.UK basic check (Part 3) on every **surface that changed** this release. |
| **New page / new interaction pattern** | Full keyboard protocol (Part 1) + at least one screen-reader pass (Part 2) on the new surface. |
| **Quarterly** | One full pass across the representative surface set (the pages in `scripts/keyboard-pages.js` plus any high-traffic page) on the **primary** AT pair (JAWS + Chrome). |

Log every run in Part 4 (copy the template into a dated file under `docs/assessments/` or the release notes). Findings become tickets — link them in the log.

---

## Part 1 — Keyboard-only protocol

Unplug / ignore the mouse. Using **only** Tab, Shift+Tab, Enter, Space, Arrow keys, Escape:

1. **Reach everything.** Tab through the whole page. Every link, button, form field, tab, and menu item must be reachable.
2. **Focus is always visible.** You can always see where you are (the app uses a 2px outline — see `assets/css/basic.css`). *Automated-covered, but eyeball it on new components.*
3. **Order makes sense.** Focus moves in a logical reading order (roughly left-to-right, top-to-bottom; sidebar → main, not jumping around).
4. **Everything is operable.** Activate each control from the keyboard — buttons (Enter/Space), links (Enter), tabs/dropdowns (Enter + arrows), date fields (type a date), checkboxes/radios (Space/arrows).
5. **No traps.** You can always Tab back out of any component. Modals are the *intended* exception: Tab cycles inside, Escape closes and returns focus to where you were.
6. **Dynamic updates land focus sensibly.** After an htmx tab/calendar switch, focus stays on the control you used (don't get dumped to the top of the page). After opening/closing a modal or menu, focus is where you'd expect.
7. **Skip link.** First Tab on a page reveals "Skip to main content"; Enter jumps focus past the nav into the main content.

> A keyboard failure is almost always also a screen-reader failure. Fix keyboard first.

---

## Part 2 — Assistive-technology / browser matrix

Prioritised by real-world usage (WebAIM Screen Reader Survey #10). Cover **top to bottom**; do P1 every time a SR pass is called for, add P2/P3 for quarterly or high-risk surfaces.

| Priority | Screen reader | Browser | OS | Notes |
|---|---|---|---|---|
| **P1** | **JAWS** | **Chrome** | Windows | Most-used primary combo (~25%). The default for our SR pass. |
| **P1** | **NVDA** | **Chrome** | Windows | ~21%. Free — use if JAWS is unavailable. |
| **P2** | **NVDA** | **Firefox** | Windows | ~10%. Catches Firefox-specific a11y-tree differences. |
| **P2** | **VoiceOver** | **Safari** | macOS | ~7%. The macOS reality check; built in (Cmd+F5). |
| **P3** | VoiceOver | Safari | iOS | Mobile / touch exploration — only for mobile-relevant surfaces. |

**Screen-reader pass — what to listen for** (not just "does it work"):

- **Headings:** pull up the heading list (NVDA `H` / VoiceOver rotor). Is there exactly one `<h1>`? Do headings describe the structure and not skip levels?
- **Landmarks:** navigate by landmark (banner / navigation / main / contentinfo). Is the main content reachable as `main`?
- **Links & buttons:** pull up the links list. Does each link make sense **out of context**? ("Edit course" good; "Edit" / "here" bad.)
- **Forms:** Tab through; every field must announce its **label**, its **type/state**, and any **error**. Submit an invalid form — are errors announced and associated with their field?
- **Images:** informative images announce meaningful alt; decorative images are silent (not "image" / filename).
- **Dynamic content:** trigger an htmx swap, a flash message, a modal. Is the change **announced** (live region) or does it happen silently?
- **Tables:** are row/column headers announced when navigating cells?

---

## Part 3 — Per-surface GOV.UK basic check (the repeatable checklist)

Run this on each **changed surface** per release. Mark Pass / Fail / N/A. A single Fail = a ticket.

| # | Check | How to test | Result |
|---|---|---|---|
| 1 | **Keyboard** | Part 1 protocol on this surface. | ☐ |
| 2 | **Link text** | Every link makes sense out of context (no "click here", no bare URLs, no duplicate text pointing to different places). | ☐ |
| 3 | **Contrast** | Text and UI meet AA (covered by axe in light/dark/forced-colors, but eyeball new custom colours, badges, charts, and any image-of-text). | ☐ |
| 4 | **Alt text** | Informative images have meaningful alt; decorative images have empty `alt=""` (or are CSS/background); icons that convey meaning have an accessible name; icon-only buttons have `aria-label`. | ☐ |
| 5 | **Form labels** | Every input/select/textarea has a programmatically-associated `<label>` (or `aria-label`/`aria-labelledby`); required fields and errors are conveyed in text, not colour alone. | ☐ |
| 6 | **Reading order** | Screen-reader reading order and keyboard focus order match the visual order and make sense. | ☐ |
| 7 | **Dynamic announcements** | htmx swaps, flash messages, and validation errors are announced to a screen reader — not silent. Tab swaps update `#a11y-live` (verify it's *spoken*, not just present); flash/inline messages use `role="alert"`/`role="status"`; new htmx surfaces that change content should call `htmxAnnounce()`. | ☐ |

---

## Part 4 — Results log template

Copy this block per run. Keep completed logs with the release (release notes or a dated file under `docs/assessments/`).

> **First baseline run:** [`docs/assessments/manual-a11y-baseline-2026-05-31.md`](../assessments/manual-a11y-baseline-2026-05-31.md) — tooling-assisted keyboard + content-quality pass over 14 surfaces (the screen-reader announcement half still needs a human).

```markdown
### Manual a11y check — <YYYY-MM-DD> — <release / PR ref>

- **Tester:** <name>
- **Scope:** <surfaces tested, e.g. "course.php, classes.php (htmx tabs changed)">
- **AT/browser used:** <e.g. JAWS 2024 + Chrome 124 / Windows 11>
- **Keyboard protocol (Part 1):** Pass / Fail
- **GOV.UK basic check (Part 3):**
  | Surface | Keyboard | Link text | Contrast | Alt text | Form labels | Read order | Announce |
  |---|---|---|---|---|---|---|---|
  | <page> | ✓/✗ | ✓/✗ | ✓/✗ | ✓/✗ | ✓/✗ | ✓/✗ | ✓/✗ |

- **Findings → tickets:**
  - [ ] <issue> — severity <blocker/major/minor> — <ticket link>
- **Notes:** <e.g. "VoiceOver did not announce the flash message — needs aria-live">
```

---

## Severity guide (for triaging findings)

- **Blocker** — a task cannot be completed with keyboard or screen reader (unreachable control, trap, unlabeled required field, form that can't be submitted).
- **Major** — task is completable but seriously degraded (illogical reading order, silent dynamic update, meaningless link text on a primary action).
- **Minor** — cosmetic or low-impact (slightly awkward announcement, redundant alt text).

Blockers fix before release; majors get a ticket and a target; minors get a backlog ticket.

---

## References

- GOV.UK — [Testing for accessibility](https://www.gov.uk/service-manual/helping-people-to-use-your-service/testing-for-accessibility)
- WebAIM — [Keyboard accessibility](https://webaim.org/techniques/keyboard/) · [Screen Reader Survey #10](https://webaim.org/projects/screenreadersurvey10/)
- W3C/WAI — [WCAG 2.2 AA](https://www.w3.org/WAI/standards-guidelines/wcag/)
- Our accessibility statement: [`docs/reference/statement-on-a11y.md`](../reference/statement-on-a11y.md)
