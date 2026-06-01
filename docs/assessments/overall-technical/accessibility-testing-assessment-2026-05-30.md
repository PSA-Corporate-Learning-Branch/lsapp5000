# Accessibility Testing Assessment — State of the Art & Recommendations

**Date:** 2026-05-30
**Scope:** Where our automated accessibility (a11y) testing stands, what the wider field considers best-in-class as of 2026, and a prioritized set of additions tuned to this stack.
**Stack context:** PHP / server-rendered, Bootstrap 5.3, progressively-enhanced htmx, minimal JS, light + dark color modes. Automated axe-core audits run via Playwright across 137 routes in both color modes, tagged WCAG 2.1 AA + best-practice, gating the (manual) CI run. Manual testing is on the roadmap.

> **Sourcing note.** The "state of the art" section is drawn from a multi-source research pass (25 sources fetched, 110 claims extracted, 25 adversarially verified — 23 confirmed, 2 refuted and dropped). Authoritative sources (W3C/WAI, WebAIM, GOV.UK, Deque, peer-reviewed ACM) are cited inline. Percentages are directional; see [Caveats](#caveats-read-before-quoting-numbers).

---

## Executive summary

Our automated layer is genuinely strong — axe-core across 137 routes in light **and** dark, gating CI, is ahead of most teams, and dropping the redundant Lighthouse a11y category was the right call. But the field is unanimous on one point: **automation is necessary and never sufficient.** Automated engines catch roughly **half** of issues by volume; the rest — keyboard operation, focus management, screen-reader announcement of dynamic updates, meaningful alt text, sensible reading order — require manual and assistive-technology testing.

The highest-leverage next steps for *this* stack are concentrated, not sprawling:

1. **Add `wcag22aa` to the axe tag list** — we are not currently running the WCAG 2.2 rules axe-core already supports (one-line gap, verified against our own code).
2. **Add a forced-colors / Windows High Contrast pass** to the audit — a distinct dimension from our light/dark contrast work, and a frequent Bootstrap breakage point.
3. **Stand up the manual test pass + assistive-technology matrix** (already on the roadmap) using GOV.UK's basic-check structure and the real-world AT/browser pairs.
4. **Add keyboard + focus-management tests for htmx flows** — our progressive-enhancement DOM swaps are the single most likely place to fail accessibility, and exactly what automation cannot see.

Lower down: a second automation engine (Pa11y / IBM Equal Access) is defensible; real-screen-reader-in-CI (Guidepup) is likely overkill for a near-zero-custom-JS app.

---

## Current state — what we already do well

- **axe-core via Playwright, 137 routes, light + dark color modes, CI-gating.** This is a mature automated baseline. Testing both color modes catches contrast regressions most teams miss.
- **Lighthouse a11y dropped as redundant.** Correct: Lighthouse's accessibility category is a subset of axe-core's ruleset (it runs axe under the hood). Removing it reduces noise without losing coverage.
- **Coverage recently expanded** (120 → 137 audited routes; see the a11y page-coverage work of 2026-05-30), with seed fixtures verified to render fatal-free.

### Known limitations of the current setup (from internal analysis)

The automated suite only observes the **static initial render** of each page. It does not exercise:
- interactive states (open modals, expanded menus, htmx-swapped fragments);
- form **error/validation** states (forms are audited empty);
- **empty states** (each page audited with one seeded row);
- focus order, focus traps, or focus movement after a dynamic update.

These are not axe shortcomings — they are the inherent boundary of static automated scanning, and they map directly onto the field's consensus about where manual testing is mandatory.

---

## State of the art (2026)

### The layered model: automation is necessary but not sufficient

Every authority agrees automated testing alone cannot certify accessibility. WebAIM states plainly that *"absence of detected errors does not indicate that a page is accessible or conformant."* GOV.UK's Service Manual makes **both** automated and manual testing a binding obligation for government services: *"you'll miss some issues if you only do automated testing."*

- WebAIM Million methodology — <https://webaim.org/projects/million/>
- GOV.UK testing for accessibility — <https://www.gov.uk/service-manual/helping-people-to-use-your-service/testing-for-accessibility>

### How much can automation catch?

- Deque's current published figure is **~57% of WCAG issues by volume** (2021 study, ~13,000 pages, ~300,000 issues). Deque *also* markets "up to 80%" on the axe DevTools product page — a guided/assisted-coverage claim, not an engine measurement; the discrepancy is the subject of an open issue (#4415).
- The older **"30–40% of success criteria"** framing still circulates and is not wrong — it counts automatable *criteria* rather than *issue volume*. Different metric, same conclusion: automation is roughly a half-measure.
- axe-core 57% / issue #4415 — <https://github.com/dequelabs/axe-core/issues/4415>

**Baseline is not improving.** The February 2026 WebAIM Million found **95.9%** of top-million home pages have *automatically detectable* WCAG 2 failures, up from 94.8% in 2025 — reversing ~6 years of gradual gains.

### Engines disagree — one tool is not enough

A peer-reviewed ACM SIGACCESS ASSETS '22 study compared axe-core, IBM Equal Access, Pa11y, and the A11y Machine and found *"very poor"* inter-rater reliability (Gwet's AC2) at the element level — each tool flags issues the others miss. Mature programs therefore run **more than one engine**.

- ASSETS '22 inter-rater reliability study — <https://dl.acm.org/doi/fullHtml/10.1145/3517428.3550395>

### Standards landscape: WCAG 2.2 is the operative target

- **WCAG 2.2** has been a W3C Recommendation since **5 October 2023**, adding **9 new success criteria** over 2.1 (and removing 4.1.1 Parsing). New AA criteria of note: **2.4.11 Focus Not Obscured (Minimum)**, **2.5.7 Dragging Movements**, **2.5.8 Target Size (Minimum)**, **3.3.8 Accessible Authentication (Minimum)**; new A criteria: **3.2.6 Consistent Help**, **3.3.7 Redundant Entry**.
- **WCAG 3** is an **incomplete draft** (new Working Draft 2026-03-03; independent estimates put final Recommendation ~2029). W3C is explicit: *"WCAG 3 will not supersede WCAG 2 and WCAG 2 will not be deprecated for at least several years after WCAG 3 is finalized."* **Build on 2.2; do not wait for 3.**
- All current legal frameworks (Section 508, EN 301 549) reference WCAG 2.x.
- New in WCAG 2.2 — <https://www.w3.org/WAI/standards-guidelines/wcag/new-in-22/>
- WCAG 3 intro — <https://www.w3.org/WAI/standards-guidelines/wcag/wcag3-intro/>

Several 2.2 criteria (**2.5.8 Target Size**, **2.4.11 Focus Not Obscured**, **3.3.8 Accessible Authentication**) are **partially automatable**, so moving the axe tagset to WCAG 2.2 buys real coverage immediately.

### Newer automated techniques worth knowing

- **Forced-colors / Windows High Contrast** testing via the `forced-colors` CSS media feature (`active` / `none`). A standardized dimension *distinct* from light/dark contrast. Guidance: make small legibility tweaks only — do **not** build a separate design for it. Bootstrap components, custom borders, and icon-only buttons commonly break here. Playwright supports `forcedColors: 'active'` as a context option.
  - MDN forced-colors — <https://developer.mozilla.org/en-US/docs/Web/CSS/@media/forced-colors>
- **Automated screen-reader testing.** **Guidepup** drives *real* VoiceOver (macOS) and NVDA (Windows) and can assert on actual spoken output (`lastSpokenPhrase()`, spoken-phrase snapshots) — testing what users *hear*, not just the DOM. **Guidepup Virtual Screen Reader** simulates SR output over the DOM for Jest/Vitest/Storybook unit tests. Both are explicitly positioned as a **supplement** to real screen readers and real users, never a replacement.
  - Guidepup — <https://www.guidepup.dev/>
  - Virtual Screen Reader — <https://github.com/guidepup/virtual-screen-reader>

### Manual testing best practice

- **Keyboard-only testing is mandatory.** WebAIM: *"Testing with a keyboard is an essential part of any accessibility evaluation."* It is the only way to validate tab order, focus traps, modal/menu focus management, and Focus Not Obscured — exactly the areas a DOM-swapping htmx app is most likely to break.
  - WebAIM keyboard techniques — <https://webaim.org/techniques/keyboard/>
- **Structure the manual pass on GOV.UK's "basic accessibility check"**: keyboard access, descriptive link text, color contrast, meaningful alt text, correct form-label association.
- **Assistive-technology / browser matrix — prioritize by real usage** (WebAIM Screen Reader Survey #10, fielded Dec 2023–Jan 2024). Top primary combinations:

  | AT + Browser | Share of users |
  |---|---|
  | JAWS + Chrome | 24.7% |
  | NVDA + Chrome | 21.3% |
  | JAWS + Edge | 11.4% |
  | NVDA + Firefox | 10.0% |
  | VoiceOver + Safari | 7.0% |

  Overall SR usage: NVDA 65.6%, JAWS 60.5%, VoiceOver 43.9%, Narrator 37.3% (users run multiple; totals exceed 100%). Mobile (VoiceOver/iOS, TalkBack/Android) is surveyed separately and shifts mobile priorities.
  - WebAIM SR Survey #10 — <https://webaim.org/projects/screenreadersurvey10/>

---

## Recommendations (prioritized for this stack)

### Tier A — high-leverage, realistic, do next

1. ✅ **Done (2026-05-31): added `wcag22a`/`wcag22aa` to the axe tagset, and `target-size` (SC 2.5.8) is now GATING.** Adding the 2.2 tags activated `target-size`; it was wired **advisory** while assessed. On re-measurement the audit reports **zero** target-size violations across all 408 route/mode combinations — the small Bootstrap controls either clear 24px or meet the SC's spacing exception (which axe-core 4.11 applies correctly), so there was nothing to remediate. `ADVISORY_RULES` in `scripts/axe-audit.js` is now **empty** and every axe violation gates, completing automatable WCAG 2.2 AA coverage. (Caveat: desktop-viewport only. Focus Not Obscured and Accessible Authentication remain largely manual.)
2. ✅ **Done (2026-05-31): added a forced-colors / High Contrast pass.** The audit now runs three modes — `light`, `dark`, `forced-colors` (Playwright `forcedColors: 'active'`). See `COLOR_MODES` / `contextOptionsForMode()` in `scripts/axe-audit.js`.
3. ✅ **Done (2026-05-31): stood up the manual test pass + AT matrix.** See [`docs/development/manual-accessibility-test-plan.md`](../../development/manual-accessibility-test-plan.md) — GOV.UK basic-check structure, AT/browser matrix (JAWS+Chrome, NVDA+Chrome, NVDA+Firefox, VoiceOver+Safari), per-release cadence on changed surfaces, severity guide, and a results-logging template that feeds findings to tickets.
4. ✅ **Done (2026-05-31): added automated keyboard + focus-management tests.** `scripts/keyboard-audit.js` (`npm run keyboard`, page set in `scripts/keyboard-pages.js`) drives the keyboard and asserts on `document.activeElement` + the accessibility tree: focus reachability/visibility, no positive tabindex, no traps, skip link, roles/names, **focus preservation across htmx `hx-swap`**, and modal/dropdown focus management. Wired into `axe.yml` (and thus CI full) and `run-a11y-local.sh`. Standing this up immediately caught four real keyboard bugs axe could not: a non-functioning skip link, focus dumped to `<body>` after every htmx tab swap, no focus ring on any form control, and no focus ring on the EasyMDE editor — all now fixed. *(Still manual: asserting the live-region **announcement** of dynamic updates — see the manual plan's screen-reader pass.)*
5. **Fail-on-unexpected-skip guard** in the axe harness. The runner currently treats HTTP 403/500 as a silent skip; a missing fixture can drop a page from coverage while the run still reports "pass." Make skips beyond a known baseline fail (or loudly warn).

### Tier B — worth considering, weigh the cost

6. ✅ **Done (2026-05-31): added Pa11y (HTML CodeSniffer) as an advisory second engine.** `scripts/pa11y-audit.js` (`npm run pa11y`), WCAG2AA, same routes, **non-gating** (`PA11Y_GATING=1` to flip), wired into `axe.yml` (`continue-on-error`) and `run-a11y-local.sh`. The inter-rater-reliability thesis held: the baseline flagged 366 errors across 45 pages — a real mix axe passed — now **fully triaged to 0**. (1) 271 `placeholder`-only form controls with no `<label>`/`aria-label` (axe misses these — they're in collapsed `<details>`/modals; HTML CodeSniffer flags them regardless) → **fixed** with real `aria-label`s. (2) 13 `H32.2` "no submit button" → **verified false-positives**, suppressed in `IGNORE_CODES`. (3) 82 `G18` contrast → the high-value find: because **Pa11y renders in dark mode** (puppeteer default), it caught real **dark-mode** contrast failures axe passed in every mode — `text-danger` asterisks (3.41:1 on the dark body), a `bg-info` badge (1.96:1), `text-success`/`text-primary` markers, and the dashboard's `opacity-50` muted classes — all **fixed at the source** (per-mode `.text-danger` in `basic.css` + `learninghub/style.css`, `-emphasis`/`-subtle` variants, opacity removed); ~54 EasyMDE decorative-separator false-positives excluded via `hideElements`. Net: a genuine WCAG 1.3.1/1.4.3 win across both colour modes the primary engine never caught. Advisory because the report is a triage queue, not a gate. (IBM Equal Access — heavier — remains unstarted.)

### Tier C — likely overkill for us right now

- **Guidepup real-screen-reader-in-CI** — needs macOS/Windows runners and pays off most for custom-JS widgets; a documented **manual** SR pass gives most of the value for a near-zero-custom-JS htmx app.
- **Virtual Screen Reader** — targets JS component unit-test workflows we largely don't have.
- **Storybook a11y addon** — we have no Storybook.

---

## Governance

- **Target WCAG 2.2 AA** (current operative standard; referenced by all live legal frameworks).
- **Publish an accessibility statement** (a [statement doc](../../reference/statement-on-a11y.md) already exists — keep it current with the standard and known gaps).
- **Jurisdiction:** as a BC Government application, our obligations derive from BC's own framework (the *Accessible British Columbia Act*) rather than the EU Accessibility Act (effective June 2025) or US Section 508. The specific required artifacts (statement format, any ACR/VPAT expectation, audit cadence) should be confirmed against BC Government accessibility policy — see [Open questions](#open-questions).

---

## Caveats (read before quoting numbers)

- **Percentages are directional.** Deque's 57% is a 2021 issue-volume figure; the "30–40% of criteria" figure is a different metric. Treat any single number as approximate.
- **WCAG 3 is years away** and will not deprecate 2.x — do not architect around it yet.
- **Two researched claims were adversarially refuted and dropped** (a Deque testing-effort allocation breakdown; an axe ACT-rule consistency statistic) — not relied on here.
- **Scope gaps in the evidence base:** server-side template linting equivalents of `eslint-plugin-jsx-a11y`, 400%-reflow/zoom automation, `prefers-reduced-motion` testing, and VPAT/EAA/508 legal specifics were **not** strongly evidenced by primary sources in this pass — recommendations touching them are practitioner consensus, not citations.

---

## Open questions

1. For server-rendered PHP/htmx templates, what is the best static-analysis/linting equivalent of `eslint-plugin-jsx-a11y`, and how much do HTML validators add over the existing axe gate?
2. What are our concrete BC Government accessibility obligations and required artifacts (statement format, audit cadence), and do any apply to internal-facing tools?
3. How should 400%-reflow/zoom, `prefers-reduced-motion`, and focus-trap/order tests be added to the Playwright suite, and which 2.2 criteria are reliably automatable vs. manual-only?
4. Given htmx swaps DOM fragments in place, what is the recommended pattern for testing focus management and live-region announcement after an `hx-swap` — and is Guidepup-in-CI worth the runner cost, or is a documented manual SR pass sufficient?

---

## Appendix — research provenance

- **Method:** fan-out web search across 5 angles → 25 sources fetched → 110 claims extracted → top 25 adversarially verified (3-vote, kill on 2/3 refute).
- **Result:** 23 claims confirmed, 2 refuted (dropped).
- **Primary sources cited:** W3C/WAI (WCAG 2.2, WCAG 3, ACT implementations), WebAIM (Million, SR Survey #10, keyboard techniques), GOV.UK Service Manual & Design System, Deque (axe-core repo/issue #4415), MDN (forced-colors), Guidepup, ACM SIGACCESS ASSETS '22.
