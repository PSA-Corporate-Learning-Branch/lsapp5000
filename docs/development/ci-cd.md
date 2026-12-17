# CI/CD and Developer Tooling

**Checks are tiered by speed.** Each tier is fast enough that nobody is
tempted to skip it, and the slow work happens where nobody has to watch it.

| Tier | When | What | Budget |
|------|------|------|--------|
| **1** | `git commit` | PSR-12 style on **staged files only** | ~1s |
| **2** | `git push` | `composer ci:fast` — lint, PHPStan, security, audit triggers, Unit suite | ~2 min |
| **3** | Pull request | `composer ci` — everything above **plus** the Integration suite | ~7 min, on Actions |
| **3** | Push to `main` | Same as PR — catches pairs of changes that were each green alone | ~7 min, on Actions |
| **4** | Daily 16:05 UTC | axe-core + keyboard/focus + Pa11y accessibility audit | ~7 min, on Actions |
| **4** | Daily 17:20 UTC | Nuclei dynamic vulnerability scan against the running app | ~20 min, on Actions |

The governing rule: **a check that can't hold its tier's budget moves up a
tier.** A gate long enough to be worth bypassing is a gate that has stopped
protecting anything. This replaces an earlier model where the pre-push hook
ran the entire suite; see [How the tiers were chosen](#how-the-tiers-were-chosen).

## Required Setup (One-Time Per Clone)

Install the hooks so tiers 1 and 2 run automatically:

```bash
git config core.hooksPath .githooks
```

This is also handled automatically by `./scripts/setup.sh` for new clones.

After this, `git commit` style-checks your staged PHP files, and `git push`
runs `composer ci:fast`. Either aborts on failure before anything leaves the
machine. Bypass with `--no-verify` if you absolutely have to — rare, and
ideally followed immediately by a fix-forward push.

## Running Checks Locally

```bash
composer ci:fast             # The pre-push gate (~2 min cold)
composer ci                  # Everything, incl. Integration (~3.5 min cold)
composer a11y                # The accessibility audit (needs the dev server)
```

Run `composer ci` yourself before opening a PR if you'd rather not wait on
Actions to find an Integration failure.

### Test database performance

`tests/TestCase` runs each test against an **in-memory** SQLite database by
default. Tests that need a real file on disk — because they render a page in a
subprocess (`requestPage()`), shell out to a CLI tool, or open a second PDO
connection on `$dbPath` — opt in with:

```php
protected bool $usesFileDatabase = true;
```

This matters more than it looks. Each test replays the full ~4,100-line
`tests/setup.sql`, and a file-backed fixture costs ~205ms against ~17ms
in-memory. Across 2,656 tests that was the single largest component of CI
runtime, and on WSL2 — where ext4 sits inside a VHDX and every `fsync` flushes
through to the Windows host — it dominated everything else (86 min wall clock
against 9 min of CPU; ~89% of the run was blocked on I/O). See #387.

If you add a test that opens the database by path without opting in, you'll get
a `LogicException` naming the class and the property to set, or an
`unable to open database` error from the subprocess. Add the property.

## GitHub Workflows

| Workflow | Trigger | What It Does |
|----------|---------|-------------|
| **Tests** (`tests.yml`) | **PR into `main`**, push to `main`, manual | Runs PHPUnit + PHP syntax check. Clover coverage uploads as a `coverage-clover` artifact (30 days) — the Codecov upload it replaced had never succeeded, since Codecov requires a token and `fail_ci_if_error: false` hid the error. |
| **Static Analysis** (`static-analysis.yml`) | **PR into `main`**, push to `main`, manual | PHPStan level 5 type checking |
| **Lint** (`lint.yml`) | **PR into `main`**, push to `main`, manual | PHP CodeSniffer PSR-12 validation |
| **Security** (`security.yml`) | **PR into `main`**, push to `main`, weekly cron, manual | Composer dependency audit + Semgrep. Semgrep gates on findings a PR **introduces** (`--baseline-commit`), not the pre-existing set — see [Why Semgrep is baselined](#why-semgrep-is-baselined). Secrets, dangerous functions, SQL injection, and XSS are covered by `scripts/security-scan.php` at tiers 2 and 3 — see [Why the grep job was removed](#why-the-grep-job-was-removed). |
| **Nuclei** (`nuclei.yml`) | **Daily 17:20 UTC**, manual, and PR/push touching its own config | Dynamic vulnerability scan against a running instance. Tier 4 because it takes ~20 min — see [Why Nuclei is nightly](#why-nuclei-is-nightly). Opens a tracking issue on failure. |
| **axe-core** (`axe.yml`) | **Daily 16:05 UTC**, push to `main` (UI file changes), manual | WCAG 2.2 AA compliance in light, dark, and forced-colors modes. Opens a tracking issue on failure. Reusable via `workflow_call`. |
| **Lighthouse** (`lighthouse.yml`) | Manual | Lighthouse accessibility audit (standalone). Superseded by axe-core as the a11y gate — Lighthouse's accessibility category is a subset of axe-core's ruleset — and intentionally **not** bundled into CI (full). |
| **CI (full)** (`ci.yml`) | Manual (`workflow_dispatch`) | One-click full sweep: runs the entire `composer ci` gate (lint + PHPStan + security + audit-trigger check + tests) **and** the axe-core audit in parallel, without needing a push to trigger it. |
| **Screenshots** (`screenshots.yml`) | Manual trigger only | Captures page screenshots for documentation |

Each workflow has `concurrency.cancel-in-progress: true` keyed on workflow +
ref, so back-to-back pushes auto-cancel older in-flight runs rather than
holding runners until they get killed mid-job.

**Every PR into `main` is gated.** Reviewers get a green check before merging.
The `main`-push run is not redundant with it: two PRs can each be green in
isolation and still break `main` together — a schema change on one branch and
a query that reads it on another. Nothing at PR level sees that combination.

### Accessibility runs on a schedule, deliberately

The a11y audit used to be `workflow_dispatch` only. A check that requires
someone to remember to trigger it is a check that doesn't run, which makes it
decorative. It now runs **daily**, plus on `main` pushes touching user-facing
code so a regression is attributable to the change that caused it.

On failure it opens (or comments on) an issue titled **"a11y: accessibility
audit is failing"**, labelled `accessibility`, carrying the violation counts
and a link to the run — because a red run in the Actions tab is invisible to
anyone not looking at the Actions tab, and issues generate email. Repeat
failures comment on the existing issue rather than opening a new one, so a
week of red runs doesn't produce a week of issues. Close the issue when it's
fixed; the next failure opens a fresh one.

At ~7 min per run, the daily cadence is roughly **210 Actions minutes/month**
— about 10% of a private repo's free allowance. This is a deliberate first
claim on the budget. **If minutes get tight, cut elsewhere before cutting
this.** `composer a11y` runs the same audit locally as a last resort.

### Testing the failure-reporting path

Both nightly workflows report a failure by opening a GitHub issue, and that
step is gated on `if: failure()`. Which means it can only ever execute during a
real incident — so if it breaks (a `github-script` major bump, a permissions
change, a typo in the script), nothing surfaces the break until the moment it
is needed. The symptom is the worst kind: scans that look perfectly healthy
while silently reporting nothing.

Both workflows therefore take a `simulate_failure` input on
`workflow_dispatch`:

```bash
gh workflow run nuclei.yml -f simulate_failure=true
gh workflow run axe.yml    -f simulate_failure=true
```

The reporting step then runs on a **green** run. It genuinely creates an issue
— a read-only dry run would leave `issues.create`, the call that actually
matters, unproven — under a distinct `test:` title, then closes it immediately,
so a passing self-test leaves nothing behind. Look for
`Failure-reporting path OK — opened and closed #N` in the step log.

Simulate mode **skips the scan itself**: the job reduces to checkout plus the
reporting step, so it finishes in well under a minute instead of ~20 (Nuclei)
or ~7 (axe). The scan result is irrelevant to what is being tested, and the
same logic that governs the tiers applies here — a self-test expensive enough
to avoid is a self-test nobody runs. A useful side effect is that with no
results files present, `summarize()` takes its "no results file — the scan did
not complete" branch, which is exactly the message a real crash produces.

Worth running after any bump to `actions/github-script`, any change to the
workflow `permissions:` block, and any edit to the script bodies themselves.

### Why Nuclei is nightly

Nuclei was a Tier 3 job on every PR into `main`, and it looked free: it
finished in seconds and reported "No medium/high/critical vulnerabilities
found." It had never scanned anything. `reports/` is gitignored, so the
directory did not exist after checkout, nuclei aborted trying to create its
output file, the `| tail -20` pipe discarded the non-zero exit status, and the
"is the results file non-empty?" test then read the missing file as *nothing
found* (#395).

Fixed, it scans for real: ~13 min for the severity sweep plus ~6 min for the
injection sweep, against a Tier 3 budget of ~7 min for everything. Per the
governing rule it moved up a tier rather than making Tier 3 slower, and now
runs nightly, opening a **"security: nuclei vulnerability scan is failing"**
issue (labelled `security`) on failure — same dedupe behaviour as the a11y
audit above.

It still runs on PRs and `main` pushes that touch **its own configuration**
(`nuclei.yml`, the CI router, the seed script), so a change to the targets or
gating logic is exercised by the thing it configures. Ordinary code changes
don't trigger it; that's the point of the move.

The general lesson, worth applying to any scanner: **a check that reports
"clean" without proving it ran is worse than no check**, because it also
consumes the attention that would have gone to a real one. An empty results
file is evidence of a clean scan only once the scan is known to have
completed.

### Why the grep job was removed

`security.yml` used to carry a `security-checks` job: four grep steps —
hardcoded secrets, dangerous PHP functions, SQL injection, XSS — plus a
world-writable file check. It was removed in #395.

It ran the same four checks as `scripts/security-scan.php`, worse:

- **It could not fail.** Every branch was `echo "::warning::"`; there was no
  `exit 1` anywhere in the job. The scanner exits non-zero, and runs via
  `@security` in both `composer ci:fast` (tier 2, pre-push) and `composer ci`
  (tier 3) — so those four checks already gate twice before a PR opens.
- **Its greps were noisier.** The scanner carries allowlists tuned to this
  codebase (`$execAllowedPrefixes` for CLI tools and backend infra,
  `$safeSqlInterpolationFiles` for known-safe interpolation) and matches more
  patterns (`print` and `<?=` for XSS, superglobals in INSERT/UPDATE/DELETE).
  The raw greps had neither, so they flagged PDO's `$db->exec("INSERT INTO
  courses_fts...")` as shell `exec()` on every single run — a permanent
  warning nobody read.
- **Its one unique check could not fire.** `find -perm /o+w` is meaningless on
  a runner: git records only the executable bit, so a fresh `actions/checkout`
  produces `0644`/`0755` per the umask and a world-writable file cannot exist
  to be found. That check belongs on a deployed server, not in CI.

The reason to delete rather than leave it: a green "Security Checks" on the PR
page reads as coverage while providing none. That is the same failure mode as
the nuclei bug that opened #395, just quieter — and it costs the attention
that would otherwise go to a real check.

### Why Semgrep is baselined

Semgrep reports **287 findings** against this repo — 47 already silenced with
`nosemgrep` comments, **240 active** — and, on a pull request, gates only on
the ones the branch **introduces** (`--baseline-commit`).

Two things kept it from gating at all. It carried `continue-on-error: true`,
and — the part that actually mattered — **Semgrep exits 0 on findings unless
`--error` is passed**, so removing `continue-on-error` alone would have
changed nothing. The "244 blocking" in the log is a report label, not an exit
code.

Gating on the whole set was not an option, because essentially all of it is
noise. The active set breaks down as:

| count | rule | verdict |
|-------|------|---------|
| 179 | `echoed-request` | false positive — output already escaped, URL-encoded, or numeric |
| 32 | `github-actions-mutable-action-tag` | **was real** — fixed by pinning every action to a SHA |
| 13 | `tainted-sql-string` | false positive — allowlisted identifiers, bound values |
| 10 | `tainted-callable` | false positive — same lines as the above |
| 6 | `tainted-filename` | false positive — `realpath()` containment, manifest lookups, prepared statements |

Every active `tainted-sql-string` has been read. The codebase consistently
interpolates only **allowlist-guarded identifiers** — table names through
`in_array($tab, [...], true)` with a literal fallback, column names and sort
directions through `match` expressions — while binding every value. Semgrep's
taint engine cannot see through an `in_array` or `match` guard, so it flags
each one. The individual verdicts are recorded in
[SECURITY.md](../../SECURITY.md#false-positives-in-scans).

The baseline is the **merge base** with the target branch, computed at run
time — deliberately not `github.event.pull_request.base.sha`, which Semgrep's
own docs suggest. That value is the base branch tip *when the PR was created*
and never moves as `main` advances; since CI checks out the PR merge commit,
diffing against it counts everything `main` has gained since the branch was cut
as "introduced by this PR". PR #385 was blocked that way by a finding in a file
it did not touch, which had landed on `main` two weeks after its branch point.
A gate that fails on someone else's code teaches people the gate is noise.

So the pre-existing set is reported, not enforced, and anything new fails the
PR. On pushes to `main`, the weekly cron, and manual runs there is no
meaningful baseline — `main` *is* the baseline — so those run ungated for
reporting only. **That ungated main run is how you get the full list**: it
uploads the complete finding set as an artifact.

Results upload as a **`semgrep-results` artifact** (SARIF, 30-day retention).
This was previously `github/codeql-action/upload-sarif`, which had never
succeeded once: code scanning requires GitHub Advanced Security, which is not
enabled on this repo, so every run 403'd silently behind its own
`continue-on-error` — the findings were neither gating nor recorded anywhere.
If Advanced Security is ever enabled, switching back is a two-line change.

Note that the SARIF artifact includes `nosemgrep`-suppressed findings (marked
with a `suppressions` array), while the console output hides them. A local run
and the artifact will therefore disagree on the total; filter on
`suppressions` before comparing.

The baseline has already earned its keep twice, both times on new code and
neither a false positive: the mutable action tags above, and a missing
Dependabot `cooldown` window on the very PR that added the pins.

### How action updates arrive

Actions are pinned to commit SHAs, which means nothing bumps them on its own —
so `.github/dependabot.yml` keeps them moving, deliberately shaped:

- **Patches and minors are grouped** into a single weekly PR, mergeable on sight.
- **Majors are not grouped.** Each gets its own PR, so it can be taken one at a
  time — and each self-tests, since every job in the PR runs through the action
  being bumped.
- **A 7-day `cooldown`** applies to everything. Pinning exists so we do not
  execute code the moment its author publishes it; proposing a release on day
  zero would hand that straight back. A compromised release is normally yanked
  well inside a week.

The instinct to just ignore majors is worth resisting: it recreates the exact
problem pinning solved. These workflows sat on `@v4` while upstream reached v7,
and nothing ever surfaced the gap because the alias kept moving underneath.
That backlog is the **Node 20 → 24 runtime migration**, so it is a deadline
rather than a preference — GitHub currently force-runs Node 20 actions on Node
24 and will eventually stop.

`actions/github-script` is the one to read carefully when its major lands: it
executes the failure-issue JavaScript in both `axe.yml` and `nuclei.yml`, so a
silent break there means the nightly scans stop reporting — the same class of
problem as everything else in this section.

## Running Locally

### Tests

```bash
composer test                # PHPUnit (2,656 tests)
composer test:coverage       # With HTML coverage report in reports/coverage/
```

Tests use an in-memory SQLite database with fixtures defined in `tests/setup.sql` (see [Test database performance](#test-database-performance) for the file-backed opt-in). The `tests/TestCase.php` base class handles database setup and audit function registration.

### Static Analysis

```bash
composer phpstan             # PHPStan level 5 with 512MB memory limit
```

Configuration is in `phpstan.neon`. Analyses all PHP files except vendor, tests, data, and legacy directories.

### Code Style

```bash
composer lint                # Check PSR-12 compliance
composer fix                 # Auto-fix what's fixable
```

Configuration is in `phpcs.xml`. Uses PSR-12 as the base with exceptions for side effects (common in PHP apps), non-namespaced code, and alternative control structures in templates. The API directory has a switch fall-through rule exemption (all cases exit via `never` functions).

### Security Scanning

```bash
composer security            # Full OWASP scan
composer security:audit      # Composer dependency audit only
```

The security scan (`scripts/security-scan.php`) checks for:
- **Dependency vulnerabilities** — `composer audit`
- **Hardcoded secrets** — scans for API keys, passwords, tokens in source
- **SQL injection patterns** — detects string concatenation in SQL
- **XSS vulnerabilities** — detects unescaped output
- **CSRF protection** — verifies POST handlers call `requireCSRFToken()`
- **Insecure deserialization** — checks for `unserialize()` calls
- **XXE vulnerabilities** — checks XML parsing settings
- **Broken authentication** — verifies `requireAuth()` on protected pages
- **Weak cryptography** — checks for `md5()`, `sha1()` for passwords

### Accessibility Testing

axe-core (`scripts/axe-audit.js`) is the accessibility gate. For the manual checks automation cannot cover, see the [Manual Accessibility Test Plan](manual-accessibility-test-plan.md).

```bash
npm run axe                            # full audit (all routes, all 3 modes)
npm run axe -- --pages "Dashboard"     # filter by page name/path substring
```

Requires the dev server running at `localhost:8383` (or set `AXE_BASE_URL`/`AXE_BASE_PATH`). The audit uses test data seeded by `scripts/seed-lighthouse-data.php`.

**What's scanned**
- **Routes:** the page list is defined in `scripts/a11y-pages.js` (currently 137 routes — every browse/detail/edit page, tab variant, and sub-app). Each entry is `{ path, name, basePath? }`; an optional `skipReason` marks a route as a deliberate skip.
- **Modes:** every route is audited in **three** browser contexts — `light`, `dark`, and `forced-colors` (Windows High Contrast, via Playwright `forcedColors: 'active'`). That's 137 × 3 ≈ 411 page checks. The mode list and their context options live in `COLOR_MODES` / `contextOptionsForMode()` in `scripts/axe-audit.js`.
- **Ruleset / standard:** WCAG 2.2 AA + best-practice, via the axe tags `['wcag2a','wcag2aa','wcag21a','wcag21aa','wcag22a','wcag22aa','best-practice']` (see the `.withTags(...)` call in `axe-audit.js`).
- **Excluded regions:** on LearningHUB pages (`basePath '/learninghub'`) the shared production-matching brand chrome — `.navbar` and `#bcgovfoot` (`LEARNINGHUB_CHROME` in `axe-audit.js`) — is excluded. Its gov-yellow-on-gov-blue branding is accessible (~4.83:1) but axe misattributes the background as white and false-positives on contrast in dark mode. The exclusion is scoped to hub pages, so the main app's navbar is still audited.

**Gating vs. advisory**
- **Gating:** any non-advisory violation fails the build (CI threshold: zero gating violations). The run reports each with element selectors, impact, and (for contrast) ratios.
- **Coverage-integrity gate:** a page that returns HTTP 403/500 at runtime (an **unexpected skip** — broken fixture or regressed auth) or throws (nav timeout/crash) is **gating**. Without this, a silently-dropped page would shrink coverage while the run still reported "all passed". **Deliberate** skips are exempt: mark them with a `skipReason` on the entry in `scripts/a11y-pages.js` (the run prints `SKIP (declared)` and `axe-results.json` records `expectedSkip: true`). Anything skipped at runtime without a declared reason fails — fix the fixture/route or declare the skip.
- **Advisory (reported, not gating):** rules in the `ADVISORY_RULES` set in `axe-audit.js` are counted and printed but do **not** fail the build. **The set is currently empty — every axe violation gates.** `target-size` (WCAG 2.2 SC 2.5.8) was advisory while we assessed it, but the audit reports **zero** target-size violations across all routes/modes (the small Bootstrap controls either clear 24px or meet the SC's spacing exception, which axe-core 4.11 applies correctly), so it was **promoted to gating** (2026-05-31), completing automatable WCAG 2.2 AA coverage. Caveat: the audit only exercises the 1280×720 desktop viewport, so target size is enforced at desktop widths, not narrow/mobile. To park a future rule as advisory, add its id back to `ADVISORY_RULES`.

**Output:** results are written to `reports/axe-results.json`, including per-result `violationCount` / `advisoryCount` and top-level `totalViolations` / `totalAdvisory` / `advisoryRules`.

#### Keyboard & focus-management audit

axe observes the **static DOM** and is blind to the *operational* half of accessibility. `scripts/keyboard-audit.js` (`npm run keyboard`) is the companion that drives a real Chromium with the keyboard and asserts on `document.activeElement` and the accessibility tree:

```bash
npm run keyboard                       # representative page set (no --pages filter)
```

It runs in the **same** `axe.yml` job (reusing the seeded server + `AXE_BASE_URL`/`AXE_BASE_PATH`), so it flows into **CI (full)** alongside axe and `composer ci`. Locally it's part of `./scripts/run-a11y-local.sh` (`both`/`keyboard` modes).

- **Pages:** a representative slice (not all 137) in `scripts/keyboard-pages.js` — table+filter pages, detail pages, forms, the htmx tab/partial-swap flows, a Bootstrap modal, and the navbar dropdown. Keyboard tests are ~10× slower than axe's static scan, so coverage is by interaction *shape*, not exhaustive routes.
- **Checks (gating):** per page — every tab-stop shows a **rendered** focus ring (outline/box-shadow, not merely a `:focus-visible` match); no positive `tabindex`; no keyboard trap; the skip link moves focus into `<main>`; key landmarks/controls have roles + non-empty accessible names. Targeted — focus survives htmx `hx-swap`; the swap is **announced** to AT (WCAG 4.1.3, see below); modals trap + restore focus; the navbar dropdown is keyboard-operable.
- **Status-message announcements (WCAG 4.1.3):** htmx swaps content without a page load, so a screen-reader user isn't told what changed. A single persistent polite live region — `<div id="a11y-live" role="status" aria-live="polite" class="visually-hidden">` in `includes/footer.php` — is updated **out-of-band** by `htmxAnnounce()` (`includes/helpers.php`): each tab/partial swap response carries an `hx-swap-oob="innerHTML:#a11y-live"` element with a context message (e.g. "Showing past classes."). htmx-native, zero JS. The `htmx-status-announced` harness check drives a swap and asserts the region carries non-empty text in a live role.
- **Native-control caveats handled in the harness:** native multi-part inputs (date/time/number) are exempt from the trap heuristic (legitimate internal Tab stops); rich-text widgets (EasyMDE/CodeMirror) are credited via their focused container ring (`.CodeMirror-focused`), since they route focus to a ring-less proxy input.
- **Output:** `reports/keyboard-results.json` (per-page checks + gating-failure count).

#### Pa11y — second engine (advisory)

Automated a11y engines have famously poor inter-rater agreement — each catches issues the others miss. `scripts/pa11y-audit.js` (`npm run pa11y`) runs **Pa11y's HTML CodeSniffer** runner (`WCAG2AA`), a genuinely different ruleset from axe, over the same routes.

```bash
npm run pa11y                          # advisory; PA11Y_GATING=1 to make it gate
```

- **Advisory, non-gating by default.** HTML CodeSniffer reports `error`/`warning`/`notice`; it overlaps axe and carries real false-positives, so the run **reports** to `reports/pa11y-results.json` and never fails the build (set `PA11Y_GATING=1` to flip it once the error set is triaged to zero). It runs in `axe.yml` with `continue-on-error: true`, and in `run-a11y-local.sh` (`both`/`pa11y`).
- **Browser:** reuses Playwright's already-installed Chromium via `executablePath` (no second browser download), falling back to puppeteer's bundled Chrome.
- **What it surfaced & triage (baseline 366 errors → 82):** the inter-rater thesis held — the baseline run flagged a genuine mix axe passed.
  - **Fixed (271, real):** form controls relying on `placeholder` with no `<label>`/`aria-label` (`F68`, `H91.*.Name`). axe skipped them because they sit in collapsed `<details>`/modals (hidden); HTML CodeSniffer flags them regardless. Given proper `aria-label`s across `course.php`, the change-request link forms, and a handful of other inline controls — a real WCAG 1.3.1/4.1.2 win.
  - **Suppressed (13, false-positive):** `H32.2` "no submit button" — verified every flagged form has a `<button type="submit">` or is a single-input form (valid implicit Enter-submission). In `IGNORE_CODES` with justification.
  - **`G18` contrast (82 → 0):** the high-value find. **Pa11y runs in dark mode** (puppeteer's default `prefers-color-scheme`), so it caught real **dark-mode** contrast failures axe passed in every mode: `text-danger` required asterisks (#dc3545 = 3.41:1 on the dark body), `text-success` "$" markers, a `bg-info` badge (1.96:1), `text-primary` calendar day numbers, and the dashboard's `opacity-50` "muted" closed-classes (opacity defeats both engines' colour math). Fixed at the source — `.text-danger` darkened per-mode in `basic.css` (and mirrored in `learninghub/style.css`, which doesn't load it), `-emphasis`/`-subtle` variants for the badges/markers, and the dashboard opacity removed (line-through + status badge already convey "closed"). The ~54 EasyMDE toolbar `<i class="separator">` findings were verified false-positives (decorative `color: transparent` dividers) and the toolbar is hidden via `EASYMDE_TOOLBAR`.
  This is exactly why it's advisory: the report is a triage queue, not a gate. Verified false-positives go in `IGNORE_CODES` / `hideElements` with justification; real findings get fixed. **Lesson:** because Pa11y renders dark, it's a useful complement to axe's explicit light/dark/forced passes — keep it dark.

This is the automated layer of the broader strategy; the human half is the [manual accessibility test plan](manual-accessibility-test-plan.md).

> **Lighthouse** (`scripts/lighthouse-audit.js`, `npm run lighthouse`) still exists as a standalone tool but is no longer part of the gate: its accessibility-only configuration is a subset of what axe-core already checks. Don't add it back to CI (full).

### Screenshots

```bash
npm run screenshots          # Capture 50 page screenshots
```

Requires the dev server running. Captures PNGs of all major pages using Playwright and saves to `docs/screenshots/`. A `README.md` index is auto-generated.

Pages with long content use `maxHeight: 2000` to cap screenshot size. The script supports viewport-only or full-page capture, dark mode variants, and pre-capture actions (clicks, form fills).

## Test Data

The accessibility and screenshot tools use seeded test data created by `scripts/seed-lighthouse-data.php`. It builds the main DB from `database/schema.sql` (registering the audit SQL functions) and three secondary DBs from inline `CREATE TABLE`s, then seeds:
- Sample courses, classes, venues, people, and teams
- Change requests with comments and timeline entries
- Scheduling: term `id=4`, a standalone class (`id=1`) and a 3-session series (`SER-TEST-001`)
- A documentation doc (`docs/test-guide.md`) and `documentation_write_mode=direct-to-main`
- Content inventory records
- Newsletter and survey secondary DBs (including an `email_queue` table and a valid `reconfirm_token` for the confirm page)
- Resource reviews, page feedback threads, and saved queries
- Activity for the activity feed (`/activity.php`): recent changes made as seeded people and one ELM enrolment sync, written through the real audit triggers. The seed's own audit rows are restamped to 30 days ago, so they appear only in the 90-day view

The seed sets PHP's zone to `America/Vancouver`, the app's zone, and dates audit rows from PHP's clock. The triggers' own `datetime('now', 'localtime')` follows the OS zone, which is UTC on the CI runners, and would put the rows hours after the page's "now" and out of the feed's window.

The seeded data uses predictable IDs the audit references: `FCON`, `CLS-001`, `jmoreau`, `CHG-TEST-001`, `RR-001`, scheduling term `4` / class `1` / series `SER-TEST-001`, newsletter / survey / campaign `1`.

**Auth in CI:** `scripts/ci_router.php` injects `REMOTE_USER`. It authenticates as `IDIR\lighthouse-user` (a seeded **super** user, which is why admin/super pages render) — except for the `/onboarding.php` route, where it presents an unknown IDIR so the onboarding access-request form renders instead of redirecting an already-onboarded user.

> **Secondary-DB schema drift:** the three secondary DBs are built from **inline** `CREATE TABLE`s in the seed, not from a schema file, so they can fall behind production. When a newsletter/survey/content-inventory page reads a column or table the seed doesn't create, the page fatals. Keep these inline definitions in sync with the production migrations under `tools/`.

## Adding New Pages to Audits

When adding a new page to the application:

1. Add it to `scripts/a11y-pages.js` (`{ path, name, basePath? }`).
2. Add it to `scripts/capture-screenshots.js` for documentation screenshots.
3. If the page needs test data, add fixtures to `scripts/seed-lighthouse-data.php`.
4. Choose an appropriate `waitFor` selector (`.card`, `.container-fluid`, `form`, etc.).
5. For long pages, add `maxHeight: 2000` to prevent oversized screenshots.

**Verify rendering, not just status.** The PHP built-in server returns HTTP **200 even on a PHP fatal** (the error is in the body), so a 200 does not prove a page rendered. Confirm a new route by checking the server's stderr log for `Fatal error` / `Uncaught`, or by running the actual axe audit (`npm run axe -- --pages "<name>"`) and confirming it isn't silently failing. Pages that return 403/500 are recorded as a skip — watch the run's skip count so missing fixtures don't quietly drop coverage.

## How the tiers were chosen

This project previously ran **every** check in the pre-push hook, with CI on
`main` as a backstop. The rationale was that PR checks, post-merge checks and
local checks duplicated each other, and we pay for Actions minutes.

That model broke down in practice, for reasons worth recording:

1. **The gate got too slow to respect.** `composer ci` reached ~15 minutes on
   macOS and **86 minutes** on a WSL2 machine. A gate that long doesn't
   enforce discipline — it guarantees `--no-verify` becomes routine, at which
   point the model provides no coverage at all. (#387)
2. **The backstop had been switched off.** To conserve minutes, the
   `push: branches: [main]` trigger was commented out in `tests.yml`,
   `lint.yml`, `static-analysis.yml` and `axe.yml`. Every workflow was
   `workflow_dispatch`-only, so for a period there was **no automated CI of
   any kind** — while this document still described a main-push backstop. A
   documented safety net that has been disabled is worse than no safety net,
   because people plan around it.
3. **"Manual when needed" meant never.** The accessibility audit was
   dispatch-only. Nobody dispatches an audit.

The replacement principle is that **each tier has a time budget, and a check
that outgrows its budget moves up a tier** rather than making the tier slower.
That keeps every gate fast enough to be worth keeping, and pushes the slow
work onto runners where nobody waits on it.

Trade-offs we accept:

- **Integration failures surface at PR time, not push time.** The pre-push
  gate runs the Unit suite only. Run `composer ci` locally before opening a PR
  if you'd rather find out sooner.
- **Actions minutes are now a real budget**, not an unbounded cost to avoid.
  The rough monthly shape at ~20 PRs: ~280 min for PR runs, ~140 min for
  `main` runs, ~210 min for daily a11y. Roughly a third of a private repo's
  free allowance. **A11y has first claim on it** — cut elsewhere first.
- **`--no-verify` is still available.** It should now be genuinely rare;
  a 2-minute gate is not something you need to route around.

If the balance needs revisiting, change the tier a check runs in rather than
deleting the check. The workflow trigger blocks are kept self-contained so
that moving one is a local edit.
