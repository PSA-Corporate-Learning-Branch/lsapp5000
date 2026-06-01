# Evaluation of `aislop` Scanner Output (2026-05-31)

**Tool:** `npx aislop scan` (aislop 0.10.1)
**Scope scanned:** 447 files, PHP project
**Headline score reported by tool:** `13 / 100 Critical` — 7 errors, 188 warnings
**Verdict:** ~95% false positive. Running `npx aislop fix --claude` (the unattended
auto-fix hand-off) would have been a net-negative change.

> This document exists **only** to record that the tool was evaluated, the output
> was overwhelmingly noise, and the decision to *not* auto-apply its fixes was
> deliberate and reasoned — not an oversight. It is not an endorsement of the tool.

## Why this was written down

`aislop` markets a `fix --claude` / `fix --codex` / `fix --cursor` mode that hands
its findings to an AI agent to "fix" automatically. On this codebase that would
have rewritten working, already-safe code and deleted accurate documentation to
chase a green score. Each finding below was traced to the actual line of code
before any decision was made. The conclusion: 3 real items out of ~195 findings
were worth acting on; everything else was a false positive or a low-value style
nag. This record makes the "we looked, it was crap, we moved on" decision
auditable.

## The numbers

| Category (as labelled by tool) | Count | Real | False positive / not worth it |
|---|---|---|---|
| Security — innerHTML XSS (**ERROR**) | 5 | **0** | 5 |
| Security — vulnerable dependency | 4 | 4* | 0 |
| AI Slop — hardcoded URL | 12 | 1 | 11 |
| AI Slop — meta/plan comment | 6 | 2 | 4 |
| Code Quality — function too long | 97 | ~0 | 97 |
| Code Quality — file too large | 63 | ~0 | 63 |
| Code Quality — too many params | 6 | 0 (style) | 6 |
| Code Quality — deep nesting | 2 | 0 (style) | 2 |
| **Total** | **195** | **~7** | **~188** |

\* Real CVEs, but all transitive under a **devDependency** (`lighthouse`) — never
loaded by the production PHP runtime. Worth patching, low urgency.

## The worst miss: the "Security ERRORS"

The tool's single highest-severity category — 5 errors titled *"Direct innerHTML
assignment can lead to XSS"* in `assets/js/page-feedback.js` — was **100% wrong**.

| Line | What the tool saw | What it actually is |
|---|---|---|
| 175 | `innerHTML =` | Static literal `'<i class="bi-pencil-square">Suggest edit'` — no data |
| 449 | `innerHTML =` | Static literals — review-mode toggle label/icon |
| 547 | `innerHTML =` | `pinLayer.innerHTML = ''` — **clearing** the element |
| 983 | `innerHTML =` | `listEl.innerHTML = ''` — **clearing** the element |
| 1010 | `innerHTML =` | Interpolates **only** `escapeHtml(...)`-wrapped values; `escapeHtml` (line 1278) is a correct `& < > " '` entity encoder |

The detector matches the substring `innerHTML =` and cannot tell the difference
between assigning a static icon string, clearing an element with `''`, and
injecting unescaped user input. There is no XSS on any of these lines. Flagging
them as **ERROR** with the scariest possible label, while being completely wrong,
is the most damaging failure mode a scanner can have: it trains you to either
panic or — worse — to stop trusting the "ERROR" tier entirely.

## Hardcoded URL: 1 real out of 12

- **False positives:** `placeholder="https://..."` attributes on HTML `<input>`
  elements (`dashboard.php:624`, `links/index.php:342`,
  `newsletter_edit.php:270`) were counted as "hardcoded production URLs." They are
  placeholder hints with no host in them.
- **Already correct:** `config.php:427,433` (content-inventory base URLs) sit in
  *the* config module behind `if (!defined())` overrides — that **is** the
  documented override pattern. `ches_client.php:18` is a constructor-overridable
  default for a stable gov API base.
- **Legitimate data defaults:** `newsletter_edit.php:77,258` and
  `migrate_newsletter_db.php:36` are the seed default for a per-newsletter,
  user-editable `api_url` DB column — not a hardcoded constant.
- **The one real catch:** the CHEFS API base `https://submit.digital.gov.bc.ca/app/api/v1/forms`
  is hardcoded three times in `surveys/sync.php:64,83,107`. Worth extracting to a
  config constant.

## Meta/plan comment: 2 real out of 6

- **False positives:** the `Stage 1` / `Stage 2` / `Stage 3` comments in
  `sync/process.php`, `sync/elm-course-sync.php`, `sync/feed-publish.php`, and
  `sync/index.php` accurately describe a real three-stage sync pipeline. That is
  legitimate architecture documentation, not build-plan narration.
- **Real:** `import_verifier.php:1231` and `dashboard.php:78` contain genuine
  before/after history ("were dropped", "was renamed... in #103") that belongs in
  git, not source comments.

## Code Quality: 168 warnings, ~0 actionable

- The "function too long" parser does not actually parse PHP. It reported
  functions named `json_encode`, `trim`, `KEY`, `LOWER`, `COUNT`, `str_repeat`,
  `array_column`, `RecursiveDirectoryIterator`, `strcmp`, and `empty` — i.e. it is
  counting braces near a keyword and labelling builtins/SQL keywords as
  user functions.
- The genuinely large files it flagged (`course.php` 2763 lines,
  `Parsedown.php` 1991 — **vendored third-party code**, `import_verifier.php`)
  would each be a large, behavior-risky refactor with no functional benefit.
  Splitting them to satisfy a line-count threshold is exactly the kind of churn a
  blind auto-fixer produces.
- "Too many parameters" and "deep nesting" are subjective style thresholds, not
  defects.

## What auto-fix (`fix --claude`) would have done wrong

Had we run the unattended hand-off, an agent told "fix these errors" would
plausibly have:

1. Rewritten 5 lines of **correct, already-escaped** DOM code (the XSS false
   positives) — introducing risk into working code to silence a non-issue.
2. Deleted or reworded **accurate** pipeline-stage and rationale comments.
3. "Externalised" placeholder `https://...` input hints and config-module defaults
   that were already correct.
4. Possibly attempted to split a 2763-line page or a vendored markdown library to
   hit an arbitrary line count.

Net effect: a large, noisy diff that degrades the codebase while the headline
score goes up. The score is the product being sold; the code quality is not.

## What was actually worth doing (tracked separately, not auto-applied)

1. `npm audit fix` for the 4 transitive dev-only CVEs (`basic-ftp`, `lodash-es`,
   `brace-expansion`, `ip-address`, all under `lighthouse`).
2. Extract the CHEFS API base in `surveys/sync.php` to a config constant.
3. Reword the 2 genuine before/after comments to present-tense rationale.

## Takeaways

- These scanners are a cheap **first-pass net**, useful for surfacing candidates
  (the dependency audit is genuinely valuable). They are **not** a quality gate,
  and the `N/100` score is theatre.
- The "ERROR" tier here was 100% false. Treat severity labels from this class of
  tool as untrusted until each finding is read against the real code.
- **Never** wire the auto-fix hand-off (`fix --claude` and friends) into an
  unattended workflow on this repo. Every finding needs a human/agent judgment
  call against context the regex cannot see.
