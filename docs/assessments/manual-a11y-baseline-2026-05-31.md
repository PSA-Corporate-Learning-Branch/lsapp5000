# Manual Accessibility Baseline — 2026-05-31

First execution of the [manual accessibility test plan](../development/manual-accessibility-test-plan.md). This is the **baseline results log** the plan's Part 4 template calls for; future per-release runs append entries in the same shape.

- **Date:** 2026-05-31
- **Tester:** Claude (tooling-assisted — Playwright driving the real keyboard + reading the DOM/accessibility tree)
- **Scope:** 14 representative surfaces (below)
- **Standard:** WCAG 2.2 AA · GOV.UK basic accessibility check

## What this baseline DID and DID NOT cover

A tooling-assisted agent can execute the **keyboard** and **content-quality** halves of the basic check rigorously, but **cannot** stand in for a human + real screen reader on the announcement half. Read this row honestly:

| Basic-check item | Covered here? | How |
|---|---|---|
| Keyboard: reachability, visible focus, no traps, skip link | ✅ | Automated keyboard harness (`npm run keyboard`, gating) + spot-checks |
| Keyboard: **logical focus order** | ✅ | No positive `tabindex` (harness) + tab-sequence vs DOM/visual order spot-checked |
| **Link text** quality (vague / duplicate / bare-URL) | ✅ | Swept all visible links across the 14 surfaces; judged out-of-context clarity |
| **Alt text** (meaningful / decorative / filenames) | ✅ | Swept all visible `<img>` for missing/filename/generic/redundant alt |
| **Form-label association** | ✅ | Swept all inputs/selects/textareas for `for`/wrapping/`aria-label`/`aria-labelledby` |
| Contrast | ➖ (separate) | Owned by axe (light/dark/forced) + Pa11y (dark) — see CI a11y docs |
| **Screen-reader announcement quality** (does it *sound* right, sensible reading order, dynamic updates *spoken*) | ❌ **NOT covered** | Needs a human with JAWS/NVDA/VoiceOver — see "Still needs a human SR pass" |

## Surfaces tested

Dashboard · Courses List · Course View · Course Edit · Classes List · Class Detail · People List · Person View · Search Results · Venues List · Teams · Newsletters Dashboard · Resource Review Create · LearningHub Partner Form

## Results — GOV.UK basic check

| # | Check | Result |
|---|---|---|
| 1 | Keyboard reachable / operable | ✅ Pass — all interactive elements reachable; navbar dropdown + modals keyboard-operable (harness 10/10) |
| 2 | Focus always visible | ✅ Pass — 2px focus ring on every control incl. form fields & EasyMDE (recent fixes) |
| 3 | Logical focus order | ✅ Pass — no positive `tabindex`; order follows DOM/visual order |
| 4 | No keyboard traps | ✅ Pass — modals trap+restore as intended; nothing else traps |
| 5 | Skip link | ✅ Pass — first Tab reveals it; Enter moves focus into `<main>` |
| 6 | Link text | ⚠️ **3 findings** (F-01…F-03 below) — automation can't see these |
| 7 | Alt text | ✅ Pass — no missing/filename/generic/redundant alt on any tested surface |
| 8 | Form-label association | ✅ Pass — every control labelled (the Pa11y placeholder-only gaps were fixed) |
| 9 | Dynamic announcements (structure) | ✅ htmx swaps update `#a11y-live`; flash/inline use `role="alert"`/`status` — *spoken* verification pending human SR |

## Findings

### F-01 — Date-only link text in the Classes table — **Minor — FIXED**
In the Classes table, each row's **date** was a link to the class (`class.php?id=…`) with the date as its only accessible name; the course name was a *separate* link in the next cell. Two classes on the same day produced two identical "Wed Jul 1" links to different destinations — ambiguous in a screen-reader link list.
**Fix applied (`classes.php`):** added `aria-label="<course name>, <date>"` to the date link (visible text unchanged). Links now read e.g. "Fierce Conversations, Mon Jun 15".

### F-02 — Duplicate "Requests" links on Person View — **Minor — FIXED**
The global header action button "Requests" → `/requests.php` (`includes/header.php`, shown on every page) collided on Person View with the person's "Requests" tab → `?tab=requests`. Same accessible name, different destinations; sighted users disambiguate by position, a SR link list does not.
**Fix applied (`includes/header.php`):** gave the header button `aria-label="Service requests"` (visible text "Requests" unchanged; satisfies WCAG 2.5.3 Label in Name since the name contains the visible text). Now distinct from the tab and clearer globally.

### F-03 — Navbar dropdown toggles use `href="#"` — **Info — reviewed, acceptable**
"Classes" / "Courses" / "More" navbar items are Bootstrap **dropdown toggles** (`data-bs-toggle="dropdown"`), distinct in role from the content links of the same name, and verified keyboard-operable (harness). Standard Bootstrap convention; not a defect.
**Note for the no-JS audit:** items that live *only* inside a JS dropdown are unreachable with JS disabled — worth confirming each such nav destination is also reachable by a plain link elsewhere (progressive-enhancement principle). Not validated in this pass.

## Still needs a human SR pass

The following can only be judged by a person listening to a real screen reader (per the [AT/browser matrix](../development/manual-accessibility-test-plan.md#part-2--assistive-technology--browser-matrix), prioritise JAWS+Chrome):

- Does the htmx tab-swap announcement (`#a11y-live`) actually get **spoken**, and at a sensible time (after the focused tab)?
- Are flash messages and form validation errors **announced**, not silent?
- Does the **reading order** make sense aurally (headings list, landmark navigation)?
- Are the EasyMDE editor and Bootstrap modals announced sensibly (role, name, state)?

## Sign-off

- **Keyboard + content-quality basic check:** Pass with 3 link-text findings (F-01 + F-02 fixed; F-03 reviewed — acceptable).
- **Blockers:** none.
- **Next:** schedule a human JAWS+Chrome pass on the items above; re-run this baseline per release on changed surfaces.
